# Phase 1c — Summary (Accounts, Reports, Download, Theme, Editor)

## What the user can do

- **CRUD journals**: create, rename, edit (dual-pane), delete from the index page.
- **Dual-pane editor**: CodeMirror 6 editor (right) with live balances panel (left). Save validates via `hledger check`; invalid content is rejected with stderr shown verbatim.
- **Balance Sheet**: Assets, Liabilities, Equity sections. A synthetic `equity:retained-earnings` row is injected when net income ≠ 0 so the sheet balances. Headline "Equity (Net Assets)" metric and a "Check: Assets − (Liabilities + Equity) ≈ 0" line.
- **Profit & Loss**: Income and Expenses sections with a net total.
- **Accounts page**: Flat list grouped by prefix (assets/liabilities/equity/income/expenses). "New Account" modal creates `account` directives in the journal file.
- **Download journal**: Plaintext `.journal` export via `GET /journals/{id}/download`. Decrypts on-the-fly; no-cache headers; never serves `.enc` files.
- **Theme toggle**: Light/dark mode via Tailwind `darkMode: 'class'`, persisted in `localStorage`, toggled from nav bar.
- **Editor highlighting**: CodeMirror StreamLanguage tokenizer with Catppuccin Mocha base. Custom tags via `tokenTable` for prefix-based account coloring (assets=green, liabilities=red, equity=mauve, income=teal, expenses=peach). Amounts inherit their account color. Dates/directives blue bold; descriptions/account keyword white; comments italic.

## Architecture

- **Backend**: Laravel 12, Inertia.js, SQLite (metadata only).
- **Frontend**: React via Inertia, Tailwind CSS, HeadlessUI, CodeMirror 6.
- **Financial engine**: `hledger` CLI (`check`, `balance`, `balancesheetequity`, `incomestatement`, `accounts`).
- **Journal storage**: Encrypted at rest via `Crypt::encryptString()`. Path: `storage/app/private/journals/{user_id}/{uuid}.journal.enc`.
- **Temp files**: Created in `storage/app/private/tmp/` with 0600 perms, always deleted in `finally`.
- **Locking**: Per-journal `flock(LOCK_EX)` via `storage/app/locks/{uuid}.lock`.
- **Atomic writes**: temp plaintext → hledger check → encrypt → atomic rename → cleanup.
- **Process execution**: `Symfony\Component\Process\Process` with args arrays (no shell interpolation), `LANG=C.UTF-8` / `LC_ALL=C.UTF-8`, 30s timeout.
- **Authorization**: `JournalFilePolicy` enforced via `$this->authorize()` on every controller action.

## Account creation rules

- Prefix: one of `assets`, `liabilities`, `equity`, `income`, `expenses`.
- Suffix: `[a-z0-9:-]` only. Full regex: `^(assets|liabilities|equity|income|expenses):[a-z0-9-]+(:[a-z0-9-]+)*$`.
- Sanitization (identical in PHP `AccountSanitiser` and JS `accountSanitiser.js`): lowercase → trim → whitespace→hyphen → strip invalid chars → collapse colons → trim colons → reject if empty.
- Duplicate detection via `hledger accounts` output (covers both directives and posting-implied accounts).
- `addAccountDirective()` runs the entire read→check→modify→write under a single per-journal flock.

## Retained-earnings injection

- `JournalService::getBalanceSheet()` runs both `balancesheetequity` and `incomestatement` against the same temp file.
- If `incomestatement` net total ≠ 0, a synthetic `equity:retained-earnings` row is appended to the Equity section, and the section total is updated.
- Frontend renders it like any other equity row; the Balance Sheet check line reads ≈ 0.

## Download endpoint

- Route: `GET /journals/{journal}/download` (`journals.download`).
- Authorization: `JournalFilePolicy::view`.
- Response: decrypted plaintext with `Content-Type: text/plain; charset=utf-8`, `Content-Disposition: attachment; filename="<slug>.journal"`, no-cache headers.
- Filename: `Str::slug(name)` with fallback to `journal-{uuid}`.

## Data guarantees

- No financial data in SQLite. `journal_files` stores only metadata (id, user_id, name, encrypted_path, content_hash, validation timestamps).
- `encrypted_path` is NOT mass-assignable (not in `$fillable`).
- Journals encrypted at rest; plaintext exists only in ephemeral temp files.
- `content_hash` (SHA-256 of plaintext) stored for integrity; not currently verified on read.

## Safety guarantees

- Locked atomic writes with flock check, temp cleanup in `finally`.
- Path traversal prevention: string-level guards + realpath containment.
- No shell interpolation: all Process calls use args arrays.
- UTF-8 locale on all hledger calls.
- Policy authorization on every route/action.
- Session encryption recommended for production (`SESSION_ENCRYPT=true`).
- Local disk `serve => false` prevents direct serving of storage files.

## Not included (out of scope)

- Account renaming across journal history.
- Account deletion (manual editor removal only).
- Multi-currency support beyond what hledger provides natively.
- Sharing/workspaces, auto-balance, opinionated categories.
- Date-range filtering on reports.
