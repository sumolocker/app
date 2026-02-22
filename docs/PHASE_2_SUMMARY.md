# Phase 2 Summary — Reports, Transactions & Hardening

Phase 2 (sub-phases 2.1 and 2.2 plus a full audit pass) added date-filtered reports, in-app transaction creation, and a sweep of security and correctness hardenings. All Phase 1 invariants remain intact.

## What Phase 2 delivered

### 2.1 — Date Filtering

- **Balance Sheet "As of"** — optional date picker filters the balance sheet to a point in time. The `as_of` date is inclusive: a transaction dated on the `as_of` date is included. Implemented via `hledger balancesheetequity --end <as_of + 1 day>`.
- **Profit & Loss "From / To"** — optional date range filters income and expenses. Both dates are inclusive. Implemented via `hledger incomestatement --begin <from> --end <to + 1 day>`.
- **Retained earnings scope** — the synthetic `equity:retained-earnings` injection in the Balance Sheet uses the same date boundary as the BS report, so the check line stays near zero when filtered.
- **Invalid date handling** — impossible dates (e.g. `2026-02-31`) are validated server-side via `Carbon::createFromFormat` round-trip. Invalid dates are silently ignored and a `dateWarning` prop is returned. The frontend displays an amber `WarningPill` banner: "Invalid date ignored. Showing unfiltered results."
- **Client-side date guard** — `useDateInputGuard` hook detects when native `<input type="date">` silently clears a typed impossible date, and shows a warning. A `Clear` button forces a DOM reset via key-prop cycling.
- **P&L range validation** — if `from > to`, the Apply button is disabled and an inline warning is shown.

### 2.2 — Create Transaction

- **"+ Transaction" button** on the Editor page opens a modal for creating new transactions.
- **Two-step account picker** — posting rows have a "Type" dropdown (assets, liabilities, equity, income, expenses) that filters the "Account" dropdown to matching accounts.
- **Commodity-aware formatting** — the `D` directive in the journal is parsed for commodity symbol, side (left/right), and spacing. Rendered amounts respect this style (e.g. `GBP 1,500.00` vs `£1,500.00`).
- **Unsaved-changes guard** — if the editor has unsaved changes, clicking "+ Transaction" shows a warning modal before proceeding.
- **Server-side enforcement** — unknown accounts are rejected before hledger runs; unbalanced transactions are rejected by hledger. No invalid data is ever committed.
- **Editor sync** — after a successful transaction, `router.reload()` refreshes the editor content, balances, and accounts list. A `syncing` ref prevents the programmatic update from marking the editor as dirty.

### Audit & Hardening

- **Locked delete** — `JournalService::delete()` now acquires the per-journal flock before removing files and the DB record, preventing race conditions with concurrent writes.
- **`!include` rejection** — import/replace now rejects both `include` and the deprecated `!include` directive at column 0.
- **Stderr path scrubbing** — `HledgerService::sanitizeStderr()` strips absolute server file paths from hledger error output before it reaches the user.
- **`$hidden` on JournalFile** — `encrypted_path` and `content_hash` are hidden from default model serialization.
- **`balanceOk` in update response** — the editor save response now includes `balanceOk` so the frontend distinguishes hledger warnings (non-fatal stderr) from actual balance fetch failures.
- **`authorize('viewAny')` on index** — defense-in-depth; data was already user-scoped but the policy hook was missing.
- **Modal reload order** — `NewTransactionModal` and `NewAccountModal` now call `router.reload()` before `onClose()` so the reload fires before the component unmounts.

## Feature inventory

| Feature | Page | Notes |
|---------|------|-------|
| Journal CRUD | Index | Create, rename (inline), delete (confirm), three-dot menu. |
| Dual-pane editor | Editor | CodeMirror 6 with hledger highlighting; live trial-balance panel. |
| Optimistic concurrency | Editor | `base_hash` conflict detection; 409 + conflict modal (Copy / Reload). |
| Create transaction | Editor | Modal with date, description, multi-posting rows. |
| Balance Sheet | BS tab | Assets / Liabilities / Equity sections. Synthetic retained-earnings row. "Equity" headline. Check line shows "Balanced" or out-of-balance value. |
| Balance Sheet date filter | BS tab | "As of" date picker with Apply / Clear. |
| Profit & Loss | P&L tab | Income / Expenses sections. Net total. |
| P&L date filter | P&L tab | "From" / "To" date pickers with range validation. |
| Accounts | Accounts tab | Flat list grouped by prefix. New Account modal. Rename with subtree rewrite + live preview. |
| Import new journal | Index (modal) | Upload `.journal`/`.txt`/`.ledger`. UTF-8 + `include`/`!include` check. |
| Replace journal | Index (menu) | Upload to overwrite. Requires typing `REPLACE`. Flash on success. |
| Download | Index (menu) | Plaintext export with no-cache headers. |
| Theme toggle | Nav bar | Light/dark mode via Tailwind `darkMode: 'class'`. Persisted in `localStorage`. |

## Non-negotiables

1. **Journal-only finance** — no DB tables for transactions, accounts, balances. `journal_files` stores only metadata.
2. **Atomic writes** — per-journal flock → temp plaintext (0600) → `hledger check` → encrypt → atomic `rename()` → cleanup in `finally`.
3. **hledger is the validator** — if `hledger check` fails, stderr is returned (with server paths scrubbed) and no commit happens.
4. **Include ban on uploads** — regex `/^!?include\s+/m` rejects column-0 `include` and `!include` directives. Commented and indented `include` are allowed.
5. **Content normalization** — all writes strip UTF-8 BOM and normalize CRLF → LF.
6. **Authorization** — `JournalFilePolicy` enforced via `$this->authorize()` on every controller action.
7. **No shell interpolation** — all `Process` calls use args arrays with `LANG=C.UTF-8`, `LC_ALL=C.UTF-8`, 30s timeout.
8. **Path traversal prevention** — string-level guards + `realpath` containment under `storage/app/private/journals`.

## Routes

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
| POST | `/journals/{journal}/transactions` | `journals.transactions.store` | `storeTransaction` |
| POST | `/journals/import` | `journals.import` | `importStore` |
| POST | `/journals/{journal}/import/replace` | `journals.import.replace` | `importReplace` |
| GET | `/journals/{journal}/download` | `journals.download` | `download` |
| GET | `/journals/{journal}/balancesheet` | `journals.balancesheet` | `balanceSheet` |
| GET | `/journals/{journal}/profitloss` | `journals.profitloss` | `profitLoss` |

All journal routes sit inside the `auth` + `verified` middleware group.

## Security hardenings (Phase 2 audit)

| Hardening | Detail |
|-----------|--------|
| Locked delete | `delete()` acquires flock to prevent orphaned files on concurrent write+delete. |
| `!include` block | Import/replace regex catches both `include` and deprecated `!include`. |
| Stderr scrubbing | `HledgerService::sanitizeStderr()` strips absolute server paths from error output. |
| Model `$hidden` | `encrypted_path` and `content_hash` excluded from default JournalFile serialization. |
| `balanceOk` signal | Update response distinguishes balance-fetch failure from non-fatal hledger warnings. |
| `viewAny` gate | `index()` now calls `authorize('viewAny')` for consistency with all other actions. |

## UX notes

- **Conflict modal** — not dismissible via Escape or backdrop click. User must choose "Copy my changes" or "Reload latest".
- **Unsaved-changes guard** — "+ Transaction" checks the `dirty` flag. If dirty, a warning modal explains that reloading will overwrite unsaved edits.
- **Date warnings** — amber `WarningPill` for invalid dates and range violations. `useDateInputGuard` hook handles browser-cleared impossible dates.
- **Three-dot menu** — per-journal dropdown on index: Download, Rename, Replace, Delete.
- **Inline rename** — on index page; auto-focuses input, Enter saves, Escape cancels.
- **Flash banners** — green success banner after Replace; red error banner for save/validation failures.

## Test status

```
86 tests, 256 assertions — all passing.
```

```bash
php artisan test
```
