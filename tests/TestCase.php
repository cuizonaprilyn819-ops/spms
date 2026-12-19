<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // A long-running controller can set a request deadline. Do not carry it into another test.
        if (PHP_SAPI === 'cli') set_time_limit(0);
        // Test rendering must not share compiled views with the running application
        // or another test process, which can leave a response temporarily blank.
        static $compiledViews = null;
        if ($compiledViews === null) {
            $compiledViews = storage_path('framework/testing/views/'.getmypid().'-'.bin2hex(random_bytes(8)));
            $files = new \Illuminate\Filesystem\Filesystem;
            $files->ensureDirectoryExists($compiledViews);
            // Keep the cache reusable across test classes until this process exits.
            register_shutdown_function(static function () use ($files, $compiledViews): void {
                if (! is_link($compiledViews)) {
                    $files->deleteDirectory($compiledViews);
                }
            });
        }
        config(['view.compiled' => $compiledViews]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
    }
}
