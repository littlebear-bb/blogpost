---
title: "Streaming Banking Apps with Amazon WorkSpaces Applications: An Automated Image Pipeline with EC2 Image Builder and SSM Automation"
date: 2026-12-02T10:00:00+07:00
description: "How to deliver core banking applications to users as streamed apps from a private network, and how to build and import the image automatically with EC2 Image Builder, EventBridge and SSM Automation."
tags: ["aws", "workspaces-applications", "appstream", "ec2-image-builder", "ssm", "security"]
categories: ["Cloud"]
---

Banking staff need to use internal applications every day: core banking clients, loan origination tools, payment back-office consoles. Those applications talk to systems that should never be reachable from a laptop on home Wi-Fi.

This post shows how I deliver those applications with **Amazon WorkSpaces Applications** (formerly Amazon AppStream 2.0). The user's device only receives pixels. The application runs inside a private VPC next to the systems it needs. Then I'll show how the application image is built by **EC2 Image Builder** and imported into WorkSpaces Applications automatically by an **SSM Automation** runbook, so nobody has to click through an image builder by hand.

## Why stream the applications instead of installing them

With a traditional setup, the banking client is installed on each workstation, and each workstation needs a network path (VPN, branch network) to the backend. That gives you three problems:

- **Network exposure.** Every endpoint is a potential entry point into the network that hosts core banking.
- **Data on endpoints.** Reports, exports and cached data end up on local disks.
- **Patching drift.** Hundreds of machines run slightly different versions of the client.

WorkSpaces Applications changes the model. The application runs on fleet instances inside your VPC. The user connects through a browser or the WorkSpaces Applications client and gets a streamed window of the application. Nothing but the display stream and input events crosses to the user's device. The same goes for the browser: Chrome runs on the fleet instance, so web content never reaches the user's machine either.

## Target architecture

```text
 Users (browser / client)
        |
        |  HTTPS streaming (via interface VPC endpoint or public endpoint)
        v
+------------------------------ Banking VPC -------------------------------+
|                                                                          |
|  Private subnets (no direct Internet Gateway route)                      |
|  +-----------------------------+        +-------------------------+      |
|  | WorkSpaces Applications     | -----> | Core banking APIs /     |      |
|  | fleet (Windows instances)   |   SG   | databases               |      |
|  | - Bank Teller client        |        +-------------------------+      |
|  | - Google Chrome             |                                         |
|  +-----------------------------+                                         |
|       |                  |                                               |
|       |                  +-- VPC endpoints: SSM, S3, CloudWatch Logs, STS|
|       | outbound web traffic only                                        |
|       v                                                                  |
|  Firewall subnet: AWS Network Firewall (domain allowlist)                |
|       |                                                                  |
|       v                                                                  |
|  Public subnet: NAT Gateway --> Internet Gateway --> allowed sites       |
|                                                                          |
+---------------------------|----------------------------------------------+
                            | Direct Connect / Site-to-Site VPN
                            v
                    On-premises data center
```

The design decisions that matter:

1. **Fleet in private subnets, with controlled outbound internet.** Fleet instances get elastic network interfaces in your subnets. Security groups allow traffic to the specific backend ports the applications need, plus outbound HTTPS for the browser. Users in this setup also need Google Chrome to reach a few external sites (regulator portals, card scheme portals, vendor documentation), so the fleet does need a path to the internet. Keep it outbound only:
   - Do **not** use the fleet's *default internet access* option. It places instances in a public subnet with public IP addresses. Leave it off and route the private subnets through a NAT Gateway instead. The fleet has no inbound path from the internet.
   - Put **AWS Network Firewall** (or your existing web proxy) between the private subnets and the NAT Gateway. Use a stateful domain list rule that only allows the sites users need and drops everything else. Add **Route 53 Resolver DNS Firewall** to block lookups for unwanted domains.
   - Enforce the same allowlist in Chrome itself with policies baked into the image (see the Chrome component in Step 1). The network control protects you if the browser policy is bypassed, and the browser policy gives users a clear "blocked" page instead of a timeout.
2. **Private streaming path.** Create an interface VPC endpoint for WorkSpaces Applications streaming and attach it to the stack, so streaming traffic from your corporate network reaches the fleet through the VPC instead of the public endpoint.
3. **Identity from your IdP.** Federate with SAML 2.0 (Microsoft Entra ID, Okta, AD FS) and enforce MFA there. Users never get AWS credentials.
4. **Lock down the stack.** In the stack's user settings, disable clipboard copy from the session to the local device, file upload and download, and local printing unless a business process requires them. Together with the egress allowlist, this is what keeps customer data inside the VPC: users cannot copy it out to their device, and Chrome can only reach approved sites.
5. **Non-persistent sessions.** Fleet instances are reset after each session. Do not enable home folders unless you have a clear need, and if you do, keep the S3 bucket encrypted and private.
6. **Audit.** Send application and Windows event logs to CloudWatch Logs, enable CloudTrail for the WorkSpaces Applications API, and record who used which stack and when.

## The image problem

Every fleet runs from an image. The classic way to build one is to start a WorkSpaces Applications *image builder*, connect to it, install the applications, run Image Assistant and create the image. That works, but it is manual, slow to repeat every Patch Tuesday, and hard to audit.

WorkSpaces Applications now has the `CreateImportedImage` API, which creates a WorkSpaces Applications image **from an EC2 AMI that you own**. That means you can build the AMI with the same tooling you already use for EC2 (EC2 Image Builder components, hardening, tests) and import it at the end. The API also lets you:

- Declare the **application catalog** (`AppCatalogConfig`): which executables users see, with icon, working directory and launch parameters.
- Pick the **agent version** (`AgentSoftwareVersion`): `CURRENT_LATEST` pins the agent available at import time, `ALWAYS_LATEST` keeps it updated.
- Run a **runtime validation** (`RuntimeValidationConfig`): WorkSpaces Applications launches a test instance of the intended instance type to check streaming works.
- Do a **dry run** (`DryRun`) that validates the request without creating the image.

Read the [import image requirements](https://docs.aws.amazon.com/appstream2/latest/developerguide/import-image.html) before you start. Two points caught my attention:

- The imported image uses at least 200 GB of storage, even if your AMI is smaller.
- Applications that WorkSpaces Applications provides as license-included (for example Microsoft Office) must not be baked into the AMI. Use the license-included applications feature instead.

If you target **Windows Server 2025**, the AMI must use UEFI boot and NitroTPM v2. EC2 Image Builder cannot set NitroTPM on its output, because TPM support can only be set when an AMI is first registered. [Cevo's write-up](https://cevo.com.au/post/how-to-automate-workspaces-applications-appstream-2-0-image-builds-with-ec2-image-builder/) covers the extra re-registration step. The pipeline in this post uses Windows Server 2022 to keep things simple, and starts every import with a dry run so requirement problems fail early with a clear message.

## Pipeline overview

```text
EC2 Image Builder pipeline (scheduled, e.g. monthly after Patch Tuesday)
   |  components: Windows updates, banking client, hardening, tests
   v
AMI (state AVAILABLE)
   |
   |  EventBridge rule: "EC2 Image Builder Image State Change" -> AVAILABLE
   v
SSM Automation runbook "ImportToWorkSpacesApplications"
   1. Get the AMI ID from the Image Builder image ARN
   2. Dry-run CreateImportedImage
   3. CreateImportedImage (with app catalog + runtime validation)
   4. Wait until the WorkSpaces Applications image is AVAILABLE
   5. (Optional) point the fleet at the new image
```

Each piece does one job. Image Builder owns "what is on the machine". SSM Automation owns "get it into WorkSpaces Applications". EventBridge connects them, so a pipeline run ends with an image ready to stream.

## Step 1: Image Builder component for the banking client

A component is a YAML document with build and test phases. This one installs a (fictional) teller client from a private S3 bucket. The build instance reaches S3 through a gateway endpoint. Note that the Amazon-managed `update-windows` component needs to reach Windows Update, so the build subnet uses the same NAT and firewall path as the fleet.

```yaml
name: InstallBankTellerClient
description: Install the Bank Teller desktop client
schemaVersion: 1.0

phases:
  - name: build
    steps:
      - name: DownloadInstaller
        action: S3Download
        inputs:
          - source: s3://my-bank-artifacts/teller/BankTeller-4.2.1.msi
            destination: C:\Installers\BankTeller.msi

      - name: InstallClient
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              $p = Start-Process msiexec.exe -Wait -PassThru -ArgumentList '/i C:\Installers\BankTeller.msi /qn /norestart'
              if ($p.ExitCode -ne 0) { throw "Installer failed with exit code $($p.ExitCode)" }

      - name: Cleanup
        action: ExecutePowerShell
        inputs:
          commands:
            - Remove-Item -Recurse -Force C:\Installers

  - name: test
    steps:
      - name: VerifyInstalled
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              if (-not (Test-Path 'C:\Program Files\BankTeller\Teller.exe')) {
                throw 'Teller.exe not found'
              }
```

A second component installs Google Chrome from the enterprise MSI and applies Chrome policies through the registry. The policies block every URL except an allowlist, block downloads, and turn off incognito mode and the password manager. Replace the example domains with the sites your users actually need, and keep them in sync with the Network Firewall domain list.

```yaml
name: InstallChromeLockedDown
description: Install Google Chrome Enterprise with an URL allowlist
schemaVersion: 1.0

phases:
  - name: build
    steps:
      - name: DownloadChrome
        action: S3Download
        inputs:
          - source: s3://my-bank-artifacts/chrome/GoogleChromeStandaloneEnterprise64.msi
            destination: C:\Installers\Chrome.msi

      - name: InstallChrome
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              $p = Start-Process msiexec.exe -Wait -PassThru -ArgumentList '/i C:\Installers\Chrome.msi /qn /norestart'
              if ($p.ExitCode -ne 0) { throw "Chrome installer failed with exit code $($p.ExitCode)" }
              Remove-Item -Recurse -Force C:\Installers

      - name: ApplyChromePolicies
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              $base = 'HKLM:\SOFTWARE\Policies\Google\Chrome'
              New-Item -Path $base -Force | Out-Null
              # 3 = block all downloads, 1 = incognito disabled
              Set-ItemProperty -Path $base -Name DownloadRestrictions -Value 3 -Type DWord
              Set-ItemProperty -Path $base -Name IncognitoModeAvailability -Value 1 -Type DWord
              Set-ItemProperty -Path $base -Name PasswordManagerEnabled -Value 0 -Type DWord
              Set-ItemProperty -Path $base -Name BrowserSignin -Value 0 -Type DWord
              Set-ItemProperty -Path $base -Name SyncDisabled -Value 1 -Type DWord

              # Block everything, then allow specific sites
              New-Item -Path "$base\URLBlocklist" -Force | Out-Null
              Set-ItemProperty -Path "$base\URLBlocklist" -Name '1' -Value '*'
              New-Item -Path "$base\URLAllowlist" -Force | Out-Null
              $allow = @('regulator.example.gov', 'portal.cardscheme.example', 'docs.vendor.example')
              for ($i = 0; $i -lt $allow.Count; $i++) {
                Set-ItemProperty -Path "$base\URLAllowlist" -Name ($i + 1).ToString() -Value $allow[$i]
              }

  - name: test
    steps:
      - name: VerifyChrome
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              if (-not (Test-Path 'C:\Program Files\Google\Chrome\Application\chrome.exe')) {
                throw 'chrome.exe not found'
              }
              if ((Get-ItemProperty 'HKLM:\SOFTWARE\Policies\Google\Chrome').DownloadRestrictions -ne 3) {
                throw 'Chrome policies not applied'
              }
```

Chrome's auto-update service is not useful on non-persistent fleet instances, because every session starts from the image. Chrome gets updated when the monthly pipeline downloads a newer MSI into the S3 bucket.

Combine both components in an image recipe with:

- An AWS-managed Windows Server 2022 base image as the parent.
- The Amazon-managed `update-windows` component, so every build starts fully patched.
- Your hardening component (CIS or your bank's baseline). Test the baseline with streaming early. Some settings, such as aggressive RDP or service restrictions, can break the WorkSpaces Applications agent.

Attach the recipe to a pipeline with a schedule, an infrastructure configuration that uses a private subnet, and an instance profile with `AmazonSSMManagedInstanceCore` and `EC2InstanceProfileForImageBuilder`.

## Step 2: IAM role that WorkSpaces Applications uses to read the AMI

`CreateImportedImage` needs a role that WorkSpaces Applications can assume. It needs to describe the AMI and modify its attributes. Trust policy:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Principal": { "Service": "appstream.amazonaws.com" },
      "Action": "sts:AssumeRole"
    }
  ]
}
```

Permissions policy (scope it further with conditions on AMI tags if your account has many images):

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Effect": "Allow",
      "Action": ["ec2:DescribeImages", "ec2:ModifyImageAttribute"],
      "Resource": "*"
    }
  ]
}
```

If the AMI's snapshots are encrypted with a customer managed KMS key, the key policy must also allow WorkSpaces Applications to use it.

## Step 3: The SSM Automation runbook

The runbook mostly uses `aws:executeAwsApi` and `aws:waitForAwsResourceProperty`, so there is no Lambda function to maintain. The dry run is the exception: when validation passes, `CreateImportedImage` with `DryRun` answers with a `DryRunOperationException` (HTTP 412). An `aws:executeAwsApi` step would treat that as a failure, so the dry run runs in a short `aws:executeScript` step that catches it.

```yaml
schemaVersion: "0.3"
description: Import an EC2 Image Builder AMI into Amazon WorkSpaces Applications.
assumeRole: "{{ AutomationAssumeRole }}"

parameters:
  ImageBuilderImageArn:
    type: String
    description: ARN of the Image Builder image (from the EventBridge event).
  ImportRoleArn:
    type: String
    description: Role that WorkSpaces Applications assumes to read the AMI.
  ImagePrefix:
    type: String
    default: bank-teller
  ValidationInstanceType:
    type: String
    default: stream.standard.large
  FleetName:
    type: String
    default: ""
    description: Optional. If set, the fleet is updated to the new image.
  AutomationAssumeRole:
    type: String

mainSteps:
  - name: GetAmiId
    action: aws:executeAwsApi
    inputs:
      Service: imagebuilder
      Api: GetImage
      imageBuildVersionArn: "{{ ImageBuilderImageArn }}"
    outputs:
      - Name: AmiId
        Selector: "$.image.outputResources.amis[0].image"
        Type: String

  - name: DryRunImport
    action: aws:executeScript
    inputs:
      Runtime: python3.11
      Handler: handler
      InputPayload:
        name: "{{ ImagePrefix }}-{{ automation:EXECUTION_ID }}"
        amiId: "{{ GetAmiId.AmiId }}"
        roleArn: "{{ ImportRoleArn }}"
      Script: |
        import boto3

        def handler(event, context):
            client = boto3.client("appstream")
            try:
                client.create_imported_image(
                    Name=event["name"],
                    SourceAmiId=event["amiId"],
                    IamRoleArn=event["roleArn"],
                    DryRun=True,
                )
            except client.exceptions.DryRunOperationException:
                # Raised when all validation checks pass.
                return {"result": "validation passed"}
            return {"result": "validation passed"}

  - name: ImportImage
    action: aws:executeAwsApi
    inputs:
      Service: appstream
      Api: CreateImportedImage
      Name: "{{ ImagePrefix }}-{{ automation:EXECUTION_ID }}"
      DisplayName: "Bank Teller"
      SourceAmiId: "{{ GetAmiId.AmiId }}"
      IamRoleArn: "{{ ImportRoleArn }}"
      AgentSoftwareVersion: CURRENT_LATEST
      RuntimeValidationConfig:
        IntendedInstanceType: "{{ ValidationInstanceType }}"
      AppCatalogConfig:
        - Name: BankTeller
          DisplayName: "Bank Teller"
          AbsoluteAppPath: 'C:\Program Files\BankTeller\Teller.exe'
          WorkingDirectory: 'C:\Program Files\BankTeller'
        - Name: Chrome
          DisplayName: "Google Chrome"
          AbsoluteAppPath: 'C:\Program Files\Google\Chrome\Application\chrome.exe'
    outputs:
      - Name: ImageName
        Selector: "$.Image.Name"
        Type: String

  - name: WaitForImage
    action: aws:waitForAwsResourceProperty
    timeoutSeconds: 10800
    inputs:
      Service: appstream
      Api: DescribeImages
      Names:
        - "{{ ImportImage.ImageName }}"
      PropertySelector: "$.Images[0].State"
      DesiredValues:
        - AVAILABLE

  - name: ShouldUpdateFleet
    action: aws:branch
    inputs:
      Choices:
        - NextStep: UpdateFleet
          Not:
            Variable: "{{ FleetName }}"
            StringEquals: ""
    isEnd: true

  - name: UpdateFleet
    action: aws:executeAwsApi
    isEnd: true
    inputs:
      Service: appstream
      Api: UpdateFleet
      Name: "{{ FleetName }}"
      ImageName: "{{ ImportImage.ImageName }}"
```

Notes on the runbook:

- **Dry run first.** If the AMI breaks an import requirement, the API raises a different error (for example `IncompatibleImageException` or `InvalidRoleException`). The execution then fails at `DryRunImport` with that message, before anything is created.
- **Waiting.** Import plus runtime validation can take a long time, so the wait step allows three hours. If the image ends in `FAILED`, the wait step times out and the execution fails. Check the image's error details with `aws appstream describe-images --names <name>`.
- **Fleet update.** Leave `FleetName` empty for production and promote the image after testing on a staging fleet. When you update a running fleet's image, new sessions use the new image after instances are replaced. Existing sessions continue on the old one.
- **Automation role.** The role in `AutomationAssumeRole` needs `imagebuilder:GetImage`, `appstream:CreateImportedImage`, `appstream:DescribeImages`, `appstream:UpdateFleet`, and `iam:PassRole` on the import role.

## Step 4: Connect Image Builder to the runbook with EventBridge

Image Builder publishes an `EC2 Image Builder Image State Change` event to the default event bus. Match images that became `AVAILABLE`:

```json
{
  "source": ["aws.imagebuilder"],
  "detail-type": ["EC2 Image Builder Image State Change"],
  "detail": {
    "state": { "status": ["AVAILABLE"] }
  }
}
```

Set the rule target to the SSM Automation runbook. Use an input transformer to pass the image ARN (the first entry in `resources`) as the runbook parameter. SSM Automation parameters are lists of strings:

```json
{
  "InputPathsMap": { "imageArn": "$.resources[0]" },
  "InputTemplate": "{\"ImageBuilderImageArn\": [<imageArn>], \"ImportRoleArn\": [\"arn:aws:iam::111122223333:role/WSAppsImageImportRole\"], \"AutomationAssumeRole\": [\"arn:aws:iam::111122223333:role/WSAppsImportAutomationRole\"]}"
}
```

If several pipelines run in the account, add a filter on the image ARN prefix in the event pattern so only the banking pipeline triggers the import.

## Operating it

- **Monthly cadence.** Schedule the Image Builder pipeline for the week after Patch Tuesday. The import runs by itself, and the team only reviews the result and promotes the image to the production fleet.
- **Notifications.** Add an EventBridge rule on SSM Automation execution status changes (`Failed`, `TimedOut`) that sends to an SNS topic or chat channel.
- **Rollback.** Keep the previous WorkSpaces Applications image. Rolling back is one `UpdateFleet` call with the old image name.
- **Clean up.** Imported images and AMIs both cost storage. Use an Image Builder lifecycle policy for AMIs and delete old WorkSpaces Applications images after a retention period your auditors agree with.

## Wrapping up

The user's device never joins the banking network, internet access is outbound only and limited to an allowlist, data stays inside the VPC, and every application change goes through a versioned pipeline: component, recipe, AMI, imported image, fleet. Each step leaves a record in Image Builder, SSM Automation history and CloudTrail. Auditors can follow that trail, and a single person could not reproduce it by hand every month.

### References

- [Import an image into WorkSpaces Applications](https://docs.aws.amazon.com/appstream2/latest/developerguide/import-image.html)
- [CreateImportedImage API reference](https://docs.aws.amazon.com/appstream2/latest/APIReference/API_CreateImportedImage.html)
- [Use EventBridge with Image Builder pipelines](https://docs.aws.amazon.com/imagebuilder/latest/userguide/ev-rules-for-pipeline.html)
- [EC2 Image Builder events reference](https://docs.aws.amazon.com/eventbridge/latest/ref/events-ref-imagebuilder.html)
- [Chrome Enterprise policy list](https://chromeenterprise.google/policies/)
- [Cevo: Automating WorkSpaces Applications image builds with EC2 Image Builder](https://cevo.com.au/post/how-to-automate-workspaces-applications-appstream-2-0-image-builds-with-ec2-image-builder/)
