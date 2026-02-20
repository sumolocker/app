# SumoLocker — Phase 1: The Raw Ledger Bridge

## What it does

SumoLocker is a neutral, non-opinionated double-entry bookkeeping application powered by hledger. Financial truth lives exclusively in plain-text `.journal` files — never in a database.

Phase 1 delivers the minimum viable ledger: a web interface where users write hledger journal entries in a code editor, get real-time validation from hledger itself, and see live account balances alongside their journal.

### User capabilities

- **Create, rename, and delete journals.** Each user can own multiple independent journal files.
- **Edit journals in a dual-pane view.** The left pane shows account balances computed by hledger. The right pane is a CodeMirror 6 editor with syntax highlighting for dates, account names, amounts, and comments.
- **Save with validation.** On save, hledger validates the journal. If the journal is valid, it is encrypted and committed. If not, the hledger error is shown verbatim in a red banner, the journal is not saved, and the user's text is preserved in the editor for correction.
- **Register and log in.** Standard email/password authentication via Laravel Breeze.

There is no opinionated chart of accounts, no category dropdowns, and no auto-balancing. The user types plain hledger journal syntax and gets direct feedback from hledger.

## Architecture

- **Backend:** Laravel 12 handles auth, routing, validation, file I/O, and hledger orchestration.
- **Frontend:** React via Inertia.js for server-driven SPA navigation. No separate API layer.
- **Editor:** CodeMirror 6 with a custom StreamLanguage tokenizer for hledger journal syntax (dates, account names, amounts, comments).
- **Ledger engine:** hledger CLI. All calls go through a single `HledgerService` class that passes arguments as arrays (never shell-interpolated) and returns structured `{ok, exitCode, stderr}` results.
- **Financial storage:** Encrypted `.journal.enc` files on disk, encrypted/decrypted with Laravel's `Crypt::encryptString()` / `Crypt::decryptString()` (AES-256-CBC via APP_KEY).
- **Database (SQLite):** Stores only users, sessions, and journal file metadata (name, path, ownership, timestamps). No financial data — no transactions, accounts, balances, or amounts in the database.
- **Orchestration:** `JournalService` is the single bridge between encrypted storage, temp files, hledger validation, and atomic commits. The controller never touches hledger or temp files directly.
- **Authorization:** Every journal route enforces ownership (`user_id === auth()->id()`). Routes are behind `auth` and `verified` middleware.

## Data guarantees

- **No financial data in the database.** The `journal_files` table contains only metadata: UUID, user ID, name, encrypted file path, content hash, and validation timestamps. No money fields, no journal contents, no cached balances.
- **Journals encrypted at rest.** Journal content is encrypted with `Crypt::encryptString()` before being written to disk. Plaintext only exists in memory and in short-lived temp files during validation.
- **Temp files are ephemeral.** All plaintext temp files use UUID filenames, `0600` permissions, and are deleted in `finally` blocks regardless of success, failure, or exception.

## Safety guarantees

- **Locked atomic writes.** Each journal save acquires a per-journal exclusive file lock (`flock`). The full sequence — write temp, validate, encrypt, atomic rename — runs under the lock. The lock is released in `finally`.
- **Atomic commit via rename.** The encrypted file is written to a temp path first, then moved into place with `rename()` on the same filesystem. This prevents partial writes or corruption.
- **Temp file cleanup.** Both the plaintext temp and the encrypted temp are tracked and cleaned up in `finally` blocks. If the atomic rename succeeds, the encrypted temp reference is cleared; if it fails, it is deleted.
- **Path traversal protection.** `JournalService::assertPathSafe()` rejects paths containing `..`, backslashes, or URL-encoded traversal sequences. When the file or its parent directory exists on disk, the resolved absolute path is verified to be under the `journals/` storage root.
- **No shell interpolation.** All hledger CLI calls use Symfony Process with array arguments. User input never touches a shell string.
- **flock failure handling.** If the exclusive lock cannot be acquired, the operation throws before any writes occur.

## What is intentionally not included

- **No account management UI.** Users type account names directly in the journal. There is no chart of accounts, no category picker, no autocomplete.
- **No workspaces or sharing.** Each user owns their own journals. Multi-user workspaces, teams, and sharing are deferred to a later phase.
- **No auto-balance or smart fixes.** If hledger rejects a journal, the error is shown verbatim. The app does not attempt to guess corrections.
- **No reporting beyond balances.** Phase 1 shows only the `hledger balance` output. Income statements, cash flow, and other reports are not yet implemented.
- **No import/export.** There is no CSV import, bank sync, or file download yet.

## Operational requirements

- **hledger** must be installed and available on the server's `$PATH`. Phase 1 was built and tested against hledger 1.50.3.
- **PHP 8.3+** with extensions: pdo_sqlite, mbstring, xml, tokenizer, ctype, curl, fileinfo, openssl, zip.
- **Composer** for PHP dependency management.
- **Node.js 22+** and npm for frontend build tooling.
- **SQLite** is the default database. No external database server required.
- The Laravel `APP_KEY` must be set (generated during install). This key encrypts all journal files — losing it means losing access to encrypted journals.

