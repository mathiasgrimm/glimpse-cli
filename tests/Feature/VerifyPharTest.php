<?php

use Symfony\Component\Process\Process;

test('verify-phar rejects vendor/bin launchers but accepts a bin directory inside a package', function (string $entry, int $exitCode, string $message) {
    chdirWorkspace();
    mkdir('scripts');
    mkdir('builds');
    copy(base_path('scripts/verify-phar.php'), 'scripts/verify-phar.php');
    copy(base_path('box.json'), 'box.json');

    // Creating a phar needs phar.readonly off, which only the command line can do.
    $build = '$phar = new Phar("build.phar"); $phar[$argv[1]] = "<?php"; unset($phar); rename("build.phar", "builds/glimpse");';
    (new Process([PHP_BINARY, '-d', 'phar.readonly=0', '-r', $build, $entry], workspace()))->mustRun();

    $process = new Process([PHP_BINARY, 'scripts/verify-phar.php'], workspace());
    $process->run();

    expect($process->getExitCode())->toBe($exitCode)
        ->and($process->getOutput().$process->getErrorOutput())->toContain($message);
})->with([
    'launcher' => ['vendor/bin/pest', 1, 'contains vendor/bin launchers: pest'],
    'package bin' => ['vendor/acme/tool/bin/run', 0, 'builds/glimpse is clean'],
]);
