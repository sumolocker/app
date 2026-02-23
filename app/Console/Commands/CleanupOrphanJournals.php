<?php

namespace App\Console\Commands;

use App\Models\JournalFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Finder\Finder;

class CleanupOrphanJournals extends Command
{
    protected $signature = 'journals:cleanup-orphans
        {--apply : Actually delete orphans and fix permissions (default is dry-run)}';

    protected $description = 'Find encrypted journal files on disk that have no matching DB row, and optionally remove them. Also fixes permissions on referenced files.';

    public function handle(): int
    {
        $journalsRoot = Storage::path('journals');

        if (! is_dir($journalsRoot)) {
            $this->info('No journals directory found — nothing to do.');

            return self::SUCCESS;
        }

        $knownPaths = JournalFile::pluck('encrypted_path')
            ->map(fn (string $rel) => Storage::path($rel))
            ->flip()
            ->all();

        $finder = Finder::create()
            ->files()
            ->name('*.journal.enc')
            ->in($journalsRoot);

        $orphans = [];
        $permFixes = [];

        foreach ($finder as $file) {
            $abs = $file->getRealPath();

            if (! str_starts_with($abs, realpath($journalsRoot).DIRECTORY_SEPARATOR)) {
                continue;
            }

            if (! isset($knownPaths[$abs])) {
                $orphans[] = $abs;

                continue;
            }

            $perms = fileperms($abs) & 0777;
            if ($perms !== 0600) {
                $permFixes[] = ['path' => $abs, 'current' => $perms];
            }
        }

        $apply = $this->option('apply');

        $this->info(sprintf('Scanned %d .journal.enc files under %s', iterator_count($finder), $journalsRoot));
        $this->newLine();

        if ($orphans === [] && $permFixes === []) {
            $this->info('Everything is clean — no orphans, all permissions are 0600.');

            return self::SUCCESS;
        }

        if ($orphans !== []) {
            $this->warn(sprintf('Found %d orphan file(s):', count($orphans)));
            foreach ($orphans as $path) {
                $this->line('  '.$path);
            }

            if ($apply) {
                foreach ($orphans as $path) {
                    unlink($path);
                    $this->line('  <fg=red>deleted</> '.$path);
                }
            } else {
                $this->comment('  (dry-run — pass --apply to delete)');
            }

            $this->newLine();
        }

        if ($permFixes !== []) {
            $this->warn(sprintf('Found %d file(s) with incorrect permissions:', count($permFixes)));
            foreach ($permFixes as $fix) {
                $this->line(sprintf('  %04o  %s', $fix['current'], $fix['path']));
            }

            if ($apply) {
                foreach ($permFixes as $fix) {
                    chmod($fix['path'], 0600);
                    $this->line('  <fg=green>fixed</> '.$fix['path']);
                }
            } else {
                $this->comment('  (dry-run — pass --apply to fix)');
            }

            $this->newLine();
        }

        return $orphans !== [] ? self::FAILURE : self::SUCCESS;
    }
}
