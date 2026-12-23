<?php

/**
 * Run optimize in a process of its own, against a faked API that answers
 * with 5000 bytes, so a test can cap how much that process may write.
 * Usage: php run-optimize.php <format of the result> <optimize arguments...>
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$bytes = str_repeat('R', 5000);

Http::preventStrayRequests();
Http::fake(['*/v1/optimize' => Http::response(['data' => [
    'output' => ['type' => 'BASE64', 'data' => base64_encode($bytes)],
    'format' => $argv[1], 'mime_type' => 'image/'.$argv[1],
    'size' => strlen($bytes), 'width' => 1, 'height' => 1,
]])]);

exit($kernel->handle(new ArgvInput(['glimpse', 'optimize', ...array_slice($argv, 2)]), new ConsoleOutput));
