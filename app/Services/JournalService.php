<?php

namespace App\Services;

use App\Models\JournalFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class JournalService
{
    public function __construct(private readonly HledgerService $hledger) {}

    /**
     * Decrypt and return the plaintext content of a journal file.
     */
    public function read(JournalFile $journalFile): string
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        if (! Storage::exists($journalFile->encrypted_path)) {
            return '';
        }

        return Crypt::decryptString(Storage::get($journalFile->encrypted_path));
    }

    /**
     * Validate plaintext with hledger, then encrypt and atomically commit.
     *
     * @return array{ok: bool, exitCode: int, stderr: string}
     */
    public function write(JournalFile $journalFile, string $plainText): array
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        $lockPath      = storage_path('app/locks/' . $journalFile->id . '.lock');
        $tmpRelPath    = 'tmp/' . Str::uuid() . '.journal';
        $tmpAbsPath    = Storage::path($tmpRelPath);
        $encTmpRelPath = null;

        $lockHandle = fopen($lockPath, 'c');
        if ($lockHandle === false) {
            throw new RuntimeException('Could not open lock file: ' . $lockPath);
        }

        if (! flock($lockHandle, LOCK_EX)) {
            fclose($lockHandle);
            throw new RuntimeException('Could not acquire lock: ' . $lockPath);
        }

        try {
            file_put_contents($tmpAbsPath, $plainText);
            chmod($tmpAbsPath, 0600);

            $result = $this->hledger->validate($tmpAbsPath);

            if (! $result['ok']) {
                return $result;
            }

            $encryptedContent = Crypt::encryptString($plainText);
            $encTmpRelPath    = 'tmp/' . Str::uuid() . '.enc';
            Storage::put($encTmpRelPath, $encryptedContent);

            $targetDir = dirname(Storage::path($journalFile->encrypted_path));
            if (! is_dir($targetDir)) {
                mkdir($targetDir, 0700, true);
            }

            rename(Storage::path($encTmpRelPath), Storage::path($journalFile->encrypted_path));
            $encTmpRelPath = null; // rename succeeded — nothing to clean up

            $journalFile->update([
                'content_hash'              => hash('sha256', $plainText),
                'last_validated_at'         => now(),
                'last_validation_exit_code' => 0,
            ]);

            return $result;
        } finally {
            if (file_exists($tmpAbsPath)) {
                unlink($tmpAbsPath);
            }
            if ($encTmpRelPath !== null && Storage::exists($encTmpRelPath)) {
                Storage::delete($encTmpRelPath);
            }

            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Delete the encrypted journal file and its metadata record.
     */
    public function delete(JournalFile $journalFile): void
    {
        $this->assertPathSafe($journalFile->encrypted_path);

        if (Storage::exists($journalFile->encrypted_path)) {
            Storage::delete($journalFile->encrypted_path);
        }

        $lockPath = storage_path('app/locks/' . $journalFile->id . '.lock');
        if (file_exists($lockPath)) {
            unlink($lockPath);
        }

        $journalFile->delete();
    }

    /**
     * Retrieve hledger balances as a normalized result.
     *
     * @return array{ok: bool, balances: list<array{account: string, amount: string}>, stderr: string}
     */
    public function getBalances(JournalFile $journalFile): array
    {
        return $this->withTempPlaintext($journalFile, function (string $tmpPath) {
            return $this->hledger->getBalances($tmpPath);
        }) ?? ['ok' => true, 'balances' => [], 'stderr' => ''];
    }

    /**
     * Balance Sheet with Equity (Assets, Liabilities, Equity).
     */
    public function getBalanceSheet(JournalFile $journalFile): array
    {
        return $this->withTempPlaintext($journalFile, function (string $tmpPath) {
            return $this->hledger->getBalanceSheet($tmpPath);
        }) ?? $this->hledger->emptyReport();
    }

    /**
     * Income Statement (Income, Expenses).
     */
    public function getProfitAndLoss(JournalFile $journalFile): array
    {
        return $this->withTempPlaintext($journalFile, function (string $tmpPath) {
            return $this->hledger->getProfitAndLoss($tmpPath);
        }) ?? $this->hledger->emptyReport();
    }

    /**
     * Decrypt journal to a temp file, run a callback, clean up.
     * Returns null if the journal is empty (no temp file created).
     */
    private function withTempPlaintext(JournalFile $journalFile, callable $callback): ?array
    {
        $plainText = $this->read($journalFile);

        if ($plainText === '') {
            return null;
        }

        $tmpPath = Storage::path('tmp/' . Str::uuid() . '.journal');

        try {
            file_put_contents($tmpPath, $plainText);
            chmod($tmpPath, 0600);

            return $callback($tmpPath);
        } finally {
            if (file_exists($tmpPath)) {
                unlink($tmpPath);
            }
        }
    }

    /**
     * Guard against path traversal or unexpected storage locations.
     *
     * String-level checks reject obvious attacks before touching the filesystem.
     * The realpath containment check catches anything that resolves outside the
     * journals directory (symlinks, creative encoding, etc.).
     */
    private function assertPathSafe(string $path): void
    {
        if (
            ! str_starts_with($path, 'journals/')
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_contains($path, '%2e')
            || str_contains($path, '%2E')
        ) {
            throw new RuntimeException('Invalid journal path: ' . $path);
        }

        $base = realpath(Storage::path('journals'));

        // For files that may not exist yet, resolve the parent directory
        // and append the basename to construct the expected absolute path.
        $fullAbs = Storage::path($path);
        $dir     = realpath(dirname($fullAbs));
        if ($dir === false) {
            // Parent directory doesn't exist yet — will be created by write().
            // Fall back to the string-level checks above which already passed.
            return;
        }

        $resolved = $dir . DIRECTORY_SEPARATOR . basename($fullAbs);

        if ($base === false || ! str_starts_with($resolved, $base . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Journal path escapes storage: ' . $path);
        }
    }
}
