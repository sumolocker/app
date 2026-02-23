# Operations Guide

## File layout

```
storage/
  app/
    private/
      journals/
        {userId}/
          {uuid}.journal.enc    # Encrypted journal (0600)
      tmp/                       # Short-lived temp files (auto-cleaned)
    locks/
      {journalId}.lock           # Per-journal flock files
  logs/
    laravel.log                  # Application log
database/
  database.sqlite                # Users, sessions, journal metadata (no financial data)
```

## Backup

### What to back up

1. **`storage/app/private/journals/`** -- all encrypted journal files.
2. **`database/database.sqlite`** -- user accounts and journal metadata.
3. **`.env` (specifically `APP_KEY`)** -- without this key, encrypted journals cannot be decrypted. Store it separately in a secrets manager or offline vault.

### Backup procedure

```bash
# Stop writes (optional but safest)
php artisan down

# Copy encrypted journals
tar czf journals-$(date +%Y%m%d).tar.gz -C storage/app/private journals/

# Copy database
cp database/database.sqlite database-$(date +%Y%m%d).sqlite

# Resume
php artisan up
```

### Restore procedure

```bash
# Restore journals
tar xzf journals-YYYYMMDD.tar.gz -C storage/app/private/

# Restore database
cp database-YYYYMMDD.sqlite database/database.sqlite

# Ensure APP_KEY in .env matches the key used when the backup was created.
# Run permissions check
php artisan journals:cleanup-orphans
```

## Orphan cleanup

Over time, orphaned encrypted files can accumulate (e.g. from interrupted operations or manual DB edits). The cleanup command detects and optionally removes them.

```bash
# Dry-run: see what would be done (safe, no changes)
php artisan journals:cleanup-orphans

# Apply: delete orphans and fix permissions
php artisan journals:cleanup-orphans --apply
```

The command:
- Compares files on disk (`journals/*/*.journal.enc`) against `JournalFile` database records
- Reports orphaned files (on disk but not in DB)
- Reports files with incorrect permissions (not 0600)
- With `--apply`: deletes orphans and chmods referenced files to 0600
- Never touches files outside `storage/app/private/journals/`

## Permissions check

Verify file permissions manually:

```bash
# All .journal.enc files should be 0600
find storage/app/private/journals -name '*.journal.enc' -exec stat -c '%a %n' {} \;

# All directories should be 0700
find storage/app/private/journals -type d -exec stat -c '%a %n' {} \;

# Lock directory
stat -c '%a %n' storage/app/locks/
```

## Logs

Application logs are in `storage/logs/laravel.log`. Key things to look for:

- `RuntimeException: Could not open lock file` -- lock directory missing or wrong permissions
- `RuntimeException: Invalid journal path` -- path traversal attempt blocked
- `DecryptException` -- APP_KEY mismatch or corrupted encrypted file
- hledger validation errors are returned to the user in the UI, not logged

## Troubleshooting

| Symptom | Likely cause | Fix |
|---------|-------------|-----|
| "Could not open lock file" | `storage/app/locks/` missing or wrong owner | `mkdir -p storage/app/locks && chmod 0700 storage/app/locks && chown www-data: storage/app/locks` |
| "Journal path escapes storage" | Corrupted `encrypted_path` in DB | Check `journal_files` table; paths must start with `journals/` |
| Blank editor, no balances | hledger not on PATH | Verify `which hledger` returns a path from the web server user's environment |
| DecryptException on read | APP_KEY changed or wrong | Restore the original APP_KEY from backup |
| Stale content hash warnings | DB out of sync with file | Re-save the journal from the editor (forces hash recalculation) |
| Temp files accumulating in `storage/app/private/tmp/` | Process crash (SIGKILL, OOM) | Delete `*.journal` and `*.enc` files in `tmp/` manually, or add a cron: `find storage/app/private/tmp -mmin +10 -delete` |
