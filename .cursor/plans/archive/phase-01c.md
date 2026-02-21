# Phase 1c — COMPLETED

> Status: **Completed**. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md) for the full summary.

Implement Phase 1c: Account Creation (prefix-enforced, non-opinionated) for SumoLocker.

Context

- Reports (Balance Sheet + Profit/Loss + editor sidebar) already work and rely on these required prefixes:
  assets:, liabilities:, equity:, income:, expenses:
- Phase 1c must ensure all new accounts follow these prefixes so reporting remains reliable.
- Accounts must NOT be stored in SQL. Accounts live only in the journal text.

NON-NEGOTIABLE RULES

- Financial truth lives ONLY in encrypted .journal files on disk. No financial data in SQLite.
- Do NOT create DB tables/models/migrations for accounts/transactions/entries/balances/journals.
- Controllers remain thin and call JournalService only (no hledger calls in controllers).
- Use existing locked atomic write flow unchanged: per-journal lock → temp plaintext (0600) → hledger check → encrypt + atomic rename → finally cleanup. If hledger fails, return stderr verbatim; do not commit.
- Path safety + args-array Process safety + UTF-8 env (LANG/LC_ALL=C.UTF-8) remain enforced.

ACCOUNT NAMING RULES (STRICT)

- All accounts MUST start with exactly one of: assets, liabilities, equity, income, expenses.
- Allowed characters in the _suffix/path_ are ONLY: lowercase letters, numbers, colon, hyphen.
  Allowed set: [a-z0-9:-] (NO underscores).
- Final full account name must match:
  ^(assets|liabilities|equity|income|expenses):[a-z0-9-]+(:[a-z0-9-]+)\*$

SANITISATION (MUST MATCH FRONTEND + BACKEND)
Given user input `path`:

- lowercase
- trim
- replace any whitespace runs with a single hyphen "-"
- remove any character not in [a-z0-9:-]
- collapse multiple ":" into a single ":"
- remove leading/trailing ":"
- reject if empty after sanitising

FEATURES TO BUILD

1. Accounts page (per journal)

- Route: GET /journals/{journal}/accounts
- Controller action: accounts(JournalFile $journal) (authorize view)
- JournalService method: getAccounts(JournalFile $jf): array
    - decrypt to temp plaintext (0600), run hledger accounts command, delete temp in finally
    - preferred command: `hledger -f <tmp> accounts --tree`
    - parse output defensively (JSON-first if supported, CSV/text fallback if needed)
    - return a simple tree/list shape suitable for UI, e.g.:
      { ok: bool, accounts: string[] | treeNodes, stderr: string }
- UI: resources/js/Pages/Ledger/Accounts.jsx
    - show JournalTabs (Editor | Balance Sheet | Profit & Loss | Accounts)
    - display account tree/list grouped naturally by prefixes
    - "New Account" button

2. Create account (per journal)

- Route: POST /journals/{journal}/accounts
- Controller action: storeAccount(Request $request, JournalFile $journal) (authorize update)
- Request payload:
    - type: one of [assets, liabilities, equity, income, expenses]
    - path: string (e.g., "bank:monzo" or "repairs-maintenance:flat")
- Backend validates + sanitizes per rules above.
- Construct fullName = "{type}:{sanitizedPath}" and validate against the strict regex.

3. Write into journal (no DB accounts)

- Implement in JournalService (not controller): addAccountDirective(JournalFile $jf, string $fullName): array
    - Reads current journal plaintext
    - Ensures an "; Accounts" section exists near the top (create if missing)
    - Inserts a new line: `account {fullName}` under that section
    - Do not insert duplicates (if exact line already exists, return ok:true with a message)
    - Commit via existing JournalService::write() so hledger validates + atomic write rules apply
    - On hledger failure: return ok:false with stderr verbatim; do not commit

4. UI: New Account modal (non-opinionated)

- Dropdown for Type (Assets/Liabilities/Equity/Income/Expenses)
- Text input for Path
- Helper text only (no templates): “Tip: use ':' for sub-accounts (e.g., repairs-maintenance:flat).”
- On submit: POST to /journals/{journal}/accounts
- On success: refresh account list (and optionally refresh balances in editor view later; not required)

DO NOT IMPLEMENT (out of scope)

- No account renaming across journal history
- No account deletion (beyond removing directive manually in editor)
- No predefined subcategories/templates
- No new DB tables

DELIVERABLES

- Routes + controller methods + JournalService methods
- Accounts.jsx page + NewAccountModal component
- Consistent sanitiser implementation in both JS and PHP
- Manual tests:
    1. Create account: assets + "bank:monzo" → adds `account assets:bank:monzo`
    2. Bad characters/underscores rejected or removed; final name must match regex
    3. Duplicate account not re-added
    4. hledger validation errors shown verbatim; journal not committed on failure
    5. Balance Sheet/P&L still classify accounts correctly by prefix
