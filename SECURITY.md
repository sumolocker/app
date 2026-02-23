# Security Model

## Encryption at rest

All journal content is encrypted with Laravel's `Crypt::encryptString()` (AES-256-CBC) using `APP_KEY` before being written to disk. The encrypted files are stored as `storage/app/private/journals/{userId}/{uuid}.journal.enc`.

Plaintext only exists:
- In PHP process memory during request handling
- In short-lived temp files (`storage/app/private/tmp/{uuid}.journal`) during hledger validation

Temp files are created with 0600 permissions and deleted in `finally` blocks regardless of success or failure.

## File permissions

| Path | Mode | Enforced by |
|------|------|-------------|
| `journals/{userId}/` | 0700 | `commitWrite()` via `mkdir()` |
| `*.journal.enc` | 0600 | `commitWrite()` via `chmod()` before atomic rename |
| `tmp/` | 0700 | `AppServiceProvider::boot()` |
| `tmp/*.journal` (plaintext) | 0600 | `commitWrite()` and `withTempFileFromString()` |
| `tmp/*.enc` (encrypted temp) | 0600 | `commitWrite()` via `chmod()` |
| `locks/` | 0700 | `AppServiceProvider::boot()` |

The `filesystems.php` local disk config also sets `permissions.file = 0600` and `permissions.dir = 0700` as a baseline, but `commitWrite()` does not rely on it -- explicit `chmod()` calls are the primary control.

## Locking and atomicity

Every write operation acquires a per-journal exclusive file lock (`flock`) before reading, modifying, or writing journal content. The sequence:

1. Acquire exclusive `flock` on `locks/{journalId}.lock`
2. Decrypt and read current content
3. Apply modification (edit, append, delete, rename, backfill)
4. Write plaintext to temp file (0600)
5. Validate with hledger
6. Encrypt plaintext
7. Write encrypted content to temp file (0600)
8. Atomic `rename()` to final path (same filesystem)
9. Update DB metadata (content_hash, timestamps)
10. Release lock (in `finally` block)

If any step fails, temp files are cleaned up in `finally` blocks and the original encrypted file is untouched.

**Locked operations:** `write`, `delete`, `renameAccount`, `appendTransaction`, `updateTransaction`, `deleteTransaction`, `addAccountDirective`, `previewBackfillTxId`, `applyBackfillTxId`.

## Path traversal protection

`JournalService::assertPathSafe()` runs before every Storage operation. It enforces:

1. Path must start with `journals/`
2. Path must not contain `..`, `\`, `%2e`, or `%2E`
3. When the parent directory exists, `realpath()` is used to resolve symlinks and verify the resolved path is under the `journals/` storage root

The `encrypted_path` column is always server-constructed as `journals/{userId}/{uuid}.journal.enc` -- never from user input.

## hledger execution safety

- All hledger invocations use Symfony `Process` with array arguments (no shell interpolation)
- `LOCALE_ENV` (LC_ALL=C, LANG=C) is set on every invocation to prevent locale-dependent output
- Timeout is set to 30 seconds on every invocation
- Stderr is sanitized: absolute paths ending in `.journal` are replaced with the word `journal` before being returned to the user
- `include` and `!include` directives are rejected in imported content via regex check
- User search queries are prefixed with `desc:` to constrain hledger query scope

## Authorization

- Every controller action calls `$this->authorize()` with the appropriate policy
- The `JournalFilePolicy` checks `(int) $user->id === (int) $journalFile->user_id` (type-safe cast)
- All journal routes are inside the `['auth', 'verified']` middleware group
- The `index()` action scopes queries to `Auth::user()->journalFiles()`
- Sensitive model fields (`encrypted_path`, `content_hash`) are in the `$hidden` array

## Frontend safety

- No `dangerouslySetInnerHTML` anywhere in the codebase -- all user data is rendered via React's auto-escaping `{value}` interpolation
- The editor tracks a `dirty` flag; server-side changes while the user has unsaved edits trigger a visible banner (never a silent overwrite)
- Optimistic concurrency: saves include `baseHash`; the server returns 409 on conflict with options to copy or reload
- All modals (create/edit/delete transaction, backfill, import) unmount on close, destroying local state

## Test isolation

Tests do not touch production storage:

- `TestCase::setUp()` redirects the local Storage disk root to `storage/framework/testing-private/`
- Lock paths are redirected to `storage/framework/testing-locks/`
- A runtime assertion verifies the redirect took effect (throws `RuntimeException` if not)
- `TestCase::tearDown()` deletes both directories completely
- No test uses `Storage::fake()` -- real filesystem I/O is exercised against the isolated test root

## Limitations

- **Root access defeats encryption:** An attacker with root can read `APP_KEY` from `.env` and decrypt all journals.
- **APP_KEY loss is catastrophic:** There is no key recovery mechanism. Back up the key separately.
- **Plaintext touches disk:** hledger requires file input, so plaintext is written to temp files during validation. If the process is killed (SIGKILL/OOM), orphaned plaintext may remain until manual or cron cleanup.
- **Single-server model:** There is no replication, no multi-server locking, and no remote storage support. The app assumes a single server with local disk.
- **hledger is trusted:** The hledger binary is executed with the web server user's permissions. It is not sandboxed beyond process timeout.
