# SumoLocker — Cursor Rules

## Goal

Build a neutral double-entry bookkeeping app powered by **hledger**. Financial truth lives only in **plain-text `*.journal` files** (encrypted at rest is allowed).

## Architecture

- Backend: **Laravel** (auth, authorization, routing, validation, file I/O, running hledger)
- Frontend: **React via Inertia**
- DB: **SQLite** for non-financial data only (auth/ACL/metadata)

## Financial data (hard rule)

- Store **all** financial data only in `*.journal` files.
- Never store, cache, index, or mirror financial records or report rows in the DB.

## Never create (hard rule)

Do NOT create DB tables/migrations/models/resources for:

- transactions, entries, postings/splits/line-items, accounts (chart), balances, journals
- or any equivalent financial-record entity

## Allowed DB scope (whitelist)

SQLite may store only:

- Laravel auth/framework tables as required (e.g., users, password reset tokens, sessions, tokens)
- authorization metadata (roles/permissions) and workspace metadata (teams/workspaces/memberships/invites) if needed
- `journal_files` metadata only (name/path/ownership/timestamps). **No money fields, no journal contents.**

## Authorization

- Journal files belong to a workspace; access must be enforced via policies (owner/member only).

## hledger integration

- Always call hledger with `--file <journal_path>`.
- Centralize execution in one service (`HledgerService`) returning `{exitCode, stdout, stderr}`.
- Prefer machine-readable output when available (json/csv) and parse defensively.

## Writes + validation (locked atomic commit)

- Treat UI submits as commands: validate input → write plaintext to a temp file → run hledger to validate → if valid, atomically replace the encrypted master (rename/move) → rerun report.
- Acquire an exclusive lock for the journal for the full write→validate→commit sequence.
- Always delete temp files in a finally/cleanup step.
- If hledger exits non-zero (e.g., unbalanced txn), **show stderr verbatim** and **do not commit**. Do not auto-balance or guess fixes.

## Security

- Never interpolate user input into shell strings; pass args as an array.
- Restrict file paths to a per-user/workspace directory with strict permissions.

## Scaling note

- Stay on SQLite by default. Move sessions to Redis or upgrade DB only if concurrency/horizontal scaling requires it (still non-financial only).
