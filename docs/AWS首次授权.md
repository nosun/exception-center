# AWS 异常中心首次授权

目标账号 `565898366199`，区域 `us-west-2`。本机 Profile `drw-exception-deploy` 当前解析到 `arn:aws:iam::565898366199:user/ec2-user`。

首次预检时，STS 和原 `dorris-events-production` 读取正常，但新异常 Stack 的操作返回 AccessDenied。之后已按下文完成授权，staging 已部署并通过真实 SQS 测试，当前结果见第 5 节。原物流 Stack 未更新。

以下操作由具有 IAM 管理权限的管理员在 drw 账号完成，不需要更换或公开现有 Access Key，也不需要 AdministratorAccess。当前部署身份不能为自己增加权限。

## 1. 建立异常中心专用 CloudFormation 执行角色

在 IAM → Roles → Create role 中选择自定义信任策略，使用：

```text
infra/iam/cloudformation-execution-trust.json
```

角色名称：

```text
dorris-exceptions-cloudformation-execution-role
```

创建后进入该角色 → Permissions → Add permissions → Create inline policy，切换 JSON，将下面文件的完整 JSON 粘贴进去：

```text
infra/iam/cloudformation-execution-policy.json
```

策略名可使用 `DorrisExceptionsInfrastructureManagement`。该策略只管理 staging/production 的四条异常 Queue、四个异常发送/消费 Managed Policy 及四个异常 Alarm，不管理原物流资源，不授予消息读取、发送或凭据创建权限。

## 2. 为本机部署身份增加新 Stack 授权

此处使用**客户管理策略（Customer managed policy）**，不要给用户新增内联策略。IAM 用户的所有内联策略合计上限为 2048 个非空白字符；本文件本身为 2668 个非空白字符，压缩 JSON 或拆成多份内联策略都不能解决该合计限制。客户管理策略单份上限为 6144 个非空白字符，可容纳本文件。

操作步骤：

1. 退出当前用户的内联策略编辑页。
2. 进入 IAM → Policies → Create policy，切换到 JSON 编辑器，粘贴下面文件的完整内容：

   ```text
   infra/iam/deployer-policy.json
   ```

3. 策略名称填写 `DorrisExceptionsDeploymentAndStagingTest`，创建策略。
4. 回到 IAM → Users → ec2-user → Permissions → Add permissions → Attach policies directly。
5. 搜索并选中 `DorrisExceptionsDeploymentAndStagingTest`，确认附加。

预期策略 ARN 为 `arn:aws:iam::565898366199:policy/DorrisExceptionsDeploymentAndStagingTest`。保留用户原有策略；本次未保存的内联策略草稿可直接取消。上一步角色的内联策略属于独立角色配额，不受此用户的 2048 字符限制。

该策略允许管理 `dorris-exceptions-staging` / `dorris-exceptions-production` 的 Change Set、读取部署状态、将上面的专用角色传给 CloudFormation，以及在 staging 主队列/DLQ 上进行合成消息测试。不授予生产异常队列的消息发送、读取或删除权限，不包含修改 IAM 用户/角色/密钥的权限。

## 3. 完成后继续部署

管理员保存后，无需重新 `aws configure`。回到本会话告知授权完成，即可继续在线校验、Change Set 预览、执行和测试。

当前模板已给 Managed Policy 设置确定的异常中心专用名称，部署时使用 `CAPABILITY_NAMED_IAM`。这样执行角色可以按明确 ARN 限制权限，不需要允许创建任意 IAM Policy。

预期执行角色 ARN：

```text
arn:aws:iam::565898366199:role/dorris-exceptions-cloudformation-execution-role
```

首先部署 staging，并验证合成事件发送、本地落库、重复投递、乱序归并、落库失败不确认和 DLQ。生产 Stack 的部署与业务发送端切换分别记录；创建资源不表示生产业务已接入。Alarm 通知还需接入既有监控或指定 SNS Topic。

## 4. 可重复的真实 SQS 测试

授权和 staging Stack 创建完成后运行：

```bash
php scripts/smoke-sqs.php \
  --profile=drw-exception-deploy \
  --region=us-west-2 \
  --queue-url=https://sqs.us-west-2.amazonaws.com/565898366199/exception-center-staging
```

测试只接受该账号的 staging Queue，要求主队列和 DLQ 为空且独占；发现其他事件则停止确认。脚本发送合成事件，使用独立 SQLite 保存落库证据，验证重复投递、乱序、归并重跑、坏版本进入 DLQ 及修复后按原 ID 重放。失败时保留现场，不清空队列。现有单元检查另行覆盖落库失败和删除失败。

首次预检阶段因 IAM 拒绝而未执行真实测试；授权完成后的部署和测试结果见第 5 节。

## 5. 2026-11-17 staging 实际结果

已使用 `drw-exception-deploy` 完成 `dorris-exceptions-staging` 部署，账号 `565898366199`、区域 `us-west-2`，最终状态 `UPDATE_COMPLETE`。第一次 CREATE 因 SQS 每条 QueuePolicy 语句只能指定一个 Resource 而回滚；修复为主队列和 DLQ 独立策略后，第一次回滚留下了两条空队列，后续通过 IMPORT 接管，再通过 UPDATE 补齐策略、IAM 和告警。队列没有被清空或替换。

最终资源：

```text
Queue: https://sqs.us-west-2.amazonaws.com/565898366199/exception-center-staging
DLQ:   https://sqs.us-west-2.amazonaws.com/565898366199/exception-center-staging-dlq
SenderPolicyArn:   arn:aws:iam::565898366199:policy/dorris-exceptions-sender-staging
ConsumerPolicyArn: arn:aws:iam::565898366199:policy/dorris-exceptions-consumer-staging
```

两条 CloudWatch Alarm 均为 `OK`，目前 `AlarmActions` 为空，告警通知链路尚未接入。真实 smoke 测试先通过 19 项，再补充真实数据库故障恢复等场景，最终通过 27 项检查：SQS 发送、脱敏、本地 SQLite 落库、重复投递去重、乱序归并、数据库故障时不确认消息及恢复后重投、错误 schema 进入 DLQ、保留原 event ID 重放和消费者心跳。最终 4 条不同合成事件全部归并为 1 个分组，累计 4 次，待归并数为 0。测试后主队列和 DLQ 的可见、不可见、延迟消息数均为 0。合成测试事件 ID 和本地证据保存在被 gitignore 的 `storage/app/sqs-smoke/` 下。

当前只部署和测试 staging，没有创建 production Stack，也没有修改 express、console-new、tradeManager 或生产发送配置。
