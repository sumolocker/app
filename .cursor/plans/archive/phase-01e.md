# Phase 1e: Import + Replace (Safe) + Cleaner Journals UI — COMPLETED

> Status: **Completed**. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md) for the full summary.

## Goals

1. **Import New**: Upload a plaintext journal file and create a **new** journal (no overwrite).
2. **Replace**: Upload a plaintext journal file and **overwrite an existing** journal’s contents, with strong safeguards.
3. **UI cleanup**: Reduce clutter on the Journals Index by moving row actions into a **⋯ menu**.

---

## Non-Negotiables

- Financial truth lives **only** in encrypted `*.journal` files on disk (no financial data in SQLite).
- All writes must use the existing **locked atomic write flow** + **hledger validation**:
    - lock → temp plaintext (0600) → `hledger check` → encrypt → atomic rename → cleanup
    - on hledger failure: return `stderr` verbatim; **no commit**
- Never serve `.enc` files directly.
- All routes must enforce authorization via `JournalFilePolicy` (`create`, `view`, `update`, `delete`).

---

## Shared Security & Validation Rules (Import + Replace)

### Allowed uploads

- Plaintext only: `.journal`, `.txt`, `.ledger`
- Max size: **5 MB** (`max:5120` KB)

### Encoding

- Read uploaded file bytes and validate UTF-8.
- If not valid UTF-8: reject with a clear message.

### Include directive ban (Phase 1 safety)

- Reject if the file contains an include directive at column 0:
    - `preg_match('/^include\s+/m', $content)` → reject
- Rationale: prevent hledger from reading arbitrary files on disk.

### hledger validation

- Validate content via `hledger -f <tmp> check` (args array, locale env, timeout).
- If non-zero exit: return `stderr` verbatim; **no save**.

---

## Feature 1: Import New (Create a New Journal)

### Route

- `POST /journals/import` → `JournalController@importStore`
- Name: `journals.import`
- Inside existing `auth` middleware group.

### Controller: `importStore(Request $request)`

1. `$this->authorize('create', JournalFile::class)`
2. Validate:
    - `name`: `required|string|max:255|unique per user` (same rule as store/rename)
    - `file`: `required|file|max:5120` + custom extension validation
3. Read file contents (UTF-8 string). Reject invalid UTF-8.
4. Reject include directives (`/^include\s+/m`).
5. Create `JournalFile` row (uuid, user_id, name, encrypted_path).
6. Call `JournalService->write($journal, $content)`.
    - If write fails: delete DB row; return `422 { ok:false, stderr }`
7. Return JSON success:
    - `{ ok:true, journalId, redirect: route('journals.show', $journal) }`

### Frontend

- Index page has an **Import New** button (opens modal).
- `ImportJournalModal.jsx`:
    - Fields: name + file picker (accept `.journal,.txt,.ledger`)
    - Auto-fill name from filename (optional)
    - Submit via `window.axios.post()` with `FormData`
    - On error: keep modal open and show validation + `stderr` inline
    - On success: `router.visit(data.redirect)` (or `window.location = data.redirect`)

---

## Feature 2: Replace (Overwrite Existing Journal Safely)

### UX requirements (strong safeguards)

- Replace is only available **per journal row** (not global).
- Replace modal must include:
    - file picker
    - confirmation input: user must type **REPLACE** to enable submission
    - warning text: “This overwrites the contents of this journal. This cannot be undone.”

### Route

- `POST /journals/{journal}/import/replace` → `JournalController@importReplace`
- Name: `journals.import.replace`
- Inside `auth` middleware group.

### Controller: `importReplace(Request $request, JournalFile $journal)`

1. `$this->authorize('update', $journal)`
2. Validate:
    - `file`: `required|file|max:5120` + custom extension validation
    - `confirm`: required and must equal `REPLACE`
3. Read file contents (UTF-8 string). Reject invalid UTF-8.
4. Reject include directives (`/^include\s+/m`).
5. Call `JournalService->write($journal, $content)` (overwrite contents).
    - If write fails: return `422 { ok:false, stderr }`
6. Return JSON success:
    - `{ ok:true, journalId: $journal->id }`
7. Frontend behavior on success:
    - close modal
    - refresh list or redirect to editor

### No DB changes

- Replace must not create a new DB row.
- It replaces the encrypted journal file contents via the existing write flow.

---

## Feature 3: Journals Index UI Cleanup (⋯ Menu)

### Current page

`resources/js/Pages/Ledger/Index.jsx`

### Desired UI

- Keep journal name as primary click target (opens editor).
- Add a per-row **⋯ menu** (use existing Dropdown component) to reduce clutter.
- Menu items:
    - Download
    - Replace (danger-ish, opens Replace modal)
    - Rename
    - Delete

### Implementation notes

- Use the existing Dropdown component for consistent styling.
- Replace/Delete should have destructive styling (red text), but confirmation happens in modals.

---

## File Extension Validation (Laravel)

Laravel `mimes:` is MIME-based and won’t reliably recognize `.journal`/`.ledger`. Use a custom rule:

```php
function ($attribute, $value, $fail) {
  $ext = strtolower($value->getClientOriginalExtension());
  if (! in_array($ext, ['journal', 'txt', 'ledger'], true)) {
    $fail('File must be a .journal, .txt, or .ledger file.');
  }
}
```
