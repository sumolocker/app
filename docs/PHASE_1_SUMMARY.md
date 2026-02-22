# Phase 1 Summary — The Raw Ledger Bridge

Phase 1 (sub-phases 1a through 1e) shipped a non-opinionated, hledger-powered double-entry bookkeeping app. All financial data lives exclusively in encrypted journal files on disk; SQLite stores only user and journal metadata.

## What Phase 1 delivered

- **Journal CRUD** — create, rename, delete journals from the index page.
- **Dual-pane editor** — CodeMirror 6 editor (right) with a live trial-balance panel (left). Save validates via `hledger check`; invalid content is rejected with stderr shown verbatim.
- **Balance Sheet** — Assets, Liabilities, Equity sections. A synthetic `equity:retained-earnings` row is injected when net income != 0 so the sheet balances. Headline "Equity (Net Assets)" metric and a check line.
- **Profit & Loss** — Income and Expenses sections with a net total.
- **Accounts page** — Flat list grouped by prefix. "New Account" modal creates `account` directives in the journal file.
- **Account rename** — Leaf-only rename with full subtree prefix rewrite. Live preview with impact counts.
- **Import new journal** — Upload a `.journal`/`.txt`/`.ledger` file to create a new journal. UTF-8 and `include` directive validation. hledger check before commit.
- **Replace journal** — Overwrite an existing journal's contents via file upload. Requires typing `REPLACE` to confirm. Redirects to editor with a flash banner on success.
- **Optimistic concurrency** — Editor saves send a `base_hash` (sha256 of the content the editor was opened with). The server compares it to the current `content_hash` inside the per-journal lock. On mismatch, the save is rejected with HTTP 409 and a conflict modal offers "Copy my changes" (clipboard) or "Reload latest". On success the server returns the new `contentHash` so subsequent saves stay in sync. Other write paths (accounts, import, replace) retain their existing lock-based safety and are not affected.
- **Download** — Plaintext `.journal` export with no-cache headers. Never serves `.enc` files.
- **Theme toggle** — Light/dark mode via Tailwind `darkMode: 'class'`, persisted in `localStorage`.
- **CodeMirror highlighting** — Catppuccin Mocha base with custom tags: dates/directives blue, accounts colored by prefix (assets green, liabilities red, equity mauve, income teal, expenses peach), amounts inherit account color, descriptions white, comments italic.
- **Three-dot menu** — Per-row dropdown on the index page consolidating Download, Rename, Replace, and Delete actions.

## Non-negotiables

1. **Journal-only finance** — no DB tables for transactions, accounts, balances, or journals. `journal_files` stores only metadata (id, user_id, name, encrypted_path, timestamps).
2. **Atomic writes** — per-journal flock -> temp plaintext (0600) -> `hledger check` -> encrypt -> atomic rename -> cleanup in `finally`.
3. **hledger validation** — if `hledger check` fails, stderr is returned verbatim and the journal is NOT committed.
4. **Include ban on uploads** — `preg_match('/^include\s+/m', $content)` rejects any uploaded file containing column-0 `include` directives to prevent hledger from reading arbitrary files on the server. Indented `include` (e.g. inside postings) and commented `include` (lines starting with `;` or `#`) are treated as plain text and are not blocked.
5. **Content normalization** — all writes strip UTF-8 BOM and normalize line endings to LF (via `JournalService::normalizePlaintext()`). This ensures consistent hashing and prevents CRLF/BOM-related edge cases across editor saves, imports, replacements, and account operations.
6. **Authorization** — `JournalFilePolicy` enforced via `$this->authorize()` on every controller action.
7. **No shell interpolation** — all `Process` calls use args arrays with `LANG=C.UTF-8` and `LC_ALL=C.UTF-8`, 30s timeout.
8. **Path traversal prevention** — string-level guards plus realpath containment under `storage/app/private/journals`.

## Key routes

| Method | URI | Name | Controller |
|--------|-----|------|------------|
| GET | `/journals` | `journals.index` | `index` |
| POST | `/journals` | `journals.store` | `store` |
| GET | `/journals/{journal}` | `journals.show` | `show` |
| PUT | `/journals/{journal}` | `journals.update` | `update` |
| DELETE | `/journals/{journal}` | `journals.destroy` | `destroy` |
| PATCH | `/journals/{journal}/name` | `journals.rename` | `rename` |
| GET | `/journals/{journal}/accounts` | `journals.accounts` | `accounts` |
| POST | `/journals/{journal}/accounts` | `journals.accounts.store` | `storeAccount` |
| POST | `/journals/{journal}/accounts/rename` | `journals.accounts.rename` | `renameAccount` |
| POST | `/journals/import` | `journals.import` | `importStore` |
| POST | `/journals/{journal}/import/replace` | `journals.import.replace` | `importReplace` |
| GET | `/journals/{journal}/download` | `journals.download` | `download` |
| GET | `/journals/{journal}/balancesheet` | `journals.balancesheet` | `balanceSheet` |
| GET | `/journals/{journal}/profitloss` | `journals.profitloss` | `profitLoss` |

All journal routes are inside the `auth` + `verified` middleware group.

## Key services and responsibilities

### `JournalService` (`app/Services/JournalService.php`)

Owns the encrypted journal lifecycle: read, write, delete, and all operations that modify journal content.

- `read()` / `write()` / `delete()` — decrypt, validate+encrypt+atomic-commit, remove. `write()` accepts an optional `baseHash` for optimistic concurrency (returns conflict without writing if stale). `normalizePlaintext()` is applied in `commitWrite()` before hashing/validation/encryption.
- `getBalances()` / `getBalanceSheet()` / `getProfitAndLoss()` / `getAccounts()` — decrypt to temp, delegate to HledgerService, clean up.
- `addAccountDirective()` — atomic read-modify-write under flock.
- `renameAccount()` / `previewRenameAccount()` — subtree prefix rewrite with collision detection.

### `HledgerService` (`app/Services/HledgerService.php`)

Executes hledger CLI commands and parses output. Never touches encrypted files directly.

- `validate()` — `hledger -f <path> check`.
- `getBalances()` — `hledger -f <path> balance -O json` (CSV fallback).
- `getBalanceSheet()` — `hledger -f <path> balancesheetequity -O json` (CSV fallback).
- `getProfitAndLoss()` — `hledger -f <path> incomestatement -O json` (CSV fallback).
- `getAccounts()` — `hledger -f <path> accounts`.
- Shared parsing/normalization engine for compound reports (JSON-first, CSV fallback).

### Support utilities

- `AccountSanitiser` (`app/Support/AccountSanitiser.php`) — account name validation and sanitization. Identical rules in JS (`accountSanitiser.js`).
- `JournalDefaults` (`app/Support/JournalDefaults.php`) — default content for new journals (commodity, D-format).
- `StoreAccountRequest` (`app/Http/Requests/StoreAccountRequest.php`) — form request for account creation validation.

## Test coverage

59 automated tests (171 assertions) covering: download (200, content, forbidden, unauth), editor save (valid, invalid, no-overwrite, without base_hash, invalid base_hash length), optimistic concurrency (stale hash 409, correct hash success), account rename (subtree, same-name, collision, preview, forbidden), import (valid, invalid, include rejected, commented include allowed, extension, mixed-case extension, duplicate, unauth, BOM strip, CRLF normalization), replace (valid, no-confirm, wrong-confirm, include, forbidden, unauth, invalid-no-overwrite), auth flows, and profile management.

```bash
php artisan test
```
