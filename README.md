# SumoLocker

A self-hosted, encrypted double-entry bookkeeping application powered by [hledger](https://hledger.org). Financial truth lives exclusively in plain-text `.journal` files -- never in a database.

## What it does

SumoLocker gives you a web UI for managing hledger journals with encryption at rest and real-time validation. You type standard hledger journal syntax, and the app validates it with hledger itself before encrypting and committing.

**Capabilities:**

- Create, rename, and delete journals (each user can own multiple independent files)
- Edit journals in a dual-pane view: CodeMirror 6 editor on the right, live account balances on the left
- Create, edit, and delete transactions via structured forms (date, description, postings)
- Balance Sheet and Income Statement reports with date filtering
- Import/export journal files (with `include` directive blocking)
- Account management: add new accounts, rename account leaf segments across the journal
- Backfill tool to add `tx-id` comment lines to legacy transactions
- Normalise Accounts tool to canonicalize account names with non-destructive collision reporting
- Server-side transaction pagination and account-type filtering
- Optimistic concurrency: second-tab edits trigger a visible "changed elsewhere" banner, never silent overwrites
- Standard email/password authentication via Laravel Breeze

There is no opinionated chart of accounts, no category dropdowns, and no auto-balancing. You type plain hledger syntax and get direct feedback from hledger.

## Architecture

| Layer | Technology |
|-------|------------|
| Backend | Laravel 12, PHP 8.3 |
| Frontend | React 18 via Inertia.js v2 |
| Editor | CodeMirror 6 with custom hledger syntax highlighting |
| Ledger engine | hledger CLI (invoked via Symfony Process, array args, no shell interpolation) |
| Storage | AES-256-CBC encrypted `.journal.enc` files on disk (via Laravel `APP_KEY`) |
| Database | SQLite -- stores only users, sessions, and journal file metadata (no financial data) |
| Styling | Tailwind CSS v3 |

## Threat model summary

**What is protected:**

- Journal contents are encrypted at rest with `Crypt::encryptString()` (AES-256-CBC). Plaintext only exists in memory and in short-lived temp files (0600, UUID-named, deleted in `finally` blocks).
- Every encrypted file is 0600; every journal directory is 0700.
- All writes are locked (per-journal `flock`), validated by hledger, and committed via atomic `rename()`.
- Path traversal is blocked by `assertPathSafe()` (string guards + `realpath` containment).

**What is NOT protected against:**

- An attacker with root access to the server can read `APP_KEY` from `.env` and decrypt all journals.
- Losing `APP_KEY` means losing access to all encrypted journals permanently.
- hledger is trusted as a local binary; it is not sandboxed beyond process timeout and locale pinning.

See [SECURITY.md](SECURITY.md) for the full security model.

## Quick start

See [INSTALL.md](INSTALL.md) for full installation instructions.

```bash
git clone <repo-url> sumolocker && cd sumolocker
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
npm install && npm run build
php artisan serve
```

## Documentation

- [INSTALL.md](INSTALL.md) -- Installation and deployment
- [OPERATIONS.md](OPERATIONS.md) -- Backup, restore, troubleshooting
- [SECURITY.md](SECURITY.md) -- Security model and guarantees
- [CHANGELOG.md](CHANGELOG.md) -- Release history
- [LICENSE](LICENSE) -- MIT license
- [LICENSE_NOTES.md](LICENSE_NOTES.md) -- Third-party license obligations
- [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) -- Third-party software notices

## License

MIT. See [LICENSE](LICENSE).

hledger is GPL-3.0-or-later and is invoked as a separate process (not linked). See [LICENSE_NOTES.md](LICENSE_NOTES.md) for details.
