# Phase 1b — COMPLETED

> Status: **Completed**. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md) for the full summary.

Implement proper Balance Sheet and Profit & Loss views for SumoLocker (hledger v1.50.3). Keep scope tight and preserve our Phase 1 structure + data integrity.

NON-NEGOTIABLE RULES

- Financial truth lives ONLY in encrypted .journal files on disk. No financial data in SQLite.
- Never create DB tables/models/migrations/resources for transactions, entries, postings/splits, accounts(chart), balances, journals, or equivalents.
- JournalFile model/table is allowed as METADATA ONLY (uuid, user_id, name, encrypted_path, timestamps, optional content_hash/validation metadata). No amounts or journal contents in DB.
- Controllers stay thin and call JournalService only (no hledger logic in controllers).
- Locked atomic writes remain unchanged: per-journal lock → temp plaintext (0600) → hledger check → if valid encrypt + atomic rename/replace master → finally delete temp + release lock. If hledger fails: show stderr verbatim; DO NOT commit.
- All hledger calls use args array (no shell interpolation) and set UTF-8 env (LANG/LC_ALL=C.UTF-8).
- Path safety (resolved-path containment under storage/app/journals) and JournalFilePolicy remain enforced.

GOAL
Add two separate views per journal:

1. Balance Sheet (full: Assets, Liabilities, Equity)
2. Profit & Loss (Income, Expenses)

ROUTES / NAV

- Add GET /journals/{journal}/balancesheet
- Add GET /journals/{journal}/profitloss
- Add simple tabs/links for a journal: Editor | Balance Sheet | Profit & Loss

HLedger COMMANDS (v1.50.3)

- Balance Sheet: `hledger -f <tmp> balancesheet`
- Profit & Loss: `hledger -f <tmp> incomestatement`

PARSING / NORMALIZATION (one internal engine)

- Prefer JSON output first: add `-O json`
- If JSON is unavailable/invalid/unexpected shape, fall back to CSV: `-O csv`
- Regardless of input (JSON/CSV), normalize to ONE stable row shape for the UI:
  [{ account: string, amount: string, amountValue: number, commodity: string, depth?: number }]
- If both JSON and CSV parsing fail, return ok:false with stderr verbatim and render safely.

SERVICES
A) HledgerService
Implement:

- getBalanceSheet(string $path): array
    - run `hledger -f $path balancesheet -O json` (fallback `-O csv`)
    - return:
      { ok, rows, totals: { assetsTotal, liabilitiesTotal, equityTotal, checkTotal, commodity }, stderr, exitCode }
    - totals are computed from rows by prefix:
      assets: account starts with "assets:"
      liabilities: account starts with "liabilities:"
      equity: account starts with "equity:"
      checkTotal = assetsTotal - (liabilitiesTotal + equityTotal) (should be ~0)
    - IMPORTANT: Do NOT hide equity:opening-balances in the Balance Sheet view. It belongs under Equity.

- getProfitAndLoss(string $path): array
    - run `hledger -f $path incomestatement -O json` (fallback `-O csv`)
    - return:
      { ok, rows, totals: { incomeTotal, expensesTotal, netIncome, commodity }, stderr, exitCode }
    - totals computed by prefix:
      income: "income:"
      expenses: "expenses:"
      netIncome = incomeTotal + expensesTotal (signed sums)

B) JournalService
Add wrappers that manage temp plaintext lifecycle internally:

- getBalanceSheet(JournalFile $jf): array
- getProfitAndLoss(JournalFile $jf): array
  Each must:
- decrypt journal to UUID temp file in storage/app/tmp (0600)
- call HledgerService method with that temp path
- delete temp in finally
- return the stable contract to controller

CONTROLLERS
In JournalController add:

- balanceSheet(JournalFile $journal)
- profitLoss(JournalFile $journal)
  Each must authorize via JournalFilePolicy and call JournalService only, then pass { ok, rows, totals, stderr } to Inertia.

UI
Create:

- resources/js/Pages/Ledger/BalanceSheet.tsx
    - Render 3 sections: Assets, Liabilities, Equity (include equity:opening-balances)
    - Show totals and a “Check” line (assets vs liabilities+equity)
    - Show stderr verbatim if ok:false
- resources/js/Pages/Ledger/ProfitLoss.tsx
    - Render Income and Expenses + Net Income
    - Show stderr verbatim if ok:false
- Keep styling consistent with existing editor view. No graphs. No opinionated categories/dropdowns.

OPTIONAL DISPLAY RULE

- You may hide equity:opening-balances only in the generic account list/trial-balance snapshot (if it exists), but NOT in Balance Sheet.

DELIVERABLES

- New service methods + journal wrappers + routes + controller actions + pages.
- Manual tests:
    1. Valid journal shows BS/P&L
    2. Invalid journal save still blocked with stderr; no commit
    3. UTF-8/GBP works
    4. No finance tables/models/migrations; no financial DB storage
