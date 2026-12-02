---
title: "Two SSM Automation Runbooks: Self-Service Access Extension and DevOps Agent Chat Analytics"
date: 2026-12-02T14:00:00+07:00
description: "A runbook that lets users extend their time-limited access to Darwinium rules on CloudFront after a Jira approval, and a runbook that collects AWS DevOps Agent chat history to measure response time and improve answers."
tags: ["aws", "ssm", "automation", "iam-identity-center", "devops-agent", "cloudtrail"]
categories: ["Cloud"]
---

In the [previous post](../workspaces-applications-image-pipeline/) SSM Automation imported images into WorkSpaces Applications. This post covers two more runbooks that remove manual work from the platform team:

1. **Self-service access extension.** Users extend their time-limited permission to update Darwinium rules on CloudFront. They only need an approved Jira ticket, not a pull request and a merge by the platform team.
2. **DevOps Agent chat analytics.** A runbook collects users' chat history with AWS DevOps Agent, then measures response time and exports prompts, responses, thinking steps and tool calls for review.

Both runbooks follow the same rule as before: one file per runbook, deployed with Terraform.

```text
ssm/
├── extend-darwinium-access.yaml
└── devops-agent-chat-report.yaml
```

## Part 1: Self-service access extension for Darwinium rules

### The problem

Our fraud rules run in Darwinium, integrated with CloudFront. Changing those rules requires a privileged permission, so nobody holds it permanently. Access is time-limited.

Before this runbook, extending access worked like this: the user opened a Jira ticket, a manager approved it, then someone from the platform team opened a pull request to change the access configuration, got it reviewed and merged it. The approval already happened in Jira. The pull request added a day of waiting and no extra control.

### The new flow

```text
User                     Jira                  SSM Automation                 AWS
 |  open ticket ------->  |
 |                        |  manager approves
 |  run runbook with ticket key ------------->  |
 |                                              |  1. who is running me?
 |                                              |  2. ticket approved? same user?
 |                                              |  3. grant permission set -------> IAM Identity Center
 |                                              |  4. set expiry ------------------> EventBridge Scheduler
 |                                              |  5. comment on ticket ---------> Jira
 |                                                                                    |
 |                                       at expiry: remove assignment <--------------+
```

The approval stays in Jira, where managers already work. The runbook enforces three checks before it grants anything:

- The ticket is in the approved status.
- The person running the runbook is the person who requested access in the ticket.
- The requested duration is within the allowed limit.

The design has three parts:

- **Permission.** Access is an IAM Identity Center permission set, `DarwiniumRuleEditor`, assigned to the user in the account that hosts the CloudFront distribution. Give the permission set a short session duration (for example 1 hour). Removing the assignment does not end a session that is already open, so a short session keeps the real access window close to the expiry time.
- **Expiry.** Each grant creates a one-time EventBridge Scheduler schedule named after the user. When it fires, it calls `sso-admin:DeleteAccountAssignment` directly, with no Lambda function involved. Extending access moves the schedule to a later time.
- **Least privilege for users.** Users can only start this one runbook. The runbook runs with its own role, and users never get permission to change Identity Center themselves.

### ssm/extend-darwinium-access.yaml

```yaml
schemaVersion: "0.3"
description: Extend time-limited access to Darwinium rules on CloudFront after Jira approval.
assumeRole: "arn:aws:iam::111122223333:role/DarwiniumAccessAutomationRole"

parameters:
  TicketKey:
    type: String
    description: Approved Jira ticket, for example SEC-1234.
    allowedPattern: "^[A-Z][A-Z0-9]+-[0-9]+$"
  Hours:
    type: String
    description: How long access should last from now.
    allowedValues: ["1", "2", "4", "8"]
    default: "2"

mainSteps:
  - name: ValidateRequest
    action: aws:executeScript
    timeoutSeconds: 120
    inputs:
      Runtime: python3.11
      Handler: handler
      InputPayload:
        executionId: "{{ automation:EXECUTION_ID }}"
        ticketKey: "{{ TicketKey }}"
      Script: |
        import base64, json, urllib.request
        import boto3

        JIRA_SECRET = "jira/darwinium-access"     # {"baseUrl", "email", "token"}
        APPROVED_STATUS = "Approved"
        IDENTITY_STORE_ID = "d-1234567890"

        def handler(event, context):
            # 1. Who started this execution? Users sign in through IAM Identity Center,
            #    so the session name is their user name (email).
            ssm = boto3.client("ssm")
            execution = ssm.get_automation_execution(
                AutomationExecutionId=event["executionId"])["AutomationExecution"]
            caller = execution["ExecutedBy"].split("/")[-1].lower()

            # 2. Read the ticket from Jira.
            secret = json.loads(boto3.client("secretsmanager").get_secret_value(
                SecretId=JIRA_SECRET)["SecretString"])
            auth = base64.b64encode(f'{secret["email"]}:{secret["token"]}'.encode()).decode()
            req = urllib.request.Request(
                f'{secret["baseUrl"]}/rest/api/3/issue/{event["ticketKey"]}?fields=status,reporter',
                headers={"Authorization": f"Basic {auth}", "Accept": "application/json"})
            with urllib.request.urlopen(req, timeout=15) as resp:
                fields = json.load(resp)["fields"]

            status = fields["status"]["name"]
            reporter = (fields["reporter"].get("emailAddress") or "").lower()
            if status != APPROVED_STATUS:
                raise Exception(f"Ticket is '{status}', expected '{APPROVED_STATUS}'")
            if reporter != caller:
                raise Exception(f"Ticket was requested by {reporter or 'unknown'}, not {caller}")

            # 3. Find the Identity Center user to assign.
            user_id = boto3.client("identitystore").get_user_id(
                IdentityStoreId=IDENTITY_STORE_ID,
                AlternateIdentifier={"UniqueAttribute": {
                    "AttributePath": "userName", "AttributeValue": caller}})["UserId"]
            return {"caller": caller, "userId": user_id}
    outputs:
      - Name: Caller
        Selector: "$.Payload.caller"
        Type: String
      - Name: UserId
        Selector: "$.Payload.userId"
        Type: String

  - name: GrantAccess
    action: aws:executeAwsApi
    inputs:
      Service: sso-admin
      Api: CreateAccountAssignment
      InstanceArn: "arn:aws:sso:::instance/ssoins-1234567890abcdef"
      PermissionSetArn: "arn:aws:sso:::permissionSet/ssoins-1234567890abcdef/ps-darwinium-rule-editor"
      TargetType: AWS_ACCOUNT
      TargetId: "444455556666"
      PrincipalType: USER
      PrincipalId: "{{ ValidateRequest.UserId }}"

  - name: SetExpiryAndComment
    action: aws:executeScript
    timeoutSeconds: 120
    inputs:
      Runtime: python3.11
      Handler: handler
      InputPayload:
        caller: "{{ ValidateRequest.Caller }}"
        userId: "{{ ValidateRequest.UserId }}"
        hours: "{{ Hours }}"
        ticketKey: "{{ TicketKey }}"
      Script: |
        import base64, json, re, urllib.request
        from datetime import datetime, timedelta, timezone
        import boto3

        JIRA_SECRET = "jira/darwinium-access"
        SCHEDULE_GROUP = "darwinium-access"
        SCHEDULER_ROLE = "arn:aws:iam::111122223333:role/DarwiniumAccessRevokeRole"
        ASSIGNMENT = {
            "InstanceArn": "arn:aws:sso:::instance/ssoins-1234567890abcdef",
            "PermissionSetArn": "arn:aws:sso:::permissionSet/ssoins-1234567890abcdef/ps-darwinium-rule-editor",
            "TargetType": "AWS_ACCOUNT",
            "TargetId": "444455556666",
            "PrincipalType": "USER",
        }

        def handler(event, context):
            expires = datetime.now(timezone.utc) + timedelta(hours=int(event["hours"]))
            name = "revoke-" + re.sub(r"[^a-zA-Z0-9-_.]", "-", event["caller"])[:56]

            schedule = {
                "Name": name,
                "GroupName": SCHEDULE_GROUP,
                "ScheduleExpression": f"at({expires.strftime('%Y-%m-%dT%H:%M:%S')})",
                "ScheduleExpressionTimezone": "UTC",
                "FlexibleTimeWindow": {"Mode": "OFF"},
                "ActionAfterCompletion": "DELETE",
                "Target": {
                    # Universal target: call the SSO Admin API directly at expiry
                    "Arn": "arn:aws:scheduler:::aws-sdk:ssoadmin:deleteAccountAssignment",
                    "RoleArn": SCHEDULER_ROLE,
                    "Input": json.dumps({**ASSIGNMENT, "PrincipalId": event["userId"]}),
                },
            }

            scheduler = boto3.client("scheduler")
            try:
                scheduler.update_schedule(**schedule)      # extend existing access
                action = "extended"
            except scheduler.exceptions.ResourceNotFoundException:
                scheduler.create_schedule(**schedule)      # first grant
                action = "granted"

            # Leave an audit trail on the ticket
            secret = json.loads(boto3.client("secretsmanager").get_secret_value(
                SecretId=JIRA_SECRET)["SecretString"])
            auth = base64.b64encode(f'{secret["email"]}:{secret["token"]}'.encode()).decode()
            text = f'Darwinium access {action} for {event["caller"]} until {expires.isoformat()} (UTC).'
            body = {"body": {"type": "doc", "version": 1, "content": [
                {"type": "paragraph", "content": [{"type": "text", "text": text}]}]}}
            req = urllib.request.Request(
                f'{secret["baseUrl"]}/rest/api/3/issue/{event["ticketKey"]}/comment',
                data=json.dumps(body).encode(), method="POST",
                headers={"Authorization": f"Basic {auth}", "Content-Type": "application/json"})
            urllib.request.urlopen(req, timeout=15)

            return {"expiresAt": expires.isoformat(), "action": action}
    outputs:
      - Name: ExpiresAt
        Selector: "$.Payload.expiresAt"
        Type: String
```

Notes on the runbook:

- **Caller check.** `ExecutedBy` on the automation execution is the identity that started it, so a user cannot run the runbook for someone else's ticket. Jira Cloud hides the reporter's email for some privacy settings. If `emailAddress` comes back empty, use a custom field on the ticket for the AWS user name instead.
- **Extend or grant.** If a revoke schedule already exists for the user, the runbook moves it to the new expiry time. If not, it creates one. `ActionAfterCompletion: DELETE` removes the schedule after it fires.
- **Universal target name.** A universal target ARN has the form `arn:aws:scheduler:::aws-sdk:<service>:<apiAction>`, with a lowercase service name. Confirm the exact name for IAM Identity Center (`ssoadmin` above) by creating one test schedule in the console and copying its target ARN.
- **Repeated runs.** Calling `CreateAccountAssignment` again for an assignment that already exists is safe. Identity Center keeps the single assignment.
- **Network.** `aws:executeScript` must be able to reach Jira. If your Jira is only reachable from inside your network, move the two Jira calls into a Lambda function in your VPC and call it with `aws:invokeLambdaFunction`.
- **Limits.** `allowedValues` caps each run at 8 hours. To cap the total time per ticket, count the runbook's earlier comments on the ticket before granting.

### Permissions

| Who | Needs |
|---|---|
| Users | `ssm:StartAutomationExecution` on this document only, and `iam:PassRole` on `DarwiniumAccessAutomationRole` |
| `DarwiniumAccessAutomationRole` | `ssm:GetAutomationExecution`, `secretsmanager:GetSecretValue` on the Jira secret, `identitystore:GetUserId`, `sso:CreateAccountAssignment`, `scheduler:CreateSchedule`, `scheduler:UpdateSchedule`, `iam:PassRole` on `DarwiniumAccessRevokeRole` |
| `DarwiniumAccessRevokeRole` (trusted by `scheduler.amazonaws.com`) | `sso:DeleteAccountAssignment` |

Identity Center assignment calls also need a few supporting IAM permissions (for example on the provisioned role in the target account). Check the error message of the first test run and add exactly what it asks for.

## Part 2: DevOps Agent chat analytics

### The goal

Our engineers use [AWS DevOps Agent](https://docs.aws.amazon.com/devopsagent/latest/userguide/) chat to ask about incidents, architecture and system health. To make the agent more useful we want to answer two questions:

- **How long do users wait for an answer?**
- **Where are answers wrong or weak?** To answer this, we need to look at the prompt, the agent's thinking, the tools it called and the final response together.

### Where the data lives

Two sources give us everything we need:

- **CloudTrail** records the chat API calls (`CreateChat`, `SendMessage`) with the caller's identity and the chat's `executionId`. This tells us *who* chatted and *which* executions to fetch. The chat list API cannot do this for us: `ListChats` only returns the chats of the identity that calls it, so a central runbook cannot use it to list everyone's chats.
- **The DevOps Agent journal** is an ordered log of each execution. `ListJournalRecords` takes an agent space ID and an execution ID and returns records with a `recordType`, a `content` document and a `createdAt` timestamp. The user's prompts, the agent's thinking, its tool calls and its responses are all journal records.

```text
CloudTrail (CreateChat / SendMessage)
   |  executionId + who
   v
ListJournalRecords(agentSpaceId, executionId, order=ASC)
   |  records: recordType, content, createdAt
   v
Group into turns: prompt -> thinking -> tools -> response
   |
   v
S3: turns.jsonl (one line per turn) + summary.json (response times per user)
```

### Step 0: Find your record types

The API reference does not list the possible `recordType` values, and you should not guess them. Before you write any mapping, look at the record types of one of your own chats:

```bash
aws devops-agent list-journal-records \
  --agent-space-id <agent-space-id> \
  --execution-id <execution-id> \
  --query 'records[].recordType' --output text | tr '\t' '\n' | sort | uniq -c
```

Map each type you see to one of four categories: `prompt`, `thinking`, `tool`, `response`. The runbook takes this mapping as a parameter. Any type that is not in the map is counted as `other` and reported in the summary, so you know when the service adds a new type.

### ssm/devops-agent-chat-report.yaml

```yaml
schemaVersion: "0.3"
description: Collect DevOps Agent chat history, measure response time and export turns to S3.
assumeRole: "arn:aws:iam::111122223333:role/DevOpsAgentChatReportRole"

parameters:
  AgentSpaceId:
    type: String
  LookbackHours:
    type: String
    default: "24"
  OutputBucket:
    type: String
  RecordTypeMap:
    type: String
    description: JSON map of recordType to prompt | thinking | tool | response (from Step 0).
  CloudTrailEventSource:
    type: String
    default: aidevops.amazonaws.com
    description: Check the eventSource value of DevOps Agent events in your trail.

mainSteps:
  - name: FindExecutions
    action: aws:executeScript
    timeoutSeconds: 300
    inputs:
      Runtime: python3.11
      Handler: handler
      InputPayload:
        lookbackHours: "{{ LookbackHours }}"
        eventSource: "{{ CloudTrailEventSource }}"
      Script: |
        import json
        from datetime import datetime, timedelta, timezone
        import boto3

        def handler(event, context):
            end = datetime.now(timezone.utc)
            start = end - timedelta(hours=int(event["lookbackHours"]))
            pages = boto3.client("cloudtrail").get_paginator("lookup_events").paginate(
                LookupAttributes=[{"AttributeKey": "EventSource",
                                   "AttributeValue": event["eventSource"]}],
                StartTime=start, EndTime=end)

            executions = {}
            for page in pages:
                for e in page["Events"]:
                    if e["EventName"] not in ("CreateChat", "SendMessage"):
                        continue
                    detail = json.loads(e["CloudTrailEvent"])
                    exec_id = ((detail.get("responseElements") or {}).get("executionId")
                               or (detail.get("requestParameters") or {}).get("executionId"))
                    if exec_id:
                        user = detail["userIdentity"].get("arn", "unknown").split("/")[-1]
                        executions[exec_id] = user
            return {"executions": [f"{k}|{v}" for k, v in executions.items()]}
    outputs:
      - Name: Executions
        Selector: "$.Payload.executions"
        Type: StringList

  - name: BuildReport
    action: aws:executeScript
    timeoutSeconds: 600
    inputs:
      Runtime: python3.11
      Handler: handler
      InputPayload:
        agentSpaceId: "{{ AgentSpaceId }}"
        executions: "{{ FindExecutions.Executions }}"
        recordTypeMap: "{{ RecordTypeMap }}"
        bucket: "{{ OutputBucket }}"
        runId: "{{ automation:EXECUTION_ID }}"
      Script: |
        import json, statistics
        from collections import Counter, defaultdict
        from datetime import datetime
        import boto3

        def ts(value):
            return value if isinstance(value, datetime) else datetime.fromisoformat(
                str(value).replace("Z", "+00:00"))

        def text_of(content):
            if isinstance(content, str):
                return content
            if isinstance(content, dict):
                for key in ("text", "content", "message"):
                    if isinstance(content.get(key), str):
                        return content[key]
            return json.dumps(content, default=str)

        def handler(event, context):
            agent = boto3.client("devops-agent")
            type_map = json.loads(event["recordTypeMap"])
            unknown_types = Counter()
            turns, waits = [], defaultdict(list)

            for item in event["executions"]:
                exec_id, user = item.split("|", 1)
                records, token = [], None
                while True:
                    args = {"agentSpaceId": event["agentSpaceId"], "executionId": exec_id,
                            "order": "ASC", "limit": 100}
                    if token:
                        args["nextToken"] = token
                    page = agent.list_journal_records(**args)
                    records += page["records"]
                    token = page.get("nextToken")
                    if not token:
                        break

                # Group records into turns: a turn starts at each prompt.
                turn = None
                for r in records:
                    kind = type_map.get(r["recordType"])
                    if kind is None:
                        unknown_types[r["recordType"]] += 1
                        continue
                    if kind == "prompt":
                        if turn:
                            turns.append(turn)
                        turn = {"executionId": exec_id, "user": user,
                                "promptAt": ts(r["createdAt"]), "prompt": text_of(r["content"]),
                                "thinking": [], "tools": [], "response": "",
                                "firstResponseAt": None, "lastResponseAt": None}
                    elif turn and kind == "thinking":
                        turn["thinking"].append(text_of(r["content"]))
                    elif turn and kind == "tool":
                        turn["tools"].append(r["content"])
                    elif turn and kind == "response":
                        turn["response"] += text_of(r["content"])
                        turn["firstResponseAt"] = turn["firstResponseAt"] or ts(r["createdAt"])
                        turn["lastResponseAt"] = ts(r["createdAt"])
                if turn:
                    turns.append(turn)

            lines = []
            for t in turns:
                if t["lastResponseAt"]:
                    t["secondsToFirstResponse"] = (t["firstResponseAt"] - t["promptAt"]).total_seconds()
                    t["secondsToFinalResponse"] = (t["lastResponseAt"] - t["promptAt"]).total_seconds()
                    waits[t["user"]].append(t["secondsToFinalResponse"])
                t["toolCalls"] = len(t["tools"])
                lines.append(json.dumps(t, default=str))

            def pct(values, p):
                values = sorted(values)
                return values[min(len(values) - 1, int(len(values) * p))]

            summary = {
                "turns": len(turns),
                "unansweredTurns": sum(1 for t in turns if not t["lastResponseAt"]),
                "unknownRecordTypes": dict(unknown_types),
                "byUser": {u: {"turns": len(v), "p50Seconds": statistics.median(v),
                               "p90Seconds": pct(v, 0.9)} for u, v in waits.items()},
            }

            s3 = boto3.client("s3")
            prefix = f'devops-agent-chats/{event["runId"]}'
            s3.put_object(Bucket=event["bucket"], Key=f"{prefix}/turns.jsonl",
                          Body="\n".join(lines).encode(), ServerSideEncryption="aws:kms")
            s3.put_object(Bucket=event["bucket"], Key=f"{prefix}/summary.json",
                          Body=json.dumps(summary, indent=2).encode(), ServerSideEncryption="aws:kms")
            return {"turns": len(turns), "prefix": prefix,
                    "unknownRecordTypes": list(unknown_types)}
    outputs:
      - Name: ReportPrefix
        Selector: "$.Payload.prefix"
        Type: String
```

Example `RecordTypeMap`. The keys below are placeholders. Replace them with the types Step 0 showed you:

```json
{
  "<user message type>": "prompt",
  "<reasoning type>": "thinking",
  "<tool call type>": "tool",
  "<tool result type>": "tool",
  "<agent answer type>": "response"
}
```

Schedule the runbook daily with EventBridge Scheduler (`LookbackHours = 24`) so each run reads one day of chats.

### What the two response times mean

- **`secondsToFirstResponse`** is the time from the prompt until the agent starts answering. It is what the user feels as "is it doing anything?".
- **`secondsToFinalResponse`** is the time until the last part of the answer. It is the real wait for a complete answer, and the summary reports its p50 and p90 per user.

A high p90 together with many `toolCalls` usually means the agent is exploring too widely. That is a signal to give it a better runbook or skill for that type of question.

### Using the data to improve accuracy

`turns.jsonl` has one line per question, with the prompt, thinking, tool calls and response side by side. We use it in three ways:

1. **Review sample.** Every week, reviewers label a random sample of turns as correct, partly correct or wrong. Each label also notes the reason: wrong tool, missing data, or wrong conclusion from correct data.
2. **Fix the cause, not the answer.** Wrong tool or missing data usually means the agent space lacks an integration or a runbook. A wrong conclusion usually means the agent needs better instructions or a skill for that domain.
3. **Re-test.** Labelled questions become a regression set. After each change to the agent space, ask the same questions again and compare the answers.

### Things to check before running it

- **CloudTrail coverage.** `LookupEvents` only returns management events from the last 90 days. If your trail logs DevOps Agent chat calls as data events, or you need a longer history, query CloudTrail Lake or Athena instead and pass the execution IDs to the second step.
- **Event source.** The default `aidevops.amazonaws.com` is based on the service's API endpoint name. Confirm it against one event in your trail.
- **SDK version.** DevOps Agent is a new service. If the `aws:executeScript` runtime's boto3 has no `devops-agent` client, attach a zip with a newer boto3 to the document and import it from there.
- **Run time.** An `aws:executeScript` step can run for at most 600 seconds. If one day of chats takes longer, run the report more often or move `BuildReport` into a Lambda function.
- **Privacy.** Prompts and responses can contain incident details and customer data. Encrypt the bucket with KMS, restrict who can read it and set a lifecycle rule that matches your retention policy.
- **Permissions.** The role needs `cloudtrail:LookupEvents`, permission to call `ListJournalRecords` (check the DevOps Agent IAM action name in the Service Authorization Reference), `s3:PutObject` on the bucket and `kms:GenerateDataKey` on the key.

## Wrapping up

Both runbooks move routine work out of the platform team's queue. The access runbook keeps the control where it belongs: a manager approves in Jira, and the runbook checks that approval, grants access and removes it on time. The chat report turns DevOps Agent conversations into data the team can measure and review. Every run leaves a record in SSM Automation history and CloudTrail.

### References

- [IAM Identity Center CreateAccountAssignment](https://docs.aws.amazon.com/singlesignon/latest/APIReference/API_CreateAccountAssignment.html)
- [EventBridge Scheduler universal targets](https://docs.aws.amazon.com/scheduler/latest/UserGuide/managing-targets-universal.html)
- [AWS DevOps Agent ListJournalRecords](https://docs.aws.amazon.com/devopsagent/latest/APIReference/API_ListJournalRecords.html)
- [AWS DevOps Agent ListExecutions](https://docs.aws.amazon.com/devopsagent/latest/APIReference/API_ListExecutions.html)
- [Audit trails for autonomous agents with AWS DevOps Agent](https://aws.amazon.com/blogs/devops/audit-trails-for-autonomous-agents-with-aws-devops-agent/)
- [CloudTrail LookupEvents](https://docs.aws.amazon.com/awscloudtrail/latest/APIReference/API_LookupEvents.html)
