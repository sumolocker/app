Implement “Create Transaction” (Phase 2.2) with existing-accounts-only enforcement. No behavior regressions, keep public APIs stable, all tests passing.

Backend (Laravel):

1. Add route + controller:

- POST journals/{journalFile}/transactions -> JournalController@storeTransaction
- Validate request:
    - date required, format Y-m-d
    - description optional string (max 255)
    - postings required array, min 2
    - postings.\*.account required string
    - postings.\*.amount required string (numeric-ish; parse in service)
    - commodity optional string (default "" or "GBP" - choose consistent default)
      Return JSON { ok:true } on success; on failure return JSON { ok:false, message, errors } or 422.

2. JournalService:

- Add public method appendTransaction(JournalFile $journalFile, array $tx): array
- Must run under withJournalLock().
- Read plaintext.
- Fetch existing accounts via withTempFileFromString($plainText, fn($p)=>$this->hledger->getAccounts($p)).
- Reject if any posting account not in existing list (return ok:false + message).
- Parse amounts as floats; require abs(sum) < 0.005 (balanced).
- Build hledger transaction text using a pure helper: JournalTextTransformer::renderTransaction($tx).
- Append to plaintext with a blank line separation.
- Commit via commitWrite() (hledger validate + encrypt + atomic rename).
- Return { ok:true } or { ok:false, stderr }.

3. JournalTextTransformer:

- Add static renderTransaction(array $tx): string (pure string formatting)
  Format:
  YYYY-MM-DD <description>
  <account><2+ spaces><amount string with commodity>
  Use consistent spacing (at least two spaces between account and amount).
  Amount string: for now, render as "<commodity> <number>" if commodity is left-side OR "<number> <commodity>" if right-side is preferred. If style not known, default to existing app convention.
  Keep Phase 2.2 simple: one commodity per transaction.

Frontend (Inertia/React): 4) Show page:

- Include accounts list in props (from JournalService->getAccounts()) so UI can restrict to known accounts.
- Add button “+ Transaction” that opens NewTransactionModal.

5. NewTransactionModal component:

- Inputs: date, description, postings list (account select from accounts prop + amount input)
- Add/remove posting rows (min 2).
- Client-side checks: all accounts exist, amounts parseable, balanced sum ~0.
- Submit via window.axios.post(...) to the new endpoint.
- On success: close modal + router.reload({ only: ['balances','contentHash','content','flash'] }) (or appropriate props).
- On error: show message.

Tests: 6) Add feature tests:

- test_append_transaction_success
- test_append_transaction_rejects_unknown_account
- test_append_transaction_rejects_unbalanced
  Ensure journal content is unchanged on failures.

Constraints:

- No changes to existing endpoints behavior.
- All tests must pass.
- Keep code style consistent with existing services and axios usage.
