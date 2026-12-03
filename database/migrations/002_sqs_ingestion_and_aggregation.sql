-- MySQL DBA alternative to 2026_11_17_000000_add_sqs_ingestion_and_aggregation.php.
-- Apply only after schema.sql and 001_exception_center.sql, while consumers/scheduler are stopped.
-- Use either Laravel migrations or DBA SQL provisioning, never both on the same schema.
ALTER TABLE exception_events
  ADD COLUMN payload_hash CHAR(64) NULL,
  ADD COLUMN group_id BIGINT UNSIGNED NULL,
  ADD COLUMN aggregated_at DATETIME(6) NULL,
  ADD INDEX exception_events_pending_idx (aggregated_at, id);
CREATE TABLE exception_group_scopes (
  scope_key CHAR(64) NOT NULL PRIMARY KEY
);
CREATE TABLE exception_center_state (
  name VARCHAR(64) NOT NULL PRIMARY KEY,
  value TEXT NOT NULL
);
INSERT INTO exception_center_state (name, value)
  SELECT 'legacy_aggregation_requires_review', '1'
  WHERE EXISTS (SELECT 1 FROM exception_groups);
-- Rollback only after stopping new consumers and saving a backup:
-- DROP TABLE exception_center_state;
-- DROP TABLE exception_group_scopes;
-- ALTER TABLE exception_events DROP INDEX exception_events_pending_idx,
--   DROP COLUMN payload_hash, DROP COLUMN group_id, DROP COLUMN aggregated_at;
