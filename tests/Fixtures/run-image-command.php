<?php

/**
 * Run an image command in a process of its own, against a faked API that
 * flags every image and answers optimize and convert with 5000 bytes, so a
 * test can redirect the output of that process or cap how much it may write.
 * With REQUEST_LOG set, the URL of every request is added to that file.
 * With SCORES set, that JSON object is added to the optimize or convert result.
 * Usage: php run-image-command.php <format of the result> <command> <arguments...>
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$bytes = str_repeat('R', 5000);

Http::preventStrayRequests();
Http::fake(function (Request $request) use ($argv, $bytes) {
    if (getenv('REQUEST_LOG') !== false) {
        file_put_contents(getenv('REQUEST_LOG'), $request->url().PHP_EOL, FILE_APPEND);
    }

    return Http::response(['data' => str_ends_with($request->url(), '/analyze')
        ? [['format' => 'webp', 'size' => 10, 'saved' => 60, 'saved_percent' => 85.7, 'quality' => 85]]
        : json_decode(getenv('SCORES') ?: '{}', true) + [
            'output' => ['type' => 'BASE64', 'data' => base64_encode($bytes)],
            'format' => $argv[1], 'mime_type' => 'image/'.$argv[1],
            'size' => strlen($bytes), 'width' => 1, 'height' => 1,
        ]]);
});

exit($kernel->handle(new ArgvInput(['glimpse', ...array_slice($argv, 2)]), new ConsoleOutput));
