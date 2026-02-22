<?php

namespace App\Providers;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);
        $this->ensureStorageDirs();
    }

    private function ensureStorageDirs(): void
    {
        $fs = new Filesystem;

        foreach ([
            storage_path('app/private/journals'),
            storage_path('app/private/tmp'),
            storage_path('app/locks'),
        ] as $dir) {
            $fs->ensureDirectoryExists($dir, 0700, true);
        }
    }
}
