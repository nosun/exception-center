# SQS 部署与切换

本仓库已实现直接 SQS 发送、本地消费落库、增量归并及基础设施模板。默认保持 `database` 传输，消费开关默认关闭；切换需要配置真实 drw 账号资源。本轮开发不创建 AWS 资源、不分发生产凭据，也不自动修改三个业务项目。

## 0. Ubuntu 本机工具与首次配置

2026-11-17 已在 ubuntu02 安装 AWS CLI v2.31.35（Ubuntu apt 包）和 cfn-lint 1.60.1；jq、curl 已具备。cfn-lint 位于隔离环境 `/opt/aws-tools/venv`，通过 `/usr/local/bin/cfn-lint` 使用。

当前操作用户为 root，使用命名 Profile 配置 drw 账号部署身份，不覆盖 default Profile：

```bash
aws configure --profile drw-exception-deploy
```

Access Key 和 Secret 直接在终端输入；region 填写 drw 资源实际所在区域，output 选择 `json`。如果使用 IAM Identity Center，则改用 `aws configure sso --profile drw-exception-deploy` 和相应的 SSO 登录流程。凭据由用户配置，不写入项目或聊天。

root 的配置默认保存在 `/root/.aws/config` 与 `/root/.aws/credentials`，其他 Linux 用户使用各自的目录；后续命令需使用已配置的同一用户。配置完成后核对身份：

```bash
aws sts get-caller-identity --profile drw-exception-deploy --no-cli-pager
```

此 Profile 用于资源部署。本地长期消费者仍使用单独的受限消费身份。完成身份配置后再进行 AWS 模板在线校验、Change Set 及测试队列联调；本机离线 lint 不能代替线上验证。

## 1. 资源和权限

`infra/cloudformation/exception-center.yml` 创建独立的主队列、消费 DLQ、发送/消费 Managed Policy、跨账号发送 Queue Policy 和两条 CloudWatch Alarm。主队列保留 7 天、DLQ 14 天，5 次接收失败转入 DLQ，可见性 120 秒，长轮询 20 秒，SSE-SQS 加密。队列配置 `RetainExceptOnCreate` 和 `UpdateReplacePolicy: Retain`：首次创建失败时清理本次新队列，正常删除或替换已投入使用的资源时保留队列。仍应保留备份和资源接管记录。

按 `../events-center/docs/AWS事件中心部署操作手册.md` 的身份核对、模板校验、Change Set 预览和执行流程，在 **drw 所属账号** 创建一个独立 Stack，例如 `dorris-exceptions-staging`。模板不引用或修改物流 Stack，也不需要 EventBridge Rule、投递 DLQ。示例区域应替换为实际 drw 目标区域。

```bash
aws sts get-caller-identity --profile <drw-deployer>
aws cloudformation validate-template \
  --profile <drw-deployer> --region <region> \
  --template-body file://infra/cloudformation/exception-center.yml
```

Change Set 参数使用 `Environment=staging`（生产为 `production`），声明 `CAPABILITY_NAMED_IAM`。若另一账号身份直接发送，`ExternalSenderArns` 填写明确的 IAM Role/User ARN 列表，并在**发送方账号**单独授权 `sqs:SendMessage` 到目标 Queue ARN；本模板不能给另一账号的身份附加策略。

读取 Stack Outputs 中的 `QueueUrl`、`QueueArn`、`SenderPolicyArn`、`ConsumerPolicyArn`。执行角色、部署身份及测试权限的首次授权见 [AWS首次授权](AWS首次授权.md)。同账号发送身份附加 SenderPolicy，本地专用身份附加 ConsumerPolicy。需要 AssumeRole 时，另行建立 drw 角色信任和源身份的 `sts:AssumeRole` 权限；模板不创建角色或 Access Key。

PHP-FPM/Horizon 可以使用 `EXCEPTION_CENTER_AWS_CREDENTIALS_FILE=/etc/exception-center/sender-credentials` 与 `EXCEPTION_CENTER_AWS_PROFILE=trade-exception-sender` 读取专用 INI 文件。该绝对路径和 profile 必须同时配置；文件/profile 缺失不会回退到主机默认身份。文件由 root 管理，仅实际业务服务组可读，生产备份同样受限；不将密钥复制到 `.env`、配置缓存、日志或仓库，不修改全局 AWS 环境。各站点先保留 database transport，验证专用身份与 SendMessage，再单站切换和验证 event_id 闭环。

express 当前的 `events:PutEvents`、console 当前的物流队列消费权限均不能代替异常队列发送权限。原有 `EVENT_CENTER_AWS_*` 也不一定是默认 AWS 身份；应通过部署配置明确把选择的身份用于 `EXCEPTION_CENTER_AWS_*`，不复制到版本库。

`AlarmTopicArn` 可接收同区域 SNS Topic ARN。留空时没有直接通知动作，必须把新 Alarm 接入 express 既有 CloudWatch 巡检、补齐读取权限，或另配持续在线的通知链路。不能只创建 Alarm 就认为通知已接通。上线还需监控发送失败及消费者心跳。

SQS QueuePolicy 的每条语句只能指定一个 Resource；主队列和 DLQ 分别创建独立的 TLS 策略。CloudFormation 在线模板校验不能覆盖所有服务端创建限制，必须完成实际部署验证。

如果此前失败的 Stack 使用 `Retain` 留下队列，确认归属及内容后，先通过只含现有队列的 IMPORT Change Set 接管，再用 UPDATE Change Set 补齐其他资源。IMPORT 模板不能同时新增 Outputs 或创建无关资源。不要直接反复创建同名队列或清空队列。

## 2. 生产客户端配置

先在本仓库测试，再使用 `scripts/publish-client.sh` 发布包到各业务项目，运行各项目 Composer 安装及测试，并按项目分别提交。包新增 `aws/aws-sdk-php:^3.404` 依赖。发布脚本会同步客户端 src（包括基于 Illuminate 的适配器），客户端目标仍是 Laravel 13 / PHP 8.4+。

```dotenv
EXCEPTION_CENTER_ENABLED=true
EXCEPTION_CENTER_TRANSPORT=sqs
EXCEPTION_CENTER_PROJECT=tradeExpress
EXCEPTION_CENTER_REPOSITORY=tradeManager
EXCEPTION_CENTER_INSTANCE=drw
EXCEPTION_CENTER_ENVIRONMENT=production
EXCEPTION_CENTER_SQS_REGION=<region>
EXCEPTION_CENTER_SQS_QUEUE_URL=https://sqs.<region>.amazonaws.com/<drw-account-id>/<exception-queue>
EXCEPTION_CENTER_CONNECT_TIMEOUT_MS=500
EXCEPTION_CENTER_SEND_TIMEOUT_MS=1000
```

实例字段按实际项目设置，不把所有站点都填成 drw。保持现有 Handler 的 `dontReport` 及业务通知规则。API 不变，自动报告仍传入上下文；`capture` / `report` 返回事件 ID 代表 SQS 接收成功，失败返回 null。

选择身份的方式：

- 已有运行 Role 可发送：不填异常专用身份，使用默认凭据链。
- 现有事件专用静态身份：安全注入 `EXCEPTION_CENTER_AWS_ACCESS_KEY_ID`、`EXCEPTION_CENTER_AWS_SECRET_ACCESS_KEY`；临时凭据同时注入 `EXCEPTION_CENTER_AWS_SESSION_TOKEN`。完整凭据对必填，不能只有一项。
- 本地专用 Profile：配置 `EXCEPTION_CENTER_AWS_PROFILE`，支持共享凭据/config、SSO、登录缓存、credential_process 及角色 Profile。显式 Profile 不回退到默认环境或 IMDS 身份。
- 跨账号角色：在上述源身份之上配置 `EXCEPTION_CENTER_AWS_ROLE_ARN`，按信任策略需要配置 `EXCEPTION_CENTER_AWS_ROLE_EXTERNAL_ID`。SDK 缓存并刷新 STS 临时凭据。

Profile 与显式密钥不能同时配置；配置不完整会安全失败，不切到其他身份。专用 SDK client 不修改 Laravel 默认队列、S3、全局 AWS SDK 或环境变量。

express、console-new、Manager drw/drb 优先核对已有身份并加权限；Manager ebd/dad 选择跨账号直接发送、AssumeRole，或 drw 账号专用最小权限发送身份。配置变更后按各项目流程更新配置缓存，并重启长驻业务 worker 使其加载新配置。

SDK 的 SQS 请求不自动重试，发送超时有界；首次凭据解析/STS 请求会增加耗时，外部 credential_process 的执行时间由其自身管理。需要更强可靠性和隔离业务延迟时使用本地 Outbox；**当前版本尚未实现生产端持久 Outbox**，直接发送失败仍可能丢失事件。

## 3. 本地落库和运行

新分析端优先使用独立数据库，不复用生产 common 库。支持本地 MySQL 或 SQLite；SQLite 适合单机较少并发。凭据放在受控配置渠道。

```dotenv
DB_CONNECTION=sqlite
DB_DATABASE=/absolute/path/to/exception-center/database/exception-center.sqlite
EXCEPTION_CENTER_ENVIRONMENT=production
EXCEPTION_CENTER_SQS_CONSUME_ENABLED=true
EXCEPTION_CENTER_SQS_REGION=<region>
EXCEPTION_CENTER_SQS_QUEUE_URL=https://sqs.<region>.amazonaws.com/<drw-account-id>/<exception-queue>
EXCEPTION_CENTER_AWS_PROFILE=exception-center-consumer
```

先创建 SQLite 文件或本地 MySQL 库，备份已有数据，再执行 migration。不要把以下部署命令用于生产 common 库试验。

```bash
composer install
php artisan migrate --force
php artisan exception-center:consume-sqs --once --wait=1
php artisan exception-center:aggregate --limit=500
```

正常运行启动常驻消费者：

```bash
php artisan exception-center:consume-sqs
```

交给 Supervisor/systemd 管理，设置失败重启退避并正确发送 SIGTERM。也可有限运行 `--max-polls=10 --wait=0`；不自动加入 Scheduler，避免意外启用生产消费。既有 Scheduler 继续运行 aggregate/notify/dispatch 等数据库任务。

消费者先校验 schema/environment，脱敏、去重并提交数据库，再使用 ReceiptHandle 删除消息；同 ID 内容冲突、坏消息和数据库故障均不确认。错误日志只保留阶段和失败类型，不打印 SDK 请求、完整消息或 SQL 参数。格式错误由 SQS 重试后进入 DLQ。本地数据库时间和新事件存储采用 UTC；旧 common 库的无时区时间应在导入时先核对并转换。

每轮拉取完成后更新本地心跳，可以监控：

```bash
php artisan exception-center:health-check --consumer --max-age=120
```

持续在线的外部监控还需要检查队列年龄和 DLQ；本地关机时不能靠本地命令发送离线告警。可见性超时仅覆盖校验落库，当前消费者不做长任务续租；如果本地持久化阻塞超过超时，允许重投并由唯一 event_id 去重。AI 分析不在确认消息之前运行。

## 4. 增量迁移与已有数据

新增 migration 添加事件 `payload_hash`、`group_id`、`aggregated_at`，以及范围锁表 `exception_group_scopes`、运行状态表 `exception_center_state`。DBA SQL 等价版本为 `database/migrations/002_sqs_ingestion_and_aggregation.sql`；SQL 与 Laravel migration 二选一，不在同一库重复执行。

旧归并器没有记录逐事件归并标记，单靠最后发生时间无法准确恢复哪些事件已经计数。因此 migration **不会猜测或重算旧组**。若库中已有分组，写入 `legacy_aggregation_requires_review` 标记，增量归并器拒绝继续计数；SQS 接收仍可保存新事件。

建议采用新本地数据库切换：

1. 备份 common 库原始事件和处理记录，停止分析端 Scheduler，保持生产旧采集链路可用。
2. 在新本地库迁移，导入经过授权导出的原始事件，保留 event_id，核对时间区域、字段、指纹算法和脱敏。不要把旧组计数复制后再无标记地重跑所有原始事件。
3. 独立归并核对事件总数；若要保持旧组、分派和通知，需制作并核对 event_id 到旧 group_id 的映射和计数，再回填归并标记。无法准确映射时先归档旧处理记录，在新分析库重建分组。
4. 历史事件重建期间不要运行 notify/dispatch。启用前人工核对历史组状态，避免重新通知和重新处置。当前未提供自动的历史状态推断/导入工具。
5. 对使用原库升级且完成映射的场景，核对未归并数和分组计数、保留审核记录后，才删除 `exception_center_state` 中名为 `legacy_aggregation_requires_review` 的标记。
6. 测试队列验证后，逐项目切到 sqs；如需短期双写，必须复用同一个 event_id，现有客户端没有自动双写功能。

新归并器按未归并事件增量推进，范围锁串行化同一项目/仓库/实例/环境/指纹的组创建。事件标记和计数同事务提交，乱序旧事件仍计数，first_seen/last_seen 分别取最小/最大值。解决时间之前的迟到事件不会重开问题，解决之后的新发生会重开。原有 ignored 组保持忽略。

## 5. 验收与回滚

先运行 `php tests/run.php`。它使用模拟 AWS 响应和内存 SQLite，不读取生产数据库、不发送消息、不消费真实队列。覆盖身份配置、脱敏、消息版本、幂等、确认时机、重投、坏消息、分批推进、乱序及迁移回滚。

再用隔离测试资源逐系统验证 express、console-new、Manager drw/drb/ebd/dad，记录实际身份 ARN、队列账号/区域、发送/消费数、拒绝权限场景、DLQ 重放和原业务 SQS/S3 不受影响。AWS 线上验证不能用本地模拟测试代替。

回滚生产发送端到 `EXCEPTION_CENTER_TRANSPORT=database`，刷新配置并重启 worker，保留队列积压及本地数据。停止新消费者及 Scheduler、备份新列和状态后，才评估回滚数据库 migration。队列清空、生产数据删除、凭据覆盖均不属于常规回滚。

## 6. 当前边界

本轮交付通信及数据处理基础链路，不实现生产端 Outbox、S3 归档、自动历史迁移、实际飞书发送或 AI runner。现有通知/分派命令仍记录待处理状态；具体处置需接入已有适配器并遵守生产变更授权流程。SQLite 验证不替代实际 MySQL 并发及真实 AWS IAM/投递联调。
