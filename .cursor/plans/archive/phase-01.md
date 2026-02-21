# Phase 1: The Raw Ledger Bridge — COMPLETED

> Status: **Completed**. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md) for the full summary.

## 1. The Core Goal

Ship a **non-opinionated professional ledger**.

- **The Interface:** A dual-pane React app
  - **Left:** Balances (Buckets)
  - **Right:** Text Editor
- **The Engine:** `hledger` (CLI)
- **The Storage:** Encrypted `.journal` files
  - **No SQL for financial data**
- **User model:** Each user owns **multiple journals**.

---

## 2. Non-Negotiable Rules (For Cursor)

- **Strictly No Financial Tables**  
  Do not create DB models/migrations/tables for **Transactions**, **Accounts**, or **Balances** (or equivalents).

- **hledger as Validator**  
  If `hledger` returns a non-zero exit code (e.g., an unbalanced entry), catch **stderr** and display it **verbatim** to the user.  
  **Do not commit/save the journal.**

- **Locked, Atomic Writes**
  Acquire a file lock for the journal during write → validate → commit.
  Write plaintext only to a temp file, validate with `hledger`, then commit by atomically replacing the encrypted master.
  Always delete temp files in a cleanup step.

- **No Opinionated UI**  
  The user types account names.  
  Do not provide a fixed dropdown of categories.

---

## 3. Updated Technical Architecture

### A. Data (SQLite)

Store only metadata and auth:

- `users` — standard Laravel auth
- `journal_files` — `uuid`, `user_id`, `name`, `encrypted_path`, timestamps  
  (Optional non-financial metadata: `content_hash`, `last_validated_at`, `last_validation_exit_code`)

Filesystem layout:

- `storage/app/journals/{user_uuid}/{journal_uuid}.journal.enc`

Authorization:

- A user can only access journal files where `journal_files.user_id == auth()->id()`.

---

### B. The Ledger Service (`JournalService.php`)

Responsible for the “Safe Bridge” between encrypted storage and `hledger`.

- `read($journalFile)`  
  Decrypts the encrypted journal into a plaintext string for the React editor.

- `write($journalFile, $plainText)`
  - Receives plaintext from the UI
  - Creates a temporary unencrypted file in `storage/app/tmp/`
  - Calls `HledgerService->validate($tmpPath)`
  - If valid: encrypts and atomically commits to `encrypted_path`
  - If invalid: do not commit; return stderr
  - Always: deletes the temp file (finally/cleanup)

- `delete($journalFile)`  
  Deletes the encrypted file and removes its metadata record.

---

### C. The hledger Service (`HledgerService.php`)

- `validate($path)`  
  Runs: `hledger -f $path check`  
  Returns `{ ok: bool, stderr: string, exitCode: int }`.

- `getBalances($path)`  
  Runs: `hledger -f $path balance --output-format=json`  
  Returns decoded JSON for the UI.
