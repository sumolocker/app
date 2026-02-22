# Release Checklist — Before Tagging

Run through this checklist before tagging a new version.

## 1. Tests & Build

- [ ] `php artisan test` — all tests pass (expect 86 tests, 256 assertions as of v0.2.1).
- [ ] `npm run build` — Vite production build succeeds with no errors.
- [ ] No PHP linter/static analysis warnings on `app/` (if using Pint/PHPStan).

## 2. Environment & Secrets

- [ ] `.env` is NOT committed to git (`git status` shows no `.env` files).
- [ ] `.env.example` exists and is up to date (no real credentials).
- [ ] `APP_KEY` is set and matches the key used to encrypt existing journals.
- [ ] Production `.env` has `APP_DEBUG=false` and `APP_ENV=production`.
- [ ] Production `.env` has `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true`.

## 3. Storage Directories & Permissions

Verify these directories exist with correct permissions on the target server:

```bash
ls -la storage/app/private/journals/   # should be drwx------ (700)
ls -la storage/app/private/tmp/        # should be drwx------ (700)
ls -la storage/app/locks/              # should be drwx------ (700)
```

The app creates them on boot via `AppServiceProvider`, but verify manually on first deploy.

## 4. hledger

- [ ] `hledger --version` — installed and on `$PATH`. Tested with v1.50.3; requires v1.30+.
- [ ] hledger locale: `LANG=C.UTF-8 hledger --version` succeeds (confirms UTF-8 locale availability).

## 5. Functional Smoke Tests

### Core flows

- [ ] **Create journal** — enter name, submit. Redirects to editor with default content.
- [ ] **Save valid content** — edit, save. "Saved" appears; balances update.
- [ ] **Save invalid content** — unbalanced transaction. Red banner with hledger error (no absolute paths in message). Journal NOT overwritten.
- [ ] **Conflict modal** — open journal in two tabs, save in tab A, then save in tab B. Tab B shows conflict modal with "Copy my changes" and "Reload latest".

### Import / Replace / Download

- [ ] **Import** — upload valid `.journal` file with a name. Creates journal, redirects to editor.
- [ ] **Import with `include`** — upload file containing `include foo.journal`. Rejected with error.
- [ ] **Import with `!include`** — upload file containing `!include foo.journal`. Rejected with error.
- [ ] **Replace** — from three-dot menu, upload file, type `REPLACE`, submit. Redirects to editor with green flash.
- [ ] **Replace without confirm** — submit without typing `REPLACE`. Button disabled / 422.
- [ ] **Download** — from three-dot menu. Browser downloads `<slug>.journal`. Check: file is plaintext (not encrypted), no `.enc` extension.

### Reports

- [ ] **Balance Sheet** — renders Assets, Liabilities, Equity. Check line shows "Balanced" or out-of-balance amount.
- [ ] **Balance Sheet date filter** — set "As of" date; totals change. Clear returns to unfiltered.
- [ ] **Profit & Loss** — renders Income, Expenses. Net total shown.
- [ ] **P&L date range** — set From/To; totals change. From > To shows warning and disables Apply.
- [ ] **Invalid date** — enter impossible date (e.g. 31/02/2026). Amber pill warning appears.

### Accounts & Transactions

- [ ] **Accounts list** — grouped by prefix with suffixes displayed.
- [ ] **Create account** — New Account modal, select type, enter path. Account appears.
- [ ] **Rename account** — click rename, enter new leaf. Subtree updated.
- [ ] **Create transaction** — "+ Transaction" modal. Select accounts, enter amounts, submit. Editor refreshes with new transaction.
- [ ] **Unsaved-changes guard** — edit journal text, then click "+ Transaction". Warning modal appears.

### Auth & Theme

- [ ] **Cross-user blocked** — visit another user's journal URL. Returns 403.
- [ ] **Unauthenticated blocked** — visit `/journals` without login. Redirects to `/login`.
- [ ] **Theme toggle** — switch between light/dark. Persists on reload.

## 6. Final

- [ ] Update `docs/CHANGELOG.md` with the new version section.
- [ ] Tag: `git tag v0.x.y && git push --tags`.
