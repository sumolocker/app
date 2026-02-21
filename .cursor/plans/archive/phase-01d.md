# Phase 1d: Import Journal Upload (Safe + Non-Opinionated) — COMPLETED

> Status: **Completed**. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md) for the full summary.

Implement a complete **Import Journal** upload feature that is safe and matches SumoLocker rules.

## Non-Negotiables

- Financial truth stays **only** in encrypted `*.journal` files on disk (no financial data in SQLite).
- Use existing **locked atomic write** flow + **hledger validation**. Show `stderr` verbatim. **No commit on failure**.
- Never serve `.enc` files directly. All access must be authorized via `JournalFilePolicy`.

## UX Requirements

- Add an **Import** button on the **Journals Index** page.
- Uploading should **create a new journal** (recommended) rather than overwriting an existing one.
    - User provides a **name** for the new journal and chooses a **file**.
- On success, redirect to the **editor** for the newly created journal.

## Security and Validation

- Accept only plaintext journal files: `.journal`, `.txt` (optional `.ledger`).
- Max size: **5 MB**.
- Read uploaded file as **UTF-8 text**.
- Reject files containing `include` directives (Phase 1 security):
    - If any **non-comment** line starts with `include` (case-insensitive), fail with a clear error message.
- Validate with hledger:
    - Run `hledger -f <tmp> check` (same locale env and args-array Process safety).
- If validation fails:
    - Return `stderr` verbatim and **do not save anything**.

## Backend Implementation

### 1) Routes (auth middleware)

- `GET  /journals/import` → `JournalController@importForm` (or reuse an Index modal)
- `POST /journals/import` → `JournalController@importStore`

### 2) Controller

- `authorize('create', JournalFile::class)`
- Validate request:
    - `name`: `required|string|max:255|unique per user` (same rule as store/rename)
    - `file`: `required|file|max:5120` (KB) and `mimes:txt,journal,ledger` (or custom extension validation)
- Create a new `JournalFile` row (`uuid`, `user_id`, `name`, `encrypted_path`).
- Read uploaded file into a string (do not persist the raw upload).
- Run the **include directive** rejection scan.
- Call `JournalService->write($journal, $plainText)` and check result:
    - If write fails: delete the DB record and return with error.
- Redirect to `journals.show`.

### 3) Services

- Reuse `JournalService::write()` so the normal lock/temp/hledger/encrypt/rename flow applies.
- Do not add any finance tables/models/migrations.

## Frontend Implementation

- On Journals Index page, add an **Import** button.
- Modal fields:
    - Journal name (text input)
    - File upload (`accept=".journal,.txt,.ledger"`)
- Submit as `multipart/form-data` via Inertia `router.post`.
- Display errors nicely:
    - Laravel validation errors
    - hledger `stderr` verbatim

## Deliverables

- Working import flow end-to-end.

### Smoke Tests

1. Upload valid journal → new journal created, opens, balances load.
2. Upload invalid journal → `stderr` shown, no journal created.
3. Upload file with `include` directive → rejected with clear message.
4. Upload file > 5MB → rejected.
