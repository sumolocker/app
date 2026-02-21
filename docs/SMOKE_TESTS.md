# Smoke Test Checklist

Manual verification checklist for SumoLocker. Run after any significant changes.

## Prerequisites

- `php artisan serve` and `npm run dev` running.
- At least one registered user.
- `hledger` installed and on `$PATH`.

## Tests

| #  | Area           | Test                                | Steps                                                                                              | Expected                                                            |
|----|----------------|-------------------------------------|----------------------------------------------------------------------------------------------------|---------------------------------------------------------------------|
| 1  | Index          | Journal index loads                 | `GET /journals`                                                                                    | "My Journals" heading, create form visible.                         |
| 2  | Create         | Create journal                      | Enter name, click Create.                                                                          | Redirect to editor; default content with commodity/D directives.    |
| 3  | Create         | Duplicate name rejected             | Create a journal with the same name as an existing one.                                            | Validation error shown; no duplicate created.                       |
| 4  | Editor         | Save valid content                  | Edit journal, click Save.                                                                          | "Saved" appears; balances panel updates; no error.                  |
| 5  | Editor         | Save invalid content                | Enter invalid hledger (e.g., unbalanced transaction), click Save.                                  | Red error banner with hledger stderr; journal NOT overwritten.      |
| 6  | Rename         | Rename journal                      | Click Rename, change name, press Enter.                                                            | Name updates inline; page reloads with new name.                   |
| 7  | Delete         | Delete journal                      | Click Delete → Yes.                                                                                | Journal removed from list.                                          |
| 8  | Download       | Download plaintext journal          | Click Download on a journal.                                                                       | Browser saves `<slug>.journal`; content matches editor; not `.enc`. |
| 9  | Balance Sheet  | BS renders correctly                | Navigate to Balance Sheet tab.                                                                     | Assets/Liabilities/Equity sections; Check ≈ 0.                     |
| 10 | Balance Sheet  | Retained earnings shown             | Journal with income transactions → BS tab.                                                         | `equity:retained-earnings` row in Equity; Check ≈ 0.               |
| 11 | Profit & Loss  | P&L renders correctly               | Navigate to P&L tab.                                                                               | Income/Expenses sections; net total shown.                          |
| 12 | Accounts       | Accounts list loads                 | Navigate to Accounts tab.                                                                          | Accounts grouped by prefix; correct suffixes displayed.             |
| 13 | Accounts       | Create account                      | Open New Account modal; type=assets, path=bank:test. Submit.                                       | Account appears in list.                                            |
| 14 | Accounts       | Duplicate account blocked           | Submit same account again.                                                                         | "Already exists" message; no duplicate.                             |
| 15 | Theme          | Toggle light/dark                   | Click theme toggle in nav bar.                                                                     | All pages switch theme; persists on reload.                         |
| 16 | Editor         | Syntax highlighting                 | Open journal with transactions.                                                                    | Dates blue, accounts colored by prefix, amounts match account.      |
| 17 | Auth           | Cross-user access blocked           | Log in as user A, visit user B's journal URL.                                                      | 403 Forbidden.                                                      |
| 18 | Tabs           | Tab navigation no layout shift      | Click through Editor → BS → P&L → Accounts tabs.                                                  | Pages switch; no header layout jump.                                |
