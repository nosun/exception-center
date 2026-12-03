#!/usr/bin/env python3
"""Hourly production scanner. No Laravel notifier or business sender is involved."""
import argparse
import datetime as dt
import fcntl
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import subprocess
import sys

CHANNEL = 'orca_panshi'
TERMINAL = {'resolved', 'ignored'}
# Self-test rows prove the pipeline works; they must not wake the on-call bot.
DEFAULT_EXCLUDED_TYPES = ('ops.exception_center.sender_canary',)


def now():
    return dt.datetime.now(dt.timezone.utc).isoformat(timespec='microseconds')


def connect(path, readonly=False):
    connection = sqlite3.connect(Path(path).resolve().as_uri() + ('?mode=ro' if readonly else '?mode=rw'), uri=True, timeout=10)
    connection.row_factory = sqlite3.Row
    connection.execute('PRAGMA busy_timeout=10000')
    return connection


def state_open(directory):
    directory.mkdir(mode=0o700, parents=True, exist_ok=True)
    connection = sqlite3.connect(directory / 'outbox.sqlite', timeout=10)
    connection.row_factory = sqlite3.Row
    connection.executescript('''
        CREATE TABLE IF NOT EXISTS outbox (
            dedupe_key TEXT PRIMARY KEY, kind TEXT NOT NULL, payload TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
            sent_at TEXT, last_error TEXT);
        CREATE TABLE IF NOT EXISTS observations (group_id INTEGER PRIMARY KEY, status TEXT NOT NULL);
    ''')
    connection.commit()
    return connection


def queue(state, key, kind, payload):
    with state:
        state.execute('INSERT OR IGNORE INTO outbox(dedupe_key,kind,payload) VALUES(?,?,?)',
                      (key, kind, json.dumps(payload, ensure_ascii=False)))


def notification(database, key, payload):
    stamp = now()
    with database:
        database.execute('''INSERT OR IGNORE INTO exception_notifications
            (group_id,channel_code,notification_type,dedupe_key,status,attempts,payload_summary_json,created_at,updated_at)
            VALUES(?,?,?,?, 'pending',0,?,?,?)''',
            (payload['group_id'], CHANNEL, 'production_exception', key,
             json.dumps(payload, ensure_ascii=False), stamp, stamp))
    return database.execute('SELECT status,sent_at FROM exception_notifications WHERE dedupe_key=?', (key,)).fetchone()


def select_notifications(database, state, minimum, ratio, excluded=()):
    # One read snapshot prevents mixed group/event versions during aggregation.
    if database.in_transaction:
        database.rollback()
    database.execute('BEGIN')
    try:
        groups = database.execute('''SELECT g.*, e.event_id AS verified_event_id
            FROM exception_groups g LEFT JOIN exception_events e ON e.event_id=g.sample_event_id
            WHERE g.environment='production' ORDER BY g.id''').fetchall()
        history = database.execute('''SELECT group_id,payload_summary_json FROM exception_notifications
            WHERE channel_code=? AND status='sent' ORDER BY id''', (CHANNEL,)).fetchall()
    finally:
        # Read-only snapshot: never leave the transaction open for the writer.
        database.rollback()
    baselines = {}
    # Only a delivered notification is a baseline: a row that never left the outbox
    # must not silence the exception (state loss or a CLI outage would lose it).
    for row in history:
        baselines[row['group_id']] = json.loads(row['payload_summary_json'])
    candidates = []
    observations = []
    excluded_count = 0
    for row in groups:
        group = dict(row)
        gid = group['id']
        baseline = baselines.get(gid)
        previous = state.execute('SELECT status FROM observations WHERE group_id=?', (gid,)).fetchone() if state else None
        previous_status = previous['status'] if previous else (baseline['status'] if baseline else None)
        observations.append((gid, group['status']))
        if group['status'] in TERMINAL or group['exception_type'] in excluded:
            if group['exception_type'] in excluded:
                excluded_count += 1
            continue
        reason = None
        if baseline is None and group['status'] in {'new', 'reopened', 'needs_human'}:
            reason = 'new' if group['status'] == 'new' else group['status']
        elif group['status'] in {'reopened', 'needs_human'} and previous_status != group['status']:
            reason = group['status']
        elif baseline and group['last_seen_at'] > baseline['last_seen_at']:
            count = group['occurrence_count']
            if count - baseline['occurrence_count'] >= minimum and count >= baseline['occurrence_count'] * ratio:
                reason = 'significant_growth'
        if reason is None:
            continue
        if not group['verified_event_id']:
            raise RuntimeError('missing sample event')
        fields = ['fingerprint', 'sample_event_id', 'project_code', 'instance_code', 'severity',
                  'exception_type', 'occurrence_count', 'first_seen_at', 'last_seen_at', 'status']
        payload = {field: group[field] for field in fields}
        payload.update(group_id=gid, reason=reason)
        # Deliberately avoid raw exception messages, context, URLs and customer identifiers.
        payload['impact_summary'] = (f"{group['project_code']}/{group['instance_code']} 累计发生 "
                                     f"{group['occurrence_count']} 次；状态 {group['status']}；触发原因 {reason}。"
                                     '业务损失与影响订单数需人工核实。')
        digest = hashlib.sha256(json.dumps(payload, sort_keys=True).encode()).hexdigest()
        candidates.append((f'orca:production:{gid}:{digest}', payload))
    return candidates, observations, excluded_count


def send(cli, payload, timeout, alert=False, sender=None):
    if alert:
        subject = '[ubuntu02][exception-center.scanner][P1] 扫描或投递失败'
        body = payload['message']
    else:
        subject = f"[{payload['project_code']}/{payload['instance_code']}][{payload['exception_type']}][{payload['severity']}]"
        body = '\n'.join(f'{key}: {value}' for key, value in payload.items())
    # Fixed recipient and question type wake the responsible bot. Never invoke notify.
    # --from is required outside an Orca terminal: a systemd unit has no caller handle.
    command = [cli, 'orchestration', 'send', '--to', 'bot:磐石', '--type', 'question']
    if sender:
        command += ['--from', sender]
    command += ['--subject', subject, '--body-file', '-']
    result = subprocess.run(command, input=body, text=True,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=timeout, check=False)
    if result.returncode:
        # CLI output may contain credentials or message bodies; retain only safe diagnostics.
        raise RuntimeError(f'orca send exit {result.returncode}')


def flush(state, database, cli, timeout, sender):
    failed = False
    for item in state.execute("SELECT * FROM outbox WHERE status!='sent' ORDER BY rowid").fetchall():
        payload = json.loads(item['payload'])
        key = item['dedupe_key']
        try:
            if item['kind'] == 'group':
                if database is None:
                    failed = True
                    continue
                receipt = notification(database, key, payload)
                if receipt['status'] == 'sent':
                    with state:
                        state.execute("UPDATE outbox SET status='sent',sent_at=? WHERE dedupe_key=?", (receipt['sent_at'], key))
                    continue
                # delivered is a durable local receipt: SQLite update retries must not resend.
                if item['status'] == 'delivered':
                    with database:
                        database.execute("UPDATE exception_notifications SET status='sent',sent_at=?,last_error=NULL,updated_at=? WHERE dedupe_key=?",
                                         (item['sent_at'], now(), key))
                    with state:
                        state.execute("UPDATE outbox SET status='sent' WHERE dedupe_key=?", (key,))
                    continue
            with state:
                state.execute('UPDATE outbox SET attempts=attempts+1 WHERE dedupe_key=?', (key,))
            if item['kind'] == 'group':
                with database:
                    database.execute('UPDATE exception_notifications SET attempts=attempts+1,updated_at=? WHERE dedupe_key=?', (now(), key))
            send(cli, payload, timeout, alert=item['kind'] == 'alert', sender=sender)
            stamp = now()
            with state:
                state.execute("UPDATE outbox SET status=?,sent_at=?,last_error=NULL WHERE dedupe_key=?",
                              ('delivered' if item['kind'] == 'group' else 'sent', stamp, key))
            if item['kind'] == 'group':
                with database:
                    database.execute("UPDATE exception_notifications SET status='sent',sent_at=?,last_error=NULL,updated_at=? WHERE dedupe_key=?", (stamp, stamp, key))
                with state:
                    state.execute("UPDATE outbox SET status='sent' WHERE dedupe_key=?", (key,))
        except Exception as error:
            failed = True
            diagnostic = type(error).__name__
            with state:
                state.execute('UPDATE outbox SET last_error=? WHERE dedupe_key=?', (diagnostic, key))
            if item['kind'] == 'group' and database:
                try:
                    with database:
                        database.execute("UPDATE exception_notifications SET last_error=?,updated_at=? WHERE dedupe_key=?", (diagnostic, now(), key))
                except sqlite3.Error:
                    pass
    return failed


def alert(state, category):
    hour = dt.datetime.now(dt.timezone.utc).strftime('%Y%m%d%H')
    queue(state, f'alert:{category}:{hour}', 'alert', {'message':
          f'ubuntu02 production 异常扫描器失败：{category}。outbox 保留待重试；请检查 exception-center-scan.service 日志、SQLite 可用性及 Orca CLI。'})


def run(args):
    state = None
    database = None
    if args.dry_run:
        state_path = args.state_dir / 'outbox.sqlite'
        if state_path.exists():
            state = connect(state_path, True)
        with connect(args.database, True) as database:
            candidates, _, excluded_count = select_notifications(database, state, args.growth_min,
                                                                args.growth_ratio, args.excluded_types)
        print(json.dumps({'dry_run': True, 'excluded': excluded_count,
                          'excluded_types': list(args.excluded_types),
                          'candidates': [p for _, p in candidates]}, ensure_ascii=False))
        return 0
    args.state_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    # An existing directory may predate this scanner; keep the outbox private.
    os.chmod(args.state_dir, 0o700)
    with (args.state_dir / 'scan.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            print('Scanner already running')
            return 0
        state = state_open(args.state_dir)
        emergency = args.state_dir.parent / 'scanner-emergency.json'
        if emergency.exists():
            queue(state, 'alert:state-recovery:' + hashlib.sha256(emergency.read_bytes()).hexdigest(),
                  'alert', json.loads(emergency.read_text()))
            emergency.unlink()
        failed = False
        excluded_count = 0
        try:
            database = connect(args.database)
            candidates, observations, excluded_count = select_notifications(
                database, state, args.growth_min, args.growth_ratio, args.excluded_types)
            for key, payload in candidates:
                queue(state, key, 'group', payload)
                notification(database, key, payload)
            with state:
                state.executemany('INSERT OR REPLACE INTO observations(group_id,status) VALUES(?,?)', observations)
        except Exception as error:
            failed = True
            alert(state, 'scan_' + type(error).__name__)
        delivery_failed = flush(state, database, args.orca_cli, args.timeout, args.sender)
        if delivery_failed:
            alert(state, 'delivery')
            # Try the failure alert immediately, but do not retry failed group sends in this run.
            for item in state.execute("SELECT * FROM outbox WHERE kind='alert' AND status='pending'").fetchall():
                try:
                    send(args.orca_cli, json.loads(item['payload']), args.timeout, alert=True,
                         sender=args.sender)
                    with state:
                        state.execute("UPDATE outbox SET status='sent',sent_at=?,attempts=attempts+1 WHERE dedupe_key=?", (now(), item['dedupe_key']))
                except Exception as error:
                    with state:
                        state.execute('UPDATE outbox SET attempts=attempts+1,last_error=? WHERE dedupe_key=?', (type(error).__name__, item['dedupe_key']))
        counts = dict(state.execute('SELECT status,count(*) FROM outbox GROUP BY status').fetchall())
        print(json.dumps({'outbox': counts, 'excluded': excluded_count,
                          'failed': failed or delivery_failed}))
        if database:
            database.close()
        state.close()
        return int(failed or delivery_failed)


def main():
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--database', default=os.getenv('EXCEPTION_SCAN_DATABASE', '/var/lib/exception-center/production.sqlite'))
    parser.add_argument('--state-dir', type=Path, default=Path(os.getenv('EXCEPTION_SCAN_STATE_DIR', '/var/lib/exception-center/scanner')))
    parser.add_argument('--orca-cli', default=os.getenv('EXCEPTION_SCAN_ORCA_CLI', '/root/.orca/cli/bin/orca'))
    parser.add_argument('--from', dest='sender', default=os.getenv('EXCEPTION_SCAN_FROM', 'scanner:ubuntu02'),
                        help='Orca sender handle; a systemd unit has no calling terminal')
    parser.add_argument('--growth-min', type=int, default=int(os.getenv('EXCEPTION_SCAN_GROWTH_MIN', '10')))
    parser.add_argument('--growth-ratio', type=float, default=float(os.getenv('EXCEPTION_SCAN_GROWTH_RATIO', '2')))
    parser.add_argument('--timeout', type=int, default=int(os.getenv('EXCEPTION_SCAN_TIMEOUT', '45')))
    parser.add_argument('--exclude-types', dest='excluded_types',
                        default=os.getenv('EXCEPTION_SCAN_EXCLUDE_TYPES', ','.join(DEFAULT_EXCLUDED_TYPES)),
                        help='comma-separated exception_type values that never notify')
    parser.add_argument('--dry-run', action='store_true')
    args = parser.parse_args()
    args.excluded_types = tuple(item.strip() for item in args.excluded_types.split(',') if item.strip())
    if args.growth_min < 1 or args.growth_ratio <= 1 or args.timeout < 1:
        parser.error('growth-min/timeout must be positive and growth-ratio must exceed 1')
    if not args.sender.strip():
        parser.error('sender handle must not be empty')
    try:
        return run(args)
    except Exception as error:
        if args.dry_run:
            print('Dry-run failed: ' + type(error).__name__, file=sys.stderr)
            return 1
        # Independent state failure cannot safely use that same SQLite outbox.
        # A durable emergency file is imported/retried on the next successful run.
        payload = {'message': 'ubuntu02 production 异常扫描器状态存储失败：' + type(error).__name__}
        try:
            emergency = args.state_dir.parent / 'scanner-emergency.json'
            with emergency.open('w') as stream:
                json.dump(payload, stream, ensure_ascii=False)
                stream.flush()
                os.fsync(stream.fileno())
            send(args.orca_cli, payload, args.timeout, alert=True, sender=args.sender)
        except Exception:
            pass
        print('Scanner failed: ' + type(error).__name__, file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
