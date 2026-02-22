# Smoke Test Checklist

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
| 5 | Editor | Save invalid content | Enter unbalanced transaction, Save. | Red banner with hledger stderr (no server paths in message); journal NOT overwritten. |
| 6 | Menu | Three-dot menu renders | Check any journal row. | Vertical dots button; click opens Download/Rename/Replace/Delete. |
| 7 | Rename | Rename journal | Click Rename from menu, change name, Enter. | Name updates inline; list reloads. |
| 8 | Delete | Delete journal | Click Delete from menu, confirm Yes. | Journal removed from list. |
| 9 | Download | Download journal | Click Download from menu. | Browser saves `<slug>.journal`; plaintext content; not `.enc`. |
| 10 | Import | Import valid journal | Click Import, pick valid file, enter name, submit. | New journal created; redirects to editor. |
| 11 | Import | Import with `include` rejected | Upload file containing `include other.journal`. | Error shown; no journal created. |
| 12 | Import | Import with `!include` rejected | Upload file containing `!include other.journal`. | Error shown; no journal created. |
| 13 | Replace | Replace journal contents | From menu click Replace, pick file, type REPLACE, submit. | Redirects to editor; green flash "Journal replaced successfully." |
| 14 | Replace | Replace without confirmation | Submit Replace modal without typing REPLACE. | Button disabled / 422 error. |
| 15 | BS | Balance Sheet renders | Navigate to Balance Sheet tab. | Assets/Liabilities/Equity sections; Equity total in headline; Check line shows "Balanced" or out-of-balance amount. |
| 16 | BS | Retained earnings shown | Journal with income transactions, BS tab. | `equity:retained-earnings` row; Check shows "Balanced". |
| 17 | BS | Date filter | Set "As of" date, click Apply. | Totals change. Clear returns to unfiltered. |
| 18 | BS | Invalid date | Enter impossible date (e.g. 31/02/2026). | Amber warning pill appears. |
| 19 | P&L | Profit & Loss renders | Navigate to P&L tab. | Income/Expenses sections; net total shown. |
| 20 | P&L | Date range filter | Set From/To, click Apply. | Totals change. |
| 21 | P&L | Range validation | Set From after To. | Warning shown; Apply disabled. |
| 22 | Accounts | Accounts list loads | Navigate to Accounts tab. | Accounts grouped by prefix; suffixes displayed. |
| 23 | Accounts | Create account | New Account modal: type=assets, path=bank:test. | Account appears in list. |
| 24 | Accounts | Rename account | Click Rename on an account, enter new leaf, submit. | Account renamed; subtree updated. |
| 25 | Accounts | Duplicate blocked | Create same account again. | "Already exists" message. |
| 26 | Tx | Create transaction | Click "+ Transaction", fill date + postings, submit. | Editor refreshes with new transaction appended. |
| 27 | Tx | Unsaved-changes guard | Edit journal, then click "+ Transaction". | Warning modal appears ("Unsaved changes"). |
| 28 | Tx | Unknown account rejected | Submit transaction with non-existent account. | Error: "Unknown account: ..." |
| 29 | Concurrency | Conflict detection | Open in two tabs; save in A, then save in B. | Tab B shows conflict modal (Copy / Reload). |
| 30 | Theme | Toggle light/dark | Click theme toggle in nav. | All pages switch; persists on reload. |
| 31 | Highlight | Syntax highlighting | Open journal with transactions. | Dates blue, accounts colored by prefix, amounts match. |
| 32 | Auth | Cross-user blocked | Visit another user's journal URL. | 403 Forbidden. |
| 33 | Auth | Unauthenticated blocked | Visit `/journals` without login. | Redirect to `/login`. |
| 34 | Tabs | Tab navigation stable | Click through Editor, BS, P&L, Accounts. | Pages switch; no header layout jump. |

## Automated tests

```bash
php artisan test
# 86 tests, 256 assertions
```

Covers: download (200, content, forbidden, unauth), editor save (valid, invalid, no-overwrite, with/without base_hash, stale hash conflict), account rename (subtree, same-name, collision, preview, forbidden), import (valid, invalid, include/!include rejected, commented include allowed, extension, mixed-case, duplicate, unauth, BOM strip, CRLF), replace (valid, no-confirm, wrong-confirm, include, forbidden, unauth, invalid-no-overwrite), transactions (success, unknown account, unbalanced), date filtering (BS as_of inclusive, P&L to inclusive, from-only, to-only, scope balance, invalid/impossible dates, multi-commodity), retained earnings (thousands separator, left-side commodity), auth enforcement (destroy, update, storeTransaction: 403 + unauth), stderr path scrubbing, balanceOk flag, delete file cleanup, auth flows, profile.
