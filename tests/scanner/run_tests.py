#!/usr/bin/env python3
"""Behavior tests for scripts/scan-production-exceptions.py.

Runs the scanner as a subprocess against throwaway SQLite databases and a fake
Orca CLI (tests/scanner/fake-orca.py), so nothing here touches production data,
the real Orca daemon, or any business site.

    python3 tests/scanner/run_tests.py
"""

import fcntl
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SCANNER = ROOT / 'scripts' / 'scan-production-exceptions.py'
FAKE_CLI = Path(__file__).resolve().parent / 'fake-orca.py'
RECIPIENT = 'bot:磐石'

# Schema copied from the production SQLite database so the fixture matches it.
SCHEMA = {
    'exception_events': '''CREATE TABLE "exception_events" ("id" integer primary key autoincrement not null,
        "event_id" varchar not null, "occurred_at" datetime not null, "reported_at" datetime not null,
        "project_code" varchar not null, "repository_code" varchar not null, "instance_code" varchar not null,
        "environment" varchar not null, "service" varchar not null, "category" varchar not null,
        "exception_type" varchar not null, "severity" varchar not null, "fingerprint" varchar not null,
        "summary" varchar not null, "exception_class" varchar, "operation" varchar, "entity_type" varchar,
        "entity_id" varchar, "request_id" varchar, "trace_id" varchar, "source_version" varchar,
        "source_host" varchar, "source_url" varchar, "context_json" text, "stack_trace" text,
        "created_at" datetime, "updated_at" datetime, "payload_hash" varchar, "group_id" integer,
        "aggregated_at" datetime)''',
    'exception_groups': '''CREATE TABLE "exception_groups" ("id" integer primary key autoincrement not null,
        "fingerprint" varchar not null, "project_code" varchar not null, "repository_code" varchar not null,
        "instance_code" varchar not null, "environment" varchar not null, "category" varchar not null,
        "exception_type" varchar not null, "severity" varchar not null, "first_seen_at" datetime not null,
        "last_seen_at" datetime not null, "occurrence_count" integer not null default '0',
        "sample_event_id" varchar not null, "status" varchar not null default 'new', "assigned_agent" varchar,
        "assigned_at" datetime, "lease_until" datetime, "resolved_at" datetime, "resolution_code" varchar,
        "resolution_summary" varchar, "created_at" datetime, "updated_at" datetime)''',
    'exception_notifications': '''CREATE TABLE "exception_notifications" ("id" integer primary key autoincrement not null,
        "group_id" integer not null, "channel_code" varchar not null, "notification_type" varchar not null,
        "dedupe_key" varchar not null, "status" varchar not null default 'pending',
        "attempts" integer not null default '0', "sent_at" datetime, "last_error" varchar,
        "payload_summary_json" text, "created_at" datetime, "updated_at" datetime,
        foreign key("group_id") references "exception_groups"("id"))''',
}
INDEXES = [
    'CREATE UNIQUE INDEX "exception_notifications_dedupe_key_unique" ON "exception_notifications" ("dedupe_key")',
    'CREATE UNIQUE INDEX "exception_events_event_id_unique" ON "exception_events" ("event_id")',
]


def group(group_id, **overrides):
    row = {
        'id': group_id,
        'fingerprint': f'fp-{group_id:02d}',
        'project_code': 'tradeManager',
        'repository_code': 'tradeManager',
        'instance_code': 'drw',
        'environment': 'production',
        'category': 'runtime',
        'exception_type': 'RuntimeException',
        'severity': 'P2',
        'first_seen_at': '2026-12-03 10:00:00.000000',
        'last_seen_at': '2026-12-03 10:00:00.000000',
        'occurrence_count': 1,
        'sample_event_id': f'evt-{group_id:02d}',
        'status': 'new',
    }
    row.update(overrides)
    return row


def build_database(path, groups, events=True, with_sample_event=None):
    connection = sqlite3.connect(path)
    for sql in SCHEMA.values():
        connection.execute(sql)
    for sql in INDEXES:
        connection.execute(sql)
    for row in groups:
        columns = ', '.join(f'"{key}"' for key in row)
        marks = ', '.join('?' for _ in row)
        connection.execute(f'INSERT INTO exception_groups ({columns}) VALUES ({marks})',
                           tuple(row.values()))
        if events and (with_sample_event is None or row['id'] in with_sample_event):
            connection.execute('INSERT INTO exception_events (event_id, occurred_at, reported_at, project_code,'
                               ' repository_code, instance_code, environment, service, category, exception_type,'
                               ' severity, fingerprint, summary)'
                               ' VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',
                               (row['sample_event_id'], row['last_seen_at'], row['last_seen_at'],
                                row['project_code'], row['repository_code'], row['instance_code'],
                                row['environment'], 'web', row['category'], row['exception_type'],
                                row['severity'], row['fingerprint'], 'fixture summary'))
    connection.commit()
    connection.close()


class ScannerTest(unittest.TestCase):
    def setUp(self):
        self.dir = Path(tempfile.mkdtemp(prefix='exception-scan-test-'))
        self.database = self.dir / 'production.sqlite'
        self.state = self.dir / 'scanner'
        self.log = self.dir / 'send.jsonl'

    def tearDown(self):
        shutil.rmtree(self.dir, ignore_errors=True)

    # -- helpers ---------------------------------------------------------
    def scan(self, *extra, database=None, state=None, cli_exit=0, expect=None):
        environment = dict(os.environ)
        environment['FAKE_ORCA_LOG'] = str(self.log)
        environment['FAKE_ORCA_EXIT'] = str(cli_exit)
        command = [sys.executable, str(SCANNER),
                   '--database', str(database or self.database),
                   '--state-dir', str(state or self.state),
                   '--orca-cli', str(FAKE_CLI), *extra]
        result = subprocess.run(command, text=True, capture_output=True, env=environment, timeout=120)
        if expect is not None:
            self.assertEqual(result.returncode, expect, result.stdout + result.stderr)
        return result

    def sends(self):
        if not self.log.exists():
            return []
        return [json.loads(line) for line in self.log.read_text(encoding='utf-8').splitlines() if line]

    def notifications(self, database=None):
        connection = sqlite3.connect(database or self.database)
        connection.row_factory = sqlite3.Row
        try:
            return [dict(row) for row in connection.execute(
                'SELECT * FROM exception_notifications ORDER BY id')]
        finally:
            connection.close()

    def outbox(self, state=None):
        connection = sqlite3.connect((state or self.state) / 'outbox.sqlite')
        connection.row_factory = sqlite3.Row
        try:
            return [dict(row) for row in connection.execute('SELECT * FROM outbox ORDER BY rowid')]
        finally:
            connection.close()

    def mutate(self, sql, parameters=(), database=None):
        connection = sqlite3.connect(database or self.database)
        connection.execute(sql, parameters)
        connection.commit()
        connection.close()

    def body_fields(self, record):
        fields = {}
        for line in record['body'].splitlines():
            if ': ' in line:
                key, value = line.split(': ', 1)
                fields[key] = value
        return fields

    # -- tests -----------------------------------------------------------
    def test_dry_run_reports_candidates_without_writing(self):
        build_database(self.database, [group(1), group(2)])
        result = self.scan('--dry-run', expect=0)
        report = json.loads(result.stdout)
        self.assertTrue(report['dry_run'])
        self.assertEqual([item['group_id'] for item in report['candidates']], [1, 2])
        self.assertEqual(self.sends(), [])
        self.assertFalse(self.state.exists(), 'dry-run must not create scan state')
        self.assertEqual(self.notifications(), [])

    def test_notification_contract_names_site_type_and_priority(self):
        build_database(self.database, [group(1, project_code='console-new', instance_code='hld',
                                             exception_type='integration.foo.bar', severity='P1')])
        self.scan(expect=0)
        record = self.sends()[0]
        arguments = record['argv']
        self.assertEqual(arguments[:5], ['orchestration', 'send', '--to', RECIPIENT, '--type'])
        self.assertEqual(arguments[5], 'question')
        # A systemd unit has no calling terminal, so every send names its sender.
        self.assertEqual(arguments[arguments.index('--from') + 1], 'scanner:ubuntu02')
        self.assertEqual(arguments[arguments.index('--to') + 1], RECIPIENT)
        subject = arguments[arguments.index('--subject') + 1]
        self.assertIn('console-new/hld', subject)
        self.assertIn('integration.foo.bar', subject)
        self.assertIn('P1', subject)
        fields = self.body_fields(record)
        for required in ('group_id', 'fingerprint', 'sample_event_id', 'project_code', 'instance_code',
                         'severity', 'exception_type', 'occurrence_count', 'first_seen_at',
                         'last_seen_at', 'impact_summary'):
            self.assertIn(required, fields, f'missing body field {required}')
        self.assertEqual(fields['group_id'], '1')
        self.assertTrue(fields['impact_summary'])

    def test_first_run_notifies_and_repeat_run_is_idempotent(self):
        build_database(self.database, [group(1), group(2)])
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), 2)
        stored = self.notifications()
        self.assertEqual({row['status'] for row in stored}, {'sent'})
        self.assertTrue(all(row['sent_at'] for row in stored))
        self.assertEqual(len({row['dedupe_key'] for row in stored}), 2)

        self.scan(expect=0)
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), 2, 'repeat scans must not resend notifications')
        self.assertEqual(len(self.notifications()), 2)
        self.assertEqual({row['status'] for row in self.outbox()}, {'sent'})

    def test_reopened_and_needs_human_notify_once(self):
        build_database(self.database, [group(1), group(2)])
        self.scan(expect=0)
        baseline = len(self.sends())
        self.mutate("UPDATE exception_groups SET status='reopened',"
                    " last_seen_at='2026-12-04 02:00:00.000000' WHERE id=1")
        self.mutate("UPDATE exception_groups SET status='needs_human',"
                    " last_seen_at='2026-12-04 02:00:00.000000' WHERE id=2")
        self.scan(expect=0)
        new = self.sends()[baseline:]
        self.assertEqual(sorted(self.body_fields(record)['reason'] for record in new),
                         ['needs_human', 'reopened'])
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), baseline + 2)

    def test_growth_below_threshold_is_silent_and_large_growth_notifies(self):
        build_database(self.database, [group(1), group(2), group(3)])
        self.scan(expect=0)
        baseline = len(self.sends())
        # delta 5 < 10 and 6 < 2x -> silent; delta 10 and 11 >= 2x -> notify;
        # resolved group is terminal even with a huge count.
        self.mutate("UPDATE exception_groups SET occurrence_count=6,"
                    " last_seen_at='2026-12-04 03:00:00.000000' WHERE id=1")
        self.mutate("UPDATE exception_groups SET occurrence_count=11,"
                    " last_seen_at='2026-12-04 03:00:00.000000' WHERE id=2")
        self.mutate("UPDATE exception_groups SET occurrence_count=99, status='resolved',"
                    " last_seen_at='2026-12-04 03:00:00.000000' WHERE id=3")
        self.scan(expect=0)
        new = self.sends()[baseline:]
        self.assertEqual([self.body_fields(record)['group_id'] for record in new], ['2'])
        self.assertEqual(self.body_fields(new[0])['reason'], 'significant_growth')
        # Same data again must stay silent: growth is measured from the last notification.
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), baseline + 1)

    def test_terminal_statuses_are_never_notified(self):
        build_database(self.database, [group(1, status='resolved'), group(2, status='ignored')])
        self.scan(expect=0)
        self.assertEqual(self.sends(), [])
        self.assertEqual(self.notifications(), [])

    def test_send_failure_keeps_outbox_and_alerts_then_retries(self):
        build_database(self.database, [group(1)])
        result = self.scan(cli_exit=4, expect=1)
        self.assertIn('"failed": true', result.stdout)
        pending = [row for row in self.outbox() if row['kind'] == 'group']
        self.assertEqual([row['status'] for row in pending], ['pending'])
        self.assertEqual(pending[0]['last_error'], 'RuntimeError')
        self.assertGreaterEqual(pending[0]['attempts'], 1)
        self.assertEqual([row['status'] for row in self.notifications()], ['pending'])
        alert = [row for row in self.outbox() if row['kind'] == 'alert']
        self.assertEqual(len(alert), 1, 'a delivery failure must raise exactly one alert')

        attempts_before = len(self.sends())
        self.scan(expect=0)
        self.assertEqual({row['status'] for row in self.outbox()}, {'sent'})
        stored = self.notifications()
        self.assertEqual([row['status'] for row in stored], ['sent'])
        self.assertTrue(stored[0]['sent_at'])
        recovered = [record for record in self.sends()[attempts_before:]
                     if record['argv'][record['argv'].index('--to') + 1] == RECIPIENT]
        subjects = [record['argv'][record['argv'].index('--subject') + 1] for record in recovered]
        self.assertEqual(len(subjects), 2, 'one group message plus one failure alert')
        self.assertEqual(len([s for s in subjects if s.startswith('[tradeManager/drw]')]), 1)
        # The failure was announced before recovery, never silently dropped.
        self.assertTrue(any('[ubuntu02][exception-center.scanner][P1]' in s for s in subjects))

    def test_unsent_notification_never_silences_the_exception(self):
        build_database(self.database, [group(1)])
        self.scan(cli_exit=4, expect=1)
        self.assertEqual([row['status'] for row in self.notifications()], ['pending'])
        # Losing the local outbox must not turn the pending row into a baseline.
        shutil.rmtree(self.state)
        self.log.unlink()
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), 1)
        self.assertEqual([row['status'] for row in self.notifications()], ['sent'])

    def test_missing_database_alerts_and_does_not_create_it(self):
        result = self.scan(database=self.dir / 'absent.sqlite', expect=1)
        alerts = [row for row in self.outbox() if row['kind'] == 'alert']
        self.assertEqual(len(alerts), 1)
        self.assertIn('scan_', alerts[0]['dedupe_key'])
        self.assertFalse((self.dir / 'absent.sqlite').exists())
        records = self.sends()
        self.assertEqual(len(records), 1)
        subject = records[0]['argv'][records[0]['argv'].index('--subject') + 1]
        self.assertIn('ubuntu02', subject)
        self.assertIn('P1', subject)
        self.assertEqual(records[0]['argv'][records[0]['argv'].index('--to') + 1], RECIPIENT)

    def test_missing_sample_event_fails_loudly_instead_of_notifying(self):
        build_database(self.database, [group(1)], with_sample_event=set())
        result = self.scan(expect=1)
        self.assertIn('"failed": true', result.stdout)
        alerts = [row for row in self.outbox() if row['kind'] == 'alert']
        self.assertEqual(len(alerts), 1)
        self.assertIn('scan_RuntimeError', alerts[0]['dedupe_key'])
        self.assertEqual(self.notifications(), [])
        subjects = [record['argv'][record['argv'].index('--subject') + 1] for record in self.sends()]
        self.assertEqual(len(subjects), 1)
        self.assertIn('扫描或投递失败', subjects[0])

    def test_unreachable_cli_leaves_durable_state(self):
        build_database(self.database, [group(1)])
        missing_cli = self.dir / 'no-such-orca'
        command = [sys.executable, str(SCANNER), '--database', str(self.database),
                   '--state-dir', str(self.state), '--orca-cli', str(missing_cli)]
        result = subprocess.run(command, text=True, capture_output=True, timeout=120)
        self.assertEqual(result.returncode, 1)
        stored = self.notifications()
        self.assertTrue(stored, 'the pending notification row mirrors the outbox item')
        self.assertEqual({row['status'] for row in stored}, {'pending'})
        self.assertTrue(all(row['sent_at'] is None for row in stored))
        self.assertEqual({row['status'] for row in self.outbox()}, {'pending'})

    def test_concurrent_run_is_skipped(self):
        build_database(self.database, [group(1)])
        self.state.mkdir(mode=0o700)
        with (self.state / 'scan.lock').open('a') as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            result = self.scan(expect=0)
        self.assertIn('already running', result.stdout)
        self.assertEqual(self.sends(), [])

    def test_canary_self_test_types_are_never_notified(self):
        build_database(self.database, [
            group(1, exception_type='ops.exception_center.sender_canary', severity='P4'),
            group(2, project_code='console-new', instance_code='hld'),
        ])
        report = json.loads(self.scan('--dry-run', expect=0).stdout)
        self.assertEqual(report['excluded'], 1)
        self.assertEqual([item['group_id'] for item in report['candidates']], [2])
        self.scan(expect=0)
        self.assertEqual(len(self.sends()), 1)
        self.assertEqual([row['group_id'] for row in self.notifications()], [2])

    def test_exclusion_list_is_configurable(self):
        build_database(self.database, [group(1), group(2, exception_type='ops.exception_center.sender_canary')])
        self.scan('--exclude-types', 'RuntimeException', expect=0)
        subjects = [record['argv'][record['argv'].index('--subject') + 1] for record in self.sends()]
        self.assertEqual(len(subjects), 1)
        self.assertIn('sender_canary', subjects[0])

    def test_sender_handle_is_configurable(self):
        build_database(self.database, [group(1)])
        self.scan('--from', 'bot:exception-scanner', expect=0)
        record = self.sends()[0]
        self.assertEqual(record['argv'][record['argv'].index('--from') + 1], 'bot:exception-scanner')

    def test_scanner_never_uses_builtin_notify_or_other_channels(self):
        build_database(self.database, [group(1), group(2, project_code='console-new', instance_code='sw')])
        self.scan(expect=0)
        for record in self.sends():
            self.assertNotIn('notify', record['argv'])
            self.assertEqual(record['argv'][:2], ['orchestration', 'send'])
            self.assertEqual(record['argv'][record['argv'].index('--to') + 1], RECIPIENT)
            self.assertEqual(record['argv'][record['argv'].index('--type') + 1], 'question')
        self.assertNotIn('develop', (self.log.read_text(encoding='utf-8')).lower())


if __name__ == '__main__':
    unittest.main(verbosity=2)
