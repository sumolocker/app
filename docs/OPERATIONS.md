# Operations Guide

## Journal storage

All financial data is stored as encrypted files on disk. No financial data exists in SQLite.

```
storage/app/private/journals/{user_id}/{journal_uuid}.journal.enc
```

Each `.journal.enc` file is encrypted with Laravel's `Crypt::encryptString()` using the `APP_KEY`. Plaintext only exists in ephemeral temp files during validation.

### Required directories

The app creates these on boot via `AppServiceProvider`, but verify they exist with correct permissions:

```bash
storage/app/private/journals/   # encrypted journals (chmod 700)
storage/app/private/tmp/        # ephemeral plaintext temp files (chmod 700)
storage/app/locks/              # per-journal flock files (chmod 700)
```

Temp files are created with `0600` permissions and deleted in `finally` blocks. Lock files are small empty files used for `flock(LOCK_EX)`.

## Backup checklist

| What | Path | Notes |
|------|------|-------|
| Encrypted journals | `storage/app/private/journals/` | All financial data. Back up regularly. |
| SQLite metadata DB | `database/database.sqlite` | Users, sessions, journal file metadata. |
| Environment secrets | `.env` | `APP_KEY` is required to decrypt journals. Store securely and separately. |

**Critical**: if `APP_KEY` is lost, encrypted journals cannot be recovered.

### What NOT to back up

- `storage/app/private/tmp/` — ephemeral; should be empty between requests.
- `storage/app/locks/` — runtime lock files; recreated on demand.
- `storage/logs/` — operational logs; not required for data recovery.
- `node_modules/`, `vendor/` — reinstallable via `npm install` / `composer install`.

## Production .env guidance

```ini
APP_ENV=production
APP_DEBUG=false

SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

SESSION_DRIVER=file
CACHE_STORE=file
QUEUE_CONNECTION=sync
```

- `APP_DEBUG=false` prevents stack traces from leaking to users.
- `SESSION_ENCRYPT=true` + `SESSION_SECURE_COOKIE=true` hardens session handling.
- `file` driver for sessions/cache and `sync` queue are SQLite-friendly defaults.

## System requirements

- PHP 8.2+ with extensions: `openssl`, `pdo_sqlite`, `mbstring`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`
- `hledger` CLI (v1.30+, tested with v1.50.3) on `$PATH`
- Composer 2.x, Node.js 18+, SQLite 3

Verify hledger:

```bash
hledger --version
```

## Running dev servers

```bash
php artisan serve   # Laravel backend (terminal 1)
npm run dev         # Vite frontend with HMR (terminal 2)
```

## Running tests

```bash
php artisan test                          # full suite
php artisan test tests/Feature/JournalTest.php  # journal tests only
```
