<?php

namespace Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->isolateTestStorage();
    }

    protected function tearDown(): void
    {
        $this->cleanTestStorage();
        parent::tearDown();
    }

    private function isolateTestStorage(): void
    {
        $testRoot = storage_path('framework/testing-private');

        config()->set('filesystems.disks.local.root', $testRoot);
        Storage::forgetDisk('local');

        $fs = new Filesystem;
        foreach (['journals', 'tmp'] as $dir) {
            $fs->ensureDirectoryExists($testRoot.'/'.$dir, 0700, true);
        }

        config()->set('app.lock_path', storage_path('framework/testing-locks'));
        $fs->ensureDirectoryExists(config('app.lock_path'), 0700, true);

        if (! str_contains(Storage::path('journals'), 'framework/testing-private')) {
            throw new \RuntimeException(
                'Test storage isolation failed: journals path not redirected.'
            );
        }
    }

    private function cleanTestStorage(): void
    {
        $fs = new Filesystem;

        $testRoot = storage_path('framework/testing-private');
        if (is_dir($testRoot)) {
            $fs->deleteDirectory($testRoot);
        }

        $lockDir = storage_path('framework/testing-locks');
        if (is_dir($lockDir)) {
            $fs->deleteDirectory($lockDir);
        }
    }
}
