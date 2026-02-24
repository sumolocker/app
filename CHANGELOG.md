# Changelog

## v1.0.0-rc.2 -- 2026-02-24

Second release candidate focused on transaction UX hardening and journal maintenance tooling.

### Added

- **Normalise Accounts tool.** New Editor `Tools` action rewrites account directives and posting account names to canonical lowercase-dash format.
- **Normalization summary UX.** After normalize, editor shows success/error flash and expandable summary with replacements, collisions, renames, and skipped lines.
- **Conservative collision handling.** Directive collisions are reported and skipped (non-destructive) while safe posting rewrites continue.
- **Server-side transaction pagination.** Transactions list now paginates with stable ordering and persistent query-string filters.
- **Account-type transaction filtering.** Account type filter is now applied server-side before pagination for accurate totals and link behavior.

### Fixed

- **Normalize posting coverage.** Posting normalization now handles additional posting-line formats (including lines without an amount tail) instead of only the first matching line.
- **Flash state updates in editor.** Normalize success/failure and summary now reliably appear after Inertia redirect.

### Testing

- Added feature tests for normalize rewrites, collision reporting, idempotency, auth checks, and posting lines without amount tails.
- Existing pagination and account-type transaction tests remain green.

## v1.0.0-rc.1 -- 2026-02-19

First release candidate. All core bookkeeping functionality is implemented, tested, and security-audited.

### Features

- **Encrypted journal storage.** All journal content encrypted at rest with AES-256-CBC via Laravel APP_KEY. Plaintext only exists in short-lived temp files during hledger validation.
- **Dual-pane editor.** CodeMirror 6 with custom hledger syntax highlighting (dates, accounts, amounts, comments). Live account balances in the left pane.
- **Balance Sheet and Income Statement.** Date-filtered reports via hledger. Balance Sheet includes synthetic Retained Earnings row from the income statement.
- **Transaction CRUD.** Create, edit, and delete transactions via structured modal forms. Server determines commodity formatting from the journal's `D` directive.
- **tx-id tracking.** New transactions get a `; tx-id: <uuid>` comment line. Edit and delete operations target transactions by tx-id. Backfill tool adds tx-id to legacy transactions.
- **Account management.** Add new account directives. Rename account leaf segments across the journal (directives + all postings).
- **Import/export.** Import `.journal` files (with `include` directive blocking). Replace existing journal content. Download decrypted journal as `.journal` file.
- **Optimistic concurrency.** Editor tracks content hash; concurrent edits trigger a visible "changed elsewhere" banner with Copy/Reload options. Server returns 409 on hash mismatch.
- **Multi-journal support.** Each user can own multiple independent journal files. Create, rename, delete journals.
- **Orphan cleanup command.** `php artisan journals:cleanup-orphans` finds and optionally removes encrypted files with no matching DB record, and fixes file permissions.

### Security

- Locked atomic writes: per-journal `flock` -> temp file (0600) -> hledger validate -> encrypt -> atomic `rename()` -> cleanup in `finally`
- Path traversal protection: `assertPathSafe()` with string guards + `realpath` containment
- hledger invoked via Symfony Process array args (no shell interpolation), LOCALE_ENV pinned, 30s timeout, stderr sanitized
- All routes protected by auth middleware + ownership policies
- Encrypted files 0600, directories 0700, enforced by code and filesystem config
- `include`/`!include` directives blocked in imports
- Sensitive model fields (`encrypted_path`, `content_hash`) hidden from serialization
- No `dangerouslySetInnerHTML` in any frontend component

### Testing

- 107 tests, 333 assertions
- Test storage isolated to `storage/framework/testing-private/` with runtime assertion and full tearDown cleanup
- Regression tests for file permissions (0600 encrypted files, 0700 directories, no orphaned temp files)
- Coverage: CRUD operations, concurrency conflicts, path traversal rejection, authorization enforcement, hledger error handling, import validation, account rename collision detection, backfill idempotency
