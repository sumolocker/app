# Development Deployment Guide

Run SumoLocker on a local or remote host (no Docker).

## System requirements

- PHP 8.2+ with extensions: `openssl`, `pdo_sqlite`, `mbstring`, `tokenizer`, `xml`, `ctype`, `json`, `bcmath`
- Composer 2.x
- Node.js 18+ and npm
- `hledger` CLI (v1.30+) on `$PATH`
- SQLite 3

## Initial setup

```bash
# Clone and install dependencies
cd /path/to/sumolocker
composer install
npm install

# Environment
cp .env.example .env
php artisan key:generate

# Database
touch database/database.sqlite
php artisan migrate
```

## Required directories and permissions

The app auto-creates these on boot via `AppServiceProvider`, but if you need to create them manually:

```bash
mkdir -p storage/app/private/journals
mkdir -p storage/app/private/tmp
mkdir -p storage/app/locks

chmod 700 storage/app/private/journals
chmod 700 storage/app/private/tmp
chmod 700 storage/app/locks
```

The web server user must own these directories. Temp files are created with `0600` permissions.

## Running dev servers

```bash
# Terminal 1: Laravel backend
php artisan serve

# Terminal 2: Vite frontend (HMR)
npm run dev
```

App is available at `http://localhost:8000`.

## Production .env overrides

```ini
APP_ENV=production
APP_DEBUG=false

SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
```

See `.env.example` comments for the full list.

## Backup targets

These are the critical data paths to back up:

| What                   | Path / Location                        | Notes                                      |
|------------------------|----------------------------------------|--------------------------------------------|
| Encrypted journals     | `storage/app/private/journals/`        | All financial data. Encrypted at rest.      |
| SQLite metadata DB     | `database/database.sqlite`             | Users, sessions, journal file metadata.     |
| Environment secrets    | `.env`                                 | `APP_KEY` is required to decrypt journals.  |

**Critical**: if `APP_KEY` is lost, encrypted journals cannot be recovered. Back up `.env` securely and separately from the journal files.

## Verify hledger

```bash
hledger --version
# Expected: hledger 1.30+ (tested with 1.50.3)
```

If `hledger` is not on `$PATH`, all save/report operations will fail with a Process error.

## Running tests

```bash
php artisan test
```
