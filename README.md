# Exception Center

这是一个 Laravel 13 异常处理中心，同时提供可嵌入 `tradeExpress`、`tradeManager` 和 `console-new` 的 Composer 客户端。目标架构为：业务项目标准化、脱敏后发送到 AWS SQS，本地运行的异常中心主动拉取、幂等保存到本地数据库，再进行归并、分析、通知及 agent 处理。

当前已实现 SQS 发送适配器、消费命令和事件级增量归并；默认仍使用数据库传输且 SQS 消费开关关闭，需要按 [SQS 部署与切换](docs/SQS部署与切换.md) 配置真实资源后启用。完整目标、配置示例、已有数据切换及验收要求见 [异常处理中心实施方案](异常处理中心实施方案.md)。AWS 资源和部署约定复用 `../events-center/docs/` 下的事件中心文档。

## SQS 目标架构

```text
生产业务系统 → 异常采集客户端 → drw 账号异常 SQS → 本地 consume-sqs → 本地数据库 → 分析和处置
                                   └─ 超过重试阈值 → DLQ
```

- 使用 Standard Queue，参考现有 events-center 的凭据隔离、消费确认、DLQ 和告警约定，异常 Queue/DLQ 独立于物流队列；按重复投递和乱序设计，使用唯一 `event_id` 去重。
- 消费者先校验并提交本地数据库事务，再删除消息；分析和处置在落库之后执行。
- 异常主队列和 DLQ 统一使用 drw 所属 AWS 账号的资源，生产和测试隔离。
- express、console-new 和 Manager 的 drw/drb 优先核对并复用已有身份；Manager 的 ebd/dad 增加异常专用身份或跨账号授权。已有 SQS 凭据仍需核对新队列权限。
- 异常客户端独立配置队列、区域和凭据；支持专用 Profile / 凭据及按需 AssumeRole，未指定时使用默认凭据链，不覆盖原有业务 SQS、S3 或全局 AWS 配置。
- 发送端需获得异常队列的发送权限，本地消费者持有接收、确认等必要权限。既有 express 的 EventBridge 发布权限和 console 的物流队列消费权限不能直接代替异常队列发送权限。
- 本地无需公网入口，生产业务项目无需访问分析端数据库。
- SQS 最长保留 14 天，不替代长期存储；需要本地备份、积压和 DLQ 告警。长期离线时增加持续在线的落库或归档链路。
- 初期直接发送 SQS 存在发送失败丢失窗口；不能接受时增加业务端本地 Outbox。

`exception-center:consume-sqs` 已实现但默认关闭；没有真实队列配置时不能执行。现有命令列表如下。

## 开发与测试

```bash
composer install
php artisan list | grep exception-center
php artisan migrate --env=testing
php tests/run.php
python3 tests/scanner/run_tests.py
```

`tests/scanner/run_tests.py` 用假 Orca CLI 与临时 SQLite 覆盖生产异常扫描器的 dry-run、幂等、状态变化、增长阈值和失败重试，不接触生产库与真实 Orca 投递。生产扫描器的口径、通知合同、配置和启用步骤见 [生产异常扫描与通知](docs/生产异常扫描与通知.md)。

本地没有业务数据库时，可以使用 SQLite 验证迁移：

```bash
DB_CONNECTION=sqlite DB_DATABASE=':memory:' php artisan migrate --force
```

核心代码位于 `src/`；Laravel 应用入口、命令和迁移分别位于 `artisan`、`app/Console/Commands` 和 `database/migrations`。当前命令包括：

```text
exception-center:aggregate
exception-center:notify
exception-center:dispatch
exception-center:retry
exception-center:prune
exception-center:health-check
```

通知和 agent runner 的外部适配器仍需配置，未配置时命令会安全地记录待处理状态或升级人工队列，不会自动发送外部消息或执行生产修改。

## 发布客户端

先在本项目完成测试，再执行：

```bash
php tests/run.php
./scripts/publish-client.sh
```

脚本将客户端复制到三个同级业务项目的 `packages/laravel-exception-center-client`。业务项目随后分别运行 `composer install`、提交并推送自己的代码。

默认数据库传输仍可用于兼容现有部署；SQS 切换前需要创建 drw 账号的独立队列、DLQ 和 IAM 权限，在本地数据库执行迁移，启动消费者并逐项目切换发送端。已有 common 库数据应保留事件 ID 导入和核对，历史通知及分派不得自动重放。部署、权限、切换和回滚见 [SQS部署与切换](docs/SQS部署与切换.md)。

staging AWS 资源已按 [AWS首次授权](docs/AWS首次授权.md) 创建并通过 27 项真实合成事件检查；production 资源、生产凭据和业务项目切换尚未执行。业务项目的异常上报失败必须保持 fail-open，不覆盖原始业务异常。
