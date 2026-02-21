# Smoke Test Checklist — Phase 1

Manual verification checklist for SumoLocker. Run after any significant changes.

## Prerequisites

- `php artisan serve` and `npm run dev` running.
- At least one registered user.
- `hledger` installed and on `$PATH`.

## Tests

| # | Area | Test | Steps | Expected |
|---|------|------|-------|----------|
| 1 | Index | Journal index loads | `GET /journals` | "My Journals" heading, create form, Import button visible. |
| 2 | Create | Create journal | Enter name, click Create. | Redirect to editor; default content with commodity/D directives. |
| 3 | Create | Duplicate name rejected | Create with same name as existing. | Validation error; no duplicate. |
| 4 | Editor | Save valid content | Edit journal, click Save. | "Saved" appears; balances update; no error. |
| 5 | Editor | Save invalid content | Enter unbalanced transaction, Save. | Red banner with hledger stderr; journal NOT overwritten. |
| 6 | Menu | Three-dot menu renders | Check any journal row. | Vertical dots button; click opens Download/Rename/Replace/Delete. |
| 7 | Rename | Rename journal | Click Rename from menu, change name, Enter. | Name updates inline; list reloads. |
| 8 | Delete | Delete journal | Click Delete from menu, confirm Yes. | Journal removed from list. |
| 9 | Download | Download journal | Click Download from menu. | Browser saves `<slug>.journal`; plaintext content; not `.enc`. |
| 10 | Import | Import valid journal | Click Import, pick valid file, enter name, submit. | New journal created; redirects to editor. |
| 11 | Import | Import with `include` rejected | Upload file containing `include other.journal`. | Error shown; no journal created. |
| 12 | Replace | Replace journal contents | From menu click Replace, pick file, type REPLACE, submit. | Redirects to editor; green flash "Journal replaced successfully." |
| 13 | Replace | Replace without confirmation | Submit Replace modal without typing REPLACE. | Button disabled / 422 error. |
| 14 | BS | Balance Sheet renders | Navigate to Balance Sheet tab. | Assets/Liabilities/Equity sections; Check near 0. |
| 15 | BS | Retained earnings shown | Journal with income transactions, BS tab. | `equity:retained-earnings` row; Check near 0. |
| 16 | P&L | Profit & Loss renders | Navigate to P&L tab. | Income/Expenses sections; net total shown. |
| 17 | Accounts | Accounts list loads | Navigate to Accounts tab. | Accounts grouped by prefix; suffixes displayed. |
| 18 | Accounts | Create account | New Account modal: type=assets, path=bank:test. | Account appears in list. |
| 19 | Accounts | Rename account | Click Rename on an account, enter new leaf, submit. | Account renamed; subtree updated. |
| 20 | Accounts | Duplicate blocked | Create same account again. | "Already exists" message. |
| 21 | Theme | Toggle light/dark | Click theme toggle in nav. | All pages switch; persists on reload. |
| 22 | Highlight | Syntax highlighting | Open journal with transactions. | Dates blue, accounts colored by prefix, amounts match. |
| 23 | Auth | Cross-user blocked | Visit another user's journal URL. | 403 Forbidden. |
| 24 | Auth | Unauthenticated blocked | Visit `/journals` without login. | Redirect to `/login`. |
| 25 | Tabs | Tab navigation stable | Click through Editor, BS, P&L, Accounts. | Pages switch; no header layout jump. |

## Automated tests

```bash
php artisan test
# 49 tests, 141 assertions
```

Covers: download, save (valid/invalid), account rename, import (valid/invalid/include/extension/duplicate/unauth), replace (valid/no-confirm/wrong-confirm/include/forbidden/unauth), auth flows, profile.
