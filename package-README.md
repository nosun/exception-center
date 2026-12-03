# Laravel Exception Center Client

Reusable Laravel client for structured, fail-safe exception capture.

The package provides `ExceptionReporter`, `ExceptionEvent`, `ExceptionContext`, Throwable normalization, sensitive-data redaction, stable fingerprints, and a PDO event store. The current implementation uses Laravel package discovery and `exception-center.connection` to select the existing central database connection.

The approved target is direct AWS SQS transport: production applications send sanitized, versioned events to a dedicated drw-account SQS queue; the local exception center consumes them, commits them to its own database, and only then deletes the messages. SQS delivery may be duplicated or out of order, so the original `event_id` must be preserved across retries and deduplicated by the consumer.

The SQS adapter, AWS SDK dependency, transport selection and consumer command are implemented in this branch. The default remains database transport and SQS consumption is disabled until real drw-account queue resources and credentials are configured. Existing logistics queues are not reused. Existing express EventBridge publishing and console SQS consuming permissions do not authorize sending to the new exception queue; grant that permission separately. Reuse the existing events-center credential isolation and consumer acknowledgment patterns. SQS configuration is isolated under `exception-center.sqs`; database transport remains the default for backward compatibility. The sender and consumer use separate bounded AWS clients, and the consumer acknowledges only after local database commit.

All exception queues and DLQs will reside in the drw AWS account, with separate resources per environment. Existing identities in tradeExpress, console-new and Manager drw/drb may be reused after checking permissions. Manager ebd/dad require a dedicated sender identity or cross-account access to drw resources.

The exception SQS client will have independent region, queue and credential configuration. It will support an explicit profile or credentials and optional AssumeRole, falling back to the default provider chain only when no dedicated identity is configured. It must not overwrite global AWS settings or existing application SQS/S3 connections. Cross-account direct sends require both sender IAM permissions and a drw queue resource policy; customer-managed KMS encryption also requires suitable key permissions. Failed direct sends can lose events; use a local Outbox when durable retries are required. SQS retention is bounded, so the analysis database needs backups and queue age/DLQ monitoring. The full rollout and historical-data migration plan lives in `docs/SQS部署与切换.md` and `异常处理中心实施方案.md`.

Automatic exceptions can be reported with:

```php
app(\Nosun\ExceptionCenter\Contracts\ExceptionReporter::class)
    ->report($throwable, $context);
```

Manual events use `ExceptionEvent::manual(...)` and `capture(...)`. Storage failures return `null` and are logged without replacing the original application exception.
