<?php

declare(strict_types=1);

// The build directory of the kernel: APP_BUILD_DIR in the prod image (Dockerfile), the cache
// directory otherwise.
$buildDir = getenv('APP_BUILD_DIR');
$files = glob((\is_string($buildDir) && $buildDir !== '' ? $buildDir : dirname(__DIR__) . '/var/cache') . '/prod/*.preload.php');

foreach ($files === false ? [] : $files as $file) {
    require $file;
}
