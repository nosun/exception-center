#!/usr/bin/env python3
"""Stand-in for the Orca CLI used by the scanner tests.

Records every invocation (argv plus message body) as one JSON line in the file
named by FAKE_ORCA_LOG, then exits with FAKE_ORCA_EXIT (default 0) so a test can
simulate a CLI that is down or rejecting a send.
"""

import json
import os
import sys

arguments = sys.argv[1:]
body = ''
if '--body-file' in arguments:
    stream = arguments[arguments.index('--body-file') + 1]
    body = sys.stdin.read() if stream == '-' else open(stream, encoding='utf-8').read()

record = {'argv': arguments, 'body': body}
target = os.environ.get('FAKE_ORCA_LOG')
if target:
    with open(target, 'a', encoding='utf-8') as log:
        log.write(json.dumps(record, ensure_ascii=False) + '\n')

sys.exit(int(os.environ.get('FAKE_ORCA_EXIT', '0')))
