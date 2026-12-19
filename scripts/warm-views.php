<?php

use Illuminate\Contracts\Console\Kernel;
use Symfony\Component\Finder\Finder;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$compiler = $app->make('blade.compiler');
$finder = $app->make('view')->getFinder();
$count = 0;
foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
    // On Windows the absolute path and the path used at render time can
    // have different separators. Blade hashes the exact path for its cache.
    $name = str_replace(['/', '\\'], '.', substr($file->getRelativePathname(), 0, -strlen('.blade.php')));
    $path = $finder->find($name);
    if ($compiler->isExpired($path)) {
        $compiler->compile($path);
        $count++;
    }
}

echo "Prepared {$count} SPMS templates.".PHP_EOL;
