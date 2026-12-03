#!/usr/bin/env python3
"""Online SQLite backup; never mutates the source or removes existing backups."""

import datetime
import os
from pathlib import Path
import sqlite3


def main():
    source = Path(os.environ["DB_DATABASE"]).resolve(strict=True)
    directory = source.parent / "backups"
    directory.mkdir(mode=0o700, exist_ok=True)
    timestamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%S%fZ")
    target = directory / f"{source.stem}-{timestamp}.sqlite"
    # Exclusive creation prevents replacing an existing artifact, including symlinks.
    descriptor = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    os.close(descriptor)
    with sqlite3.connect(source.as_uri() + "?mode=ro", uri=True) as database:
        with sqlite3.connect(target) as backup:
            database.backup(backup)
            if backup.execute("PRAGMA integrity_check").fetchone() != ("ok",):
                raise RuntimeError("Backup integrity check failed; artifact retained for inspection")
    print(f"SQLite backup verified: {target.name}")


if __name__ == "__main__":
    main()
