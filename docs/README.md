# exception-center 文档入口

状态：2026-12-03 按《文档治理规范 v2》建立入口。范围：本机仓库文档；链接存在不代表内容已核实或生产已生效。

## 长期文档（可长期引用）

| 主题 | 文档 | 说明 |
| --- | --- | --- |
| 异常采集 | 异常处理中心实施方案（事件中心仓 `events-center`：`docs/异常处理中心实施方案.md`） | 采集、去重、分组与上报口径 |
| 部署 | [SQS部署与切换.md](SQS部署与切换.md) | SQS 直发、本地消费落库、传输方式切换与回滚步骤 |
| 授权 | [AWS首次授权.md](AWS首次授权.md) | 目标账号、区域、Profile 与首次授权过程；授权现状以本文第 5 节为准 |
| 指纹修复 | [指纹归一化与历史分组修复.md](指纹归一化与历史分组修复.md) | 缺列错误稳定指纹、显式预览和历史分组修复保护 |
| 生产通知 | [生产异常扫描与通知.md](生产异常扫描与通知.md) | 每小时扫描口径、触发与幂等规则、Orca CLI 通知合同、失败重试、systemd 启用与回滚 |

> 说明：事件合同与事件中心基础设施在兄弟仓库 `events-center`（`/opt/www/events-center`），本仓库只放异常中心自身的采集与部署文档，跨仓库引用写“仓库 + 路径”。

## 过程材料（阶段性，过期清理）

| 材料 | 说明 |
| --- | --- |
| [server-maintenance/](../server-maintenance/README.md) | 本机运维记录暂存区。运维事实应归档到 A 层运维知识库 `trade-ops-knowledge`，此目录只作过渡 |

## 运维事实（不在本仓库）

生产主机、部署与切换记录、事故与变更、资产清单在 A 层运维知识库 `trade-ops-knowledge`（Gogs：`opsadmin/trade-ops-knowledge`）。本仓库不复制运维事实正文。

## 维护规则

- 授权与部署类文档写明时间点与当时的账号/区域状态；状态可能变化，引用前先复核。
- 过程材料集中存放并注明阶段性；结论定稿后固化到长期文档。
- 凭据、Token、Webhook、完整请求体一律不入库（见 `AGENTS.md` 的 Security & Configuration）。
- 治理规范唯一正文：<https://docs.szhgh.test/docs/20261203-v2-doc-governance-standard-v2-18eywd.html>
