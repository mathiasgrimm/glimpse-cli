<?php

use Illuminate\Support\Facades\Artisan;
use Tests\Fixtures\Images;

/**
 * What optimize and convert print about the two quality scores when the API
 * sends a status for them. The tests of each command cover an older API,
 * which sends none.
 */
beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');
});

/**
 * The score fields of a response, in the order of the --json document.
 *
 * @return array<string, float|int|string|null>
 */
function scoreFields(float|int|null $psnr, ?string $psnrStatus, float|int|null $ssimulacra2, ?string $ssimulacra2Status): array
{
    return [
        'psnr' => $psnr,
        'psnr_status' => $psnrStatus,
        'ssimulacra2' => $ssimulacra2,
        'ssimulacra2_status' => $ssimulacra2Status,
    ];
}

dataset('commands with scores', [
    'optimize' => ['optimize', [], 'photo.optimized.webp'],
    'convert' => ['convert', ['--format' => 'webp'], 'photo.webp'],
]);

// The fields of the response, the end of the text line, and the fields that
// --json prints when they differ from the response.
dataset('scores', [
    'both measured' => [
        scoreFields(41.27, 'MEASURED', 76.23, 'MEASURED'),
        'PSNR 41.27 dB, SSIMULACRA2 76.23',
    ],
    'both identical' => [
        scoreFields(null, 'IDENTICAL', 100, 'IDENTICAL'),
        'PSNR no loss, SSIMULACRA2 100.00',
    ],
    'both unsupported' => [
        scoreFields(null, 'UNSUPPORTED', null, 'UNSUPPORTED'),
        'PSNR not supported, SSIMULACRA2 not supported',
    ],
    'both failed' => [
        scoreFields(null, 'FAILED', null, 'FAILED'),
        'PSNR not measured, SSIMULACRA2 not measured',
    ],
    'SSIMULACRA2 failed' => [
        scoreFields(41.27, 'MEASURED', null, 'FAILED'),
        'PSNR 41.27 dB, SSIMULACRA2 not measured',
    ],
    'SSIMULACRA2 unsupported' => [
        scoreFields(41.27, 'MEASURED', null, 'UNSUPPORTED'),
        'PSNR 41.27 dB, SSIMULACRA2 not supported',
    ],
    'SSIMULACRA2 measured as 100' => [
        scoreFields(98.5, 'MEASURED', 100, 'MEASURED'),
        'PSNR 98.50 dB, SSIMULACRA2 100.00',
    ],
    'PSNR identical, SSIMULACRA2 failed' => [
        scoreFields(null, 'IDENTICAL', null, 'FAILED'),
        'PSNR no loss, SSIMULACRA2 not measured',
    ],
    'an unknown status with a score' => [
        scoreFields(41.27, 'MEASURED', 76.23, 'ESTIMATED'),
        'PSNR 41.27 dB, SSIMULACRA2 76.23',
        scoreFields(41.27, 'MEASURED', 76.23, null),
    ],
    'an unknown status without a score' => [
        scoreFields(null, 'SKIPPED', 76.23, 'MEASURED'),
        'PSNR not measured, SSIMULACRA2 76.23',
        scoreFields(null, null, 76.23, 'MEASURED'),
    ],
]);

test('the summary names both scores when the API sends a status', function (string $command, array $options, string $output, array $scores, string $expected) {
    fakeTransform($command, 'webp', $scores);
    $input = createImage('photo.png');
    $size = strlen(Images::jpg());

    expect(Artisan::call($command, ['input' => $input] + $options))->toBe(0)
        ->and(Artisan::output())->toBe('Wrote '.dirname($input)."/{$output} (image/webp, {$size} B, 1280x720, {$expected})".PHP_EOL);
})->with('commands with scores')->with('scores');

test('--json has both scores and both statuses when the API sends a status', function (string $command, array $options, string $output, array $scores, string $summary, ?array $expected = null) {
    fakeTransform($command, 'webp', $scores);
    $input = createImage('photo.png');

    expect(Artisan::call($command, ['input' => $input, '--json' => true] + $options))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toBe([
            'output' => dirname($input).'/'.$output,
            'format' => 'webp',
            'mime_type' => 'image/webp',
            'size' => strlen(Images::jpg()),
            'width' => 1280,
            'height' => 720,
            ...($expected ?? $scores),
        ]);
})->with('commands with scores')->with('scores');

test('without a known status the output only has the scores that are there', function (string $command, array $options, string $output, array $response, string $summary, array $scores) {
    fakeTransform($command, 'webp', $response);
    $input = createImage('photo.png');
    $path = dirname($input).'/'.$output;
    $size = strlen(Images::jpg());

    expect(Artisan::call($command, ['input' => $input] + $options))->toBe(0)
        ->and(Artisan::output())->toBe("Wrote {$path} (image/webp, {$size} B, 1280x720{$summary})".PHP_EOL)
        ->and(Artisan::call($command, ['input' => $input, '--json' => true, '--force' => true] + $options))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toBe([
            'output' => $path,
            'format' => 'webp',
            'mime_type' => 'image/webp',
            'size' => $size,
            'width' => 1280,
            'height' => 720,
            ...$scores,
        ]);
})->with('commands with scores')->with([
    'no status, both scores 0' => [
        ['psnr' => 0, 'ssimulacra2' => 0],
        ', PSNR 0.00 dB, SSIMULACRA2 0.00',
        ['psnr' => 0, 'ssimulacra2' => 0],
    ],
    'two unknown statuses with scores' => [
        scoreFields(41.27, 'ESTIMATED', 76.23, 'ESTIMATED'),
        ', PSNR 41.27 dB, SSIMULACRA2 76.23',
        ['psnr' => 41.27, 'ssimulacra2' => 76.23],
    ],
    'two unknown statuses without scores' => [
        scoreFields(null, 'SKIPPED', null, 'SKIPPED'),
        '',
        [],
    ],
]);

test('the scores go to STDERR when the image goes to STDOUT', function (array $command, array $json, string $expected) {
    chdirWorkspace();
    createImage('photo.png');

    $process = runInShell('exec "$@"', 'webp', [...$command, '--output=-', ...$json], [
        'SCORES' => (string) json_encode(scoreFields(41.27, 'MEASURED', null, 'FAILED')),
    ]);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe(str_repeat('R', 5000))
        ->and($process->getErrorOutput())->toBe($expected.PHP_EOL);
})->with([
    'optimize' => [['optimize', 'photo.png']],
    'convert' => [['convert', 'photo.png', '--format=webp']],
])->with([
    'text' => [[], 'Wrote stdout (image/webp, 4.9 KB, 1x1, PSNR 41.27 dB, SSIMULACRA2 not measured)'],
    'JSON' => [['--json'], '{"output":"-","format":"webp","mime_type":"image/webp","size":5000,"width":1,"height":1,"psnr":41.27,"psnr_status":"MEASURED","ssimulacra2":null,"ssimulacra2_status":"FAILED"}'],
]);
