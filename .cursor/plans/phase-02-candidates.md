# Phase 2 — Candidate Features

Phase 1 (1a-1e) is complete. See [docs/PHASE_1_SUMMARY.md](../../docs/PHASE_1_SUMMARY.md).

The following are candidate features for Phase 2, in rough priority order. Each should be scoped into its own sub-phase plan before implementation.

## 1. Date-range filters on reports

Add `--begin` / `--end` (or `--period`) support to Balance Sheet and Profit & Loss views. Allow users to select a date range in the UI and pass it through to hledger. This would also scope the retained-earnings injection to the selected period.

**Why**: currently all reports show all-time totals, which becomes less useful as journals grow.

## 2. D-format display and multi-commodity awareness

Respect the journal's `D` (default commodity format) directive in the UI for amount display. Detect and handle multi-commodity journals gracefully (e.g., show each commodity on its own line rather than concatenating). Consider a commodity selector for reports.

**Why**: users with GBP + USD or other mixed-commodity journals will see confusing concatenated amounts.

## 3. Journal search and transaction filtering

Add a search/filter capability within the editor or a dedicated view: search by account name, description, date range, or amount. Powered by `hledger register` or `hledger print` with query arguments.

**Why**: navigating large journals by scrolling the editor becomes impractical. Users need to find specific transactions quickly.
