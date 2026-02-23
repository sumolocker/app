# Installation

## Prerequisites

| Dependency | Version | Notes |
|------------|---------|-------|
| PHP | 8.3+ | Extensions: pdo_sqlite, mbstring, xml, tokenizer, ctype, curl, fileinfo, openssl, zip, bcmath, gd |
| Composer | 2.x | PHP dependency manager |
| Node.js | 22+ | Frontend build tooling |
| npm | 10+ | Comes with Node.js |
| hledger | 1.40+ | Must be on `$PATH`. Tested with 1.50.3. |
| SQLite | 3.x | Default database; no external server required |

## Standard installation

```bash
git clone <repo-url> sumolocker
cd sumolocker

cp .env.example .env
composer install --no-dev --optimize-autoloader

php artisan key:generate      # CRITICAL: back up APP_KEY -- it encrypts all journals
php artisan migrate --force

npm ci
npm run build
```

## Environment variables

Key variables in `.env`:

| Variable | Required | Description |
|----------|----------|-------------|
| `APP_KEY` | Yes | Encryption key for all journal files. **Back this up.** Losing it = losing all journals. |
| `APP_ENV` | Yes | Set to `production` for deployment |
| `APP_DEBUG` | Yes | Set to `false` in production |
| `APP_URL` | Yes | Full URL (e.g. `https://ledger.example.com`) |
| `DB_CONNECTION` | No | Defaults to `sqlite` |
| `SESSION_DRIVER` | No | Defaults to `database` |

## Storage layout and permissions

After installation, ensure these directories exist with correct permissions:

```
storage/app/private/
  journals/          # 0700 -- encrypted .journal.enc files, one subdir per user
  tmp/               # 0700 -- short-lived temp files (plaintext + encrypted)
storage/app/locks/   # 0700 -- per-journal flock files
```

The application creates these automatically on boot via `AppServiceProvider`, but verify after deployment:

```bash
ls -la storage/app/private/
# journals/ and tmp/ should be drwx------

ls -la storage/app/
# locks/ should be drwx------
```

The web server user (e.g. `www-data`, `nginx`, or the NixOS phpfpm pool user) must own `storage/` and `bootstrap/cache/`.

## NixOS deployment

SumoLocker runs well on NixOS with `services.phpfpm` and nginx.

Key NixOS config points:

- **PHP package:** Use `pkgs.php83` (or later) with extensions enabled via `php.withExtensions`:
  ```nix
  php = pkgs.php83.withExtensions ({ enabled, all }: enabled ++ [ all.gd all.zip ]);
  ```
- **hledger:** Add `pkgs.hledger` to `environment.systemPackages` or the phpfpm pool's `PATH`.
- **Storage permissions:** The phpfpm pool user must own `storage/` and `bootstrap/cache/`.
- **APP_KEY:** Set via `services.phpfpm.pools.<name>.phpEnv` or a secrets manager (e.g. agenix, sops-nix). Do not commit it to the Nix config.

## Docker deployment

If packaging in a Docker image:

1. Include `hledger` in the image (e.g. from the official Haskell builds or Alpine packages).
2. Set `APP_KEY` via environment variable or Docker secret -- never bake it into the image.
3. Mount a persistent volume at `storage/app/private/` for encrypted journals.
4. Mount a persistent volume at `database/` for the SQLite database.
5. See [LICENSE_NOTES.md](LICENSE_NOTES.md) for GPL obligations when bundling hledger.

## Post-install verification

```bash
php artisan --version          # should print without warnings
php artisan migrate:status     # all migrations should be "Ran"
php artisan test               # all tests should pass
which hledger                  # must be on PATH
hledger --version              # confirm version
```
