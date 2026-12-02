---
title: "Streaming Banking Apps with Amazon WorkSpaces Applications: An Automated Image Pipeline with EC2 Image Builder and SSM Automation"
date: 2026-12-02T10:00:00+07:00
description: "How to deliver core banking applications to users as streamed apps from a private network, and how to build and import the image automatically with EC2 Image Builder, EventBridge and SSM Automation."
tags: ["aws", "workspaces-applications", "appstream", "ec2-image-builder", "ssm", "security"]
categories: ["Cloud"]
---

Banking staff need to use internal applications every day: core banking clients, loan origination tools, payment back-office consoles. Those applications talk to systems that should never be reachable from a laptop on home Wi-Fi.

This post shows how I deliver those applications with **Amazon WorkSpaces Applications** (formerly Amazon AppStream 2.0). The user's device only receives pixels. The application runs on AWS, inside the bank's private network, next to the systems it needs. Then I'll show how the application image is built by **EC2 Image Builder** and imported into WorkSpaces Applications automatically by an **SSM Automation** runbook, so nobody has to click through an image builder by hand.

## Why stream the applications instead of installing them

With a traditional setup, the banking client is installed on each workstation, and each workstation needs a network path (VPN, branch network) to the backend. That gives you three problems:

- **Network exposure.** Every endpoint is a potential entry point into the network that hosts core banking.
- **Data on endpoints.** Reports, exports and cached data end up on local disks.
- **Patching drift.** Hundreds of machines run slightly different versions of the client.

WorkSpaces Applications changes the model. The application runs on fleet instances on AWS. The user connects through a browser or the WorkSpaces Applications client and gets a streamed window of the application. Nothing but the display stream and input events crosses to the user's device.

## How it works for the user

```text
 User's laptop / branch PC                      AWS
+-------------------------+          +-----------------------------------+
| Browser or WorkSpaces   |  pixels  | WorkSpaces Applications fleet     |
| Applications client     | <------> |  - Bank Teller client             |
|                         |  input   |  - Other apps (e.g. Chrome)       |
| (no banking app         |          |            |                      |
|  installed locally)     |          |            v                      |
+-------------------------+          |  Banking systems (private network)|
                                     +-----------------------------------+
```

The idea is simple: users do not open banking applications on their own machines. They sign in to WorkSpaces Applications, pick an application from the catalog, and the application opens in a streamed window. The application itself runs on a fleet instance on AWS, inside the bank's private network, next to the systems it talks to.

A few principles keep this setup safe:

1. **Applications run on the fleet, not on the device.** The banking client and any other application users need are installed only in the image. The user's device needs nothing except a browser or the WorkSpaces Applications client.
2. **Only the fleet can reach banking systems.** The private network allows traffic from the fleet to the backend. Users' devices have no direct path to it.
3. **Sign-in through the bank's identity provider.** Federate with SAML 2.0 and enforce MFA there. Users never get AWS credentials.
4. **Clipboard and file transfer for daily work.** Users need to move data between their device and the session, for example pasting a customer ID into the teller client or uploading a scanned document. In the stack's user settings, allow copy and paste in both directions and allow file upload and download. Leave local printing off unless a business process needs it. This makes it possible for data to leave the session, so pair it with the bank's data loss prevention policy and keep the session logs for audit.
5. **Clean sessions.** Fleet instances are reset after each session, so nothing a user did is left behind for the next one. That includes uploaded files: users should download anything they need before they end the session.

The network design behind this (subnets, routing, internet access for the fleet) depends on each bank's environment. I'll cover it in a separate post.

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
[ec2-image-builder stack]
EC2 Image Builder pipeline (scheduled, e.g. monthly after Patch Tuesday)
   |  components: update-windows, build.yaml, hardening.yaml, test.yaml
   v
AMI (state AVAILABLE)
   |
[workspaces stack]
   |  EventBridge rule: "EC2 Image Builder Image State Change" -> AVAILABLE
   v
SSM Automation runbook "ImportToWorkSpacesApplications"
(workspaces/ssm/import-to-workspaces-applications.yaml)
   1. Get the AMI ID from the Image Builder image ARN
   2. Dry-run CreateImportedImage
   3. CreateImportedImage (with app catalog + runtime validation)
   4. Wait until the WorkSpaces Applications image is AVAILABLE
   5. (Optional) point the fleet at the new image
   v
WorkSpaces Applications fleet + stack -> users
```

Each piece does one job. Image Builder owns "what is on the machine". SSM Automation owns "get it into WorkSpaces Applications". EventBridge connects them, so a pipeline run ends with an image ready to stream.

## Project layout

The infrastructure is written in Terraform and split into two stacks. Each stack owns one side of the pipeline and is deployed on its own. One small part, the entitlements, is a CloudFormation template that Terraform deploys. Step 5 explains why.

- **`ec2-image-builder` stack:** everything about the image. It holds the Image Builder components, the image recipe, the infrastructure configuration and the pipeline.
- **`workspaces` stack:** everything about WorkSpaces Applications. It holds the SSM Automation runbook that imports the image, the EventBridge rule that triggers it, the import IAM role, the fleet, the WorkSpaces Applications stack and the entitlements.

```text
image-pipeline/
├── ec2-image-builder/                 # stack 1: build the image
│   ├── components/
│   │   ├── build.yaml                 # install the business applications
│   │   ├── hardening.yaml             # OS hardening baseline
│   │   └── test.yaml                  # checks that run on a test instance
│   └── *.tf                           # components, recipe, infra config, pipeline
└── workspaces/                        # stack 2: import and stream the image
    ├── ssm/
    │   └── import-to-workspaces-applications.yaml   # SSM Automation runbook
    ├── cloudformation/
    │   └── entitlements.yaml          # entitlements (deployed by Terraform)
    └── *.tf                           # EventBridge rule, IAM roles, fleet, stack
```

"Stack" means two things here. The two folders are infrastructure stacks. Inside the `workspaces` stack there is also a WorkSpaces Applications *stack* resource, which controls user settings and which fleet users connect to.

This split keeps changes small and easy to review:

- Adding an application only touches `build.yaml` and `test.yaml` in the image stack.
- A security review of the OS only needs to read `hardening.yaml`.
- Changing fleet size, user settings or the import logic only touches the `workspaces` stack, and never triggers an image rebuild.

You can add more components the same way, for example `config.yaml` for registry settings or fonts.

Deploy the `ec2-image-builder` stack first and run the pipeline once. The fleet in the `workspaces` stack needs an image to start from, so create it after the first import succeeds.

## Step 1: Image Builder components (`ec2-image-builder` stack)

### ec2-image-builder/components/build.yaml

This component installs the business applications. The example installs a (fictional) Bank Teller client and Google Chrome from a private S3 bucket. Every application follows the same pattern: download the installer, install it silently, fail the build if the installer returns an error. The build instance needs access to the bucket and to Windows Update.

```yaml
name: BuildApplications
description: Install business applications for WorkSpaces Applications
schemaVersion: 1.0

phases:
  - name: build
    steps:
      - name: DownloadInstallers
        action: S3Download
        inputs:
          - source: s3://my-bank-artifacts/teller/BankTeller-4.2.1.msi
            destination: C:\Installers\BankTeller.msi
          - source: s3://my-bank-artifacts/chrome/GoogleChromeStandaloneEnterprise64.msi
            destination: C:\Installers\Chrome.msi

      - name: InstallApplications
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              foreach ($msi in @('C:\Installers\BankTeller.msi', 'C:\Installers\Chrome.msi')) {
                $p = Start-Process msiexec.exe -Wait -PassThru -ArgumentList "/i `"$msi`" /qn /norestart"
                if ($p.ExitCode -ne 0) { throw "$msi failed with exit code $($p.ExitCode)" }
              }

      - name: Cleanup
        action: ExecutePowerShell
        inputs:
          commands:
            - Remove-Item -Recurse -Force C:\Installers
```

### ec2-image-builder/components/hardening.yaml

This component applies the OS baseline. The settings below are a small example. In practice this file holds your bank's baseline (for example CIS Benchmark for Windows Server). Test it with streaming early: some settings, such as strict RDP or service restrictions, can break the WorkSpaces Applications agent.

```yaml
name: Hardening
description: OS hardening baseline
schemaVersion: 1.0

phases:
  - name: build
    steps:
      - name: DisableSmb1
        action: ExecutePowerShell
        inputs:
          commands:
            - Set-SmbServerConfiguration -EnableSMB1Protocol $false -Force

      - name: DisableLlmnr
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              $key = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows NT\DNSClient'
              New-Item -Path $key -Force | Out-Null
              Set-ItemProperty -Path $key -Name EnableMulticast -Value 0 -Type DWord

      - name: EnableFirewall
        action: ExecutePowerShell
        inputs:
          commands:
            - Set-NetFirewallProfile -Profile Domain,Private,Public -Enabled True
```

### ec2-image-builder/components/test.yaml

This component only has a `test` phase. Image Builder runs it on a separate test instance launched from the new AMI, so it checks the real image rather than the build instance. If any check fails, the pipeline stops and no AMI is distributed, so nothing gets imported.

```yaml
name: TestImage
description: Verify applications and hardening on the new image
schemaVersion: 1.0

phases:
  - name: test
    steps:
      - name: VerifyApplications
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              $apps = @(
                'C:\Program Files\BankTeller\Teller.exe',
                'C:\Program Files\Google\Chrome\Application\chrome.exe'
              )
              foreach ($app in $apps) {
                if (-not (Test-Path $app)) { throw "$app not found" }
              }

      - name: VerifyHardening
        action: ExecutePowerShell
        inputs:
          commands:
            - |
              if ((Get-SmbServerConfiguration).EnableSMB1Protocol) { throw 'SMBv1 is still enabled' }
              $off = Get-NetFirewallProfile | Where-Object { -not $_.Enabled }
              if ($off) { throw "Firewall disabled on: $($off.Name -join ', ')" }
```

### Register the components and build the recipe

In the `ec2-image-builder` stack, Terraform turns each file into an Image Builder component and lists them in the recipe in order:

```hcl
locals {
  region = "ap-southeast-1"
}

resource "aws_imagebuilder_component" "bank" {
  for_each = toset(["build", "hardening", "test"])

  name     = "bank-${each.key}"
  version  = "1.0.0"
  platform = "Windows"
  data     = file("${path.module}/components/${each.key}.yaml")
}

resource "aws_imagebuilder_image_recipe" "bank" {
  name         = "bank-workspaces-applications"
  version      = "1.0.0"
  parent_image = "arn:aws:imagebuilder:${local.region}:aws:image/windows-server-2022-english-full-base-x86/x.x.x"

  # Order matters: patch, install, harden, test
  component {
    component_arn = "arn:aws:imagebuilder:${local.region}:aws:component/update-windows/x.x.x"
  }
  component {
    component_arn = aws_imagebuilder_component.bank["build"].arn
  }
  component {
    component_arn = aws_imagebuilder_component.bank["hardening"].arn
  }
  component {
    component_arn = aws_imagebuilder_component.bank["test"].arn
  }
}
```

The `x.x.x` versions always pick the latest AWS-managed Windows Server 2022 base image and the latest `update-windows` component. Attach the recipe to an `aws_imagebuilder_image_pipeline` with a schedule, an infrastructure configuration for the build instance, and an instance profile with `AmazonSSMManagedInstanceCore` and `EC2InstanceProfileForImageBuilder`.

When you change a component file, bump its `version` (`1.0.1`, `1.1.0`, ...) and the recipe `version`. Image Builder components are immutable, so every image can be traced to the exact component versions it was built from.

## Step 2: IAM role that WorkSpaces Applications uses to read the AMI (`workspaces` stack)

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

## Step 3: The SSM Automation runbook (`workspaces` stack)

### workspaces/ssm/import-to-workspaces-applications.yaml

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

### Register the runbook

In the `workspaces` stack, Terraform registers the file as an SSM Automation document:

```hcl
resource "aws_ssm_document" "import" {
  name            = "ImportToWorkSpacesApplications"
  document_type   = "Automation"
  document_format = "YAML"
  content         = file("${path.module}/ssm/import-to-workspaces-applications.yaml")
}
```

When you edit the YAML file, `terraform apply` updates the document. The EventBridge rule in Step 4 points at this document.

## Step 4: Connect Image Builder to the runbook with EventBridge (`workspaces` stack)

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

## Step 5: Entitlements with CloudFormation (`workspaces` stack)

Not every user should see every application. A teller needs Bank Teller and Chrome, while a back-office user may only need Chrome. **Entitlements** control this. Each entitlement matches a SAML attribute from the identity provider (for example `groups`) and lists the applications that group can open in the stack. Entitlements only apply to SAML 2.0 federated users.

This is the one part I deploy with CloudFormation instead of plain Terraform resources. The reason is API rate limiting. Each entitlement and each application association is a separate AppStream API call. When many of them are created at the same time, the API answers `Rate exceeded` and the deployment fails halfway. In CloudFormation, `DependsOn` forces resources to be created one after another, so the calls stay under the limit.

### workspaces/cloudformation/entitlements.yaml

```yaml
AWSTemplateFormatVersion: "2010-09-09"
Description: WorkSpaces Applications entitlements, created one at a time to avoid API rate limits

Parameters:
  StackName:
    Type: String

Resources:
  TellersEntitlement:
    Type: AWS::AppStream::Entitlement
    Properties:
      Name: tellers
      StackName: !Ref StackName
      AppVisibility: ASSOCIATED
      Attributes:
        - Name: groups
          Value: Tellers

  BackOfficeEntitlement:
    Type: AWS::AppStream::Entitlement
    DependsOn: TellersEntitlement
    Properties:
      Name: back-office
      StackName: !Ref StackName
      AppVisibility: ASSOCIATED
      Attributes:
        - Name: groups
          Value: BackOffice

  TellersBankTeller:
    Type: AWS::AppStream::ApplicationEntitlementAssociation
    DependsOn: BackOfficeEntitlement
    Properties:
      StackName: !Ref StackName
      EntitlementName: tellers
      ApplicationIdentifier: BankTeller

  TellersChrome:
    Type: AWS::AppStream::ApplicationEntitlementAssociation
    DependsOn: TellersBankTeller
    Properties:
      StackName: !Ref StackName
      EntitlementName: tellers
      ApplicationIdentifier: Chrome

  BackOfficeChrome:
    Type: AWS::AppStream::ApplicationEntitlementAssociation
    DependsOn: TellersChrome
    Properties:
      StackName: !Ref StackName
      EntitlementName: back-office
      ApplicationIdentifier: Chrome
```

Notes on the template:

- **The chain.** Each resource depends on the one before it, so CloudFormation creates them strictly in sequence. Deployment is slower, but it does not hit the rate limit.
- **`AppVisibility: ASSOCIATED`** means users only see the applications associated with their entitlement. `ALL` would show every application in the stack.
- **`ApplicationIdentifier`** is the application `Name` from the `AppCatalogConfig` in the import runbook (`BankTeller`, `Chrome`). Keep the names in sync.

### Deploy it from Terraform

Terraform deploys the template with `aws_cloudformation_stack`, so it is still part of the `workspaces` stack and goes through the same `terraform plan` and `terraform apply`:

```hcl
resource "aws_cloudformation_stack" "entitlements" {
  name          = "workspaces-applications-entitlements"
  template_body = file("${path.module}/cloudformation/entitlements.yaml")

  parameters = {
    StackName = aws_appstream_stack.bank.name
  }
}
```

## Operating it

- **Monthly cadence.** Schedule the Image Builder pipeline for the week after Patch Tuesday. The import runs by itself, and the team only reviews the result and promotes the image to the production fleet.
- **Notifications.** Add an EventBridge rule on SSM Automation execution status changes (`Failed`, `TimedOut`) that sends to an SNS topic or chat channel.
- **Rollback.** Keep the previous WorkSpaces Applications image. Rolling back is one `UpdateFleet` call with the old image name.
- **Clean up.** Imported images and AMIs both cost storage. Use an Image Builder lifecycle policy for AMIs and delete old WorkSpaces Applications images after a retention period your auditors agree with.

## Wrapping up

Users open banking applications through WorkSpaces Applications instead of on their own machines, so their devices never join the banking network. Every application change goes through a versioned pipeline: component, recipe, AMI, imported image, fleet. Each step leaves a record in Image Builder, SSM Automation history and CloudTrail. Auditors can follow that trail, and a single person could not reproduce it by hand every month.

### References

- [Import an image into WorkSpaces Applications](https://docs.aws.amazon.com/appstream2/latest/developerguide/import-image.html)
- [CreateImportedImage API reference](https://docs.aws.amazon.com/appstream2/latest/APIReference/API_CreateImportedImage.html)
- [Use EventBridge with Image Builder pipelines](https://docs.aws.amazon.com/imagebuilder/latest/userguide/ev-rules-for-pipeline.html)
- [EC2 Image Builder events reference](https://docs.aws.amazon.com/eventbridge/latest/ref/events-ref-imagebuilder.html)
- [AWS::AppStream::Entitlement (CloudFormation)](https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-appstream-entitlement.html)
- [AWS::AppStream::ApplicationEntitlementAssociation (CloudFormation)](https://docs.aws.amazon.com/AWSCloudFormation/latest/TemplateReference/aws-resource-appstream-applicationentitlementassociation.html)
- [Prevent "Rate exceeded" errors in CloudFormation](https://repost.aws/knowledge-center/cloudformation-rate-exceeded-error)
- [Cevo: Automating WorkSpaces Applications image builds with EC2 Image Builder](https://cevo.com.au/post/how-to-automate-workspaces-applications-appstream-2-0-image-builds-with-ec2-image-builder/)
