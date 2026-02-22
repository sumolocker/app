# Phase 2a: Date Filtering for Balance Sheet and Profit & Loss

## Goal

Add simple, professional date controls to:

- **Balance Sheet**: “As of” date
- **Profit & Loss**: “From” / “To” date range

All numbers must still come from **hledger**, and all financial truth remains in encrypted `.journal` files.

---

## Non-Negotiables

- No financial data in SQLite (no transactions/accounts/balances tables).
- Reports are read-only: decrypt to temp → run hledger → parse → delete temp.
- Continue using the shared parsing engine in `HledgerService`.
- Any hledger failure returns `stderr` verbatim and does not crash.

---

## UX Requirements

### Balance Sheet (BS)

- Add an **As of** date picker (optional).
- Default: **blank** means “as of latest” (current).
- When set, BS recalculates and reloads the page with the selected date.
- Include a “Clear” link/button to remove the filter.

### Profit & Loss (P&L)

- Add **From** and **To** date pickers (both optional, but recommended together).
- Default blank means “all time”.
- Include quick presets (optional, Phase 2a.1):
    - This month
    - Last month
    - This tax year (UK)
    - Last tax year
- Include a “Clear” link/button.

### URL-driven filters

- Use query params so links are shareable:
    - BS: `?as_of=YYYY-MM-DD`
    - P&L: `?from=YYYY-MM-DD&to=YYYY-MM-DD`

---

## Backend Changes

### 1) Routes (no new routes)

Reuse existing:

- `GET /journals/{journal}/balancesheet`
- `GET /journals/{journal}/profitloss`

Filters come from query params.

### 2) Controller actions

**File:** `app/Http/Controllers/JournalController.php`

#### Balance Sheet

- Read `as_of` from `$request->query('as_of')`.
- Validate if present: `date_format:Y-m-d`.
- Pass it to `JournalService->getBalanceSheet($journal, $asOf)`.

#### Profit & Loss

- Read `from` and `to` from query.
- Validate if present: `date_format:Y-m-d`.
- Pass to `JournalService->getProfitAndLoss($journal, $from, $to)`.

Return the chosen values back to the UI props so the date inputs stay filled.

### 3) JournalService wrappers

**File:** `app/Services/JournalService.php`

Add optional parameters:

- `getBalanceSheet(JournalFile $jf, ?string $asOf = null): array`
- `getProfitAndLoss(JournalFile $jf, ?string $from = null, ?string $to = null): array`

Implementation:

- Use the existing temp-file wrapper (`withTempPlaintext` pattern).
- Delegate to `HledgerService` with the same parameters.

### 4) HledgerService commands

**File:** `app/Services/HledgerService.php`

Add optional date args to existing report calls.

#### Balance Sheet command

- Use `hledger balancesheet` (or your current balancesheet command).
- If `asOf` is provided, add an end boundary.
    - **Important:** hledger end-date behavior can be inclusive/exclusive. Use one consistent rule and test it.
    - Recommended approach: treat **as_of as inclusive** by passing `--end` as the next day (server computes `as_of + 1 day`).
- Example args (conceptual):
    - `hledger -f <path> balancesheet --end <asOfPlus1> -O json`

#### Profit & Loss command

- Use `hledger incomestatement`.
- If `from` provided: add `--begin <from>`
- If `to` provided: add `--end <toPlus1>` (inclusive rule)
- Output remains `-O json` with CSV fallback if you already have it.

Keep:

- args passed as arrays (no shell interpolation)
- `LOCALE_ENV`
- `setTimeout(30)`

---

## Frontend Changes

### 1) Balance Sheet page

**File:** `resources/js/Pages/Ledger/BalanceSheet.jsx`

Add a small filter bar near the title:

- `<input type="date" value={asOf} ... />`
- “Apply” button (or auto-submit on change)
- “Clear” link

Behavior:

- Update URL via Inertia `router.get()` with `preserveState: true`.
- Query param: `as_of`.

### 2) Profit & Loss page

**File:** `resources/js/Pages/Ledger/ProfitLoss.jsx`

Add filter controls:

- From date
- To date
- Apply + Clear

Optional presets (Phase 2a.1):

- Buttons that fill the dates and call apply.

---

## Data Contract to UI

Controller should pass:

### Balance Sheet props

- `asOf` (string|null)
- existing `sections`, `netTotal`, etc.

### P&L props

- `from` (string|null)
- `to` (string|null)
- existing `sections`, `netTotal`, etc.

---

## Tests (must-have)

**File:** `tests/Feature/JournalTest.php`

Add feature tests to verify date filtering changes output:

1. **BS as-of filter affects balances**

- Create a journal with transactions across two dates.
- Request BS with `?as_of=<earlier-date>` and ensure later transactions are excluded.

2. **P&L range filter affects net income**

- Transactions: one expense before range, one inside range.
- Ensure only inside-range affects totals.

3. **Validation**

- Invalid date string returns 422 or safe error response (choose consistent behavior).

---

## Notes / Decisions to Lock

- Inclusive date rule: “as_of/to includes that date” by using `+1 day` for `--end`.
- Keep everything JSON-parsed server-side (no frontend parsing).

---

## Deliverables

- BS supports `as_of`
- P&L supports `from/to`
- URLs are shareable
- Tests pass
- No changes to storage/encryption rules
