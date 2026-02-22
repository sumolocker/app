# Changelog

All notable changes to SumoLocker are documented in this file.
Format follows [Keep a Changelog](https://keepachangelog.com/). Versioning is SemVer pre-1.0.

## [v0.2.1] — 2026-02-19

### Security

- **Locked delete** — `JournalService::delete()` acquires per-journal flock before removing files, preventing race condition with concurrent writes that could orphan encrypted files.
- **`!include` rejection** — import/replace regex now catches deprecated `!include` directive in addition to `include`.
- **Stderr path scrubbing** — `HledgerService::sanitizeStderr()` strips absolute server file paths from hledger error messages before they reach the user.
- **Model `$hidden`** — `encrypted_path` and `content_hash` excluded from default `JournalFile` serialization.
- **`viewAny` authorization** — `index()` now calls `authorize('viewAny')` for consistency.

### Fixed

- **Balance error banner false positive** — update response includes `balanceOk` flag; editor only shows error banner when balance fetch actually fails, not on non-fatal hledger warnings.
- **Modal reload order** — `NewTransactionModal` and `NewAccountModal` call `router.reload()` before `onClose()` so reload fires before component unmounts.

### Added

- Auth enforcement tests for `destroy`, `update`, `storeTransaction` (403 + unauthenticated).
- Test for `!include` directive rejection on import.
- Test proving stderr does not contain absolute server paths.
- Test asserting `balanceOk` is present in update response.
- Test confirming delete removes encrypted file and DB record.

## [v0.2.0] — 2026-02-19

### Added

- **Create Transaction** — "+ Transaction" button on Editor page. Modal with date, description, and dynamic posting rows. Two-step account picker (type prefix → filtered account list). Commodity-aware amount formatting via `D` directive parsing. Server-side validation against existing accounts; hledger rejects unbalanced transactions.
- **Unsaved-changes guard** — warning modal when opening transaction creator with dirty editor state.
- **Editor sync** — editor content, balances, and accounts refresh automatically after transaction creation via `router.reload()`.

## [v0.1.0] — 2026-02-18

### Added

- **Date filtering — Balance Sheet** — "As of" date picker (inclusive). Backend converts to exclusive `--end` for hledger. Retained-earnings injection uses same scope.
- **Date filtering — Profit & Loss** — "From" / "To" date pickers (both inclusive). Range validation disables Apply when from > to.
- **Invalid date handling** — server-side Carbon round-trip validation with `dateWarning` prop. Client-side `useDateInputGuard` hook and `WarningPill` component.

## [v0.0.1] — 2026-02-17

### Added

- Phase 1 complete: Journal CRUD, dual-pane editor with CodeMirror 6, Balance Sheet (with retained-earnings injection), Profit & Loss, Accounts (create/rename with subtree rewrite), Import, Replace, Download, optimistic concurrency with conflict modal, dark/light theme toggle, Catppuccin syntax highlighting.
- Encrypted journal file storage with locked atomic writes.
- hledger CLI validation on all writes.
- `JournalFilePolicy` authorization on all routes.
- Path traversal prevention, include directive ban, content normalization (BOM strip, CRLF→LF).
