<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Images;

/**
 * The --json contract every command honors through printJson(): the
 * document reaches the output exactly as it was encoded, also when a value
 * looks like console markup. The shape of each document stays in the
 * per-command test files.
 */
beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');
    chdirWorkspace();
});

dataset('names in json', ['photo.png', 'a\\>photo.png', 'a\\<b.png', 'a<info>b.png']);

/**
 * Decode the printed document, after checking that it is the only output
 * and that encoding it again gives the same bytes.
 */
function printedJson(int $flags = 0): array
{
    $output = Artisan::output();
    $document = json_decode($output, true, flags: JSON_THROW_ON_ERROR);

    expect($output)->toBe(json_encode($document, $flags | JSON_UNESCAPED_SLASHES)."\n");

    return $document;
}

test('check prints the exact name of a flagged image', function (string $name) {
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);
    createImage($name);

    expect(Artisan::call('check', ['input' => '.', '--json' => true]))->toBe(1)
        ->and(array_column(printedJson()['files'], 'file'))->toBe([$name]);
})->with('names in json');

test('check prints the exact name of an image it could not check', function (string $name) {
    Http::fake();
    createImage($name, 'not an image');

    expect(Artisan::call('check', ['input' => '.', '--json' => true]))->toBe(1)
        ->and(array_column(printedJson()['failed'], 'file'))->toBe([$name]);
})->with('names in json');

test('check --fix prints the exact name of a fixed image', function (string $name) {
    Http::fake([
        '*/v1/analyze' => Http::response(fakeAnalyzeResponse()),
        '*/v1/optimize' => Http::response(fakeTransformResponse()),
    ]);
    $path = createImage($name);

    expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0)
        ->and(printedJson()['fixed'])->toBe([$name])
        ->and(file_get_contents($path))->toBe(Images::jpg());
})->with('names in json');

test('analyze prints the exact name of an image in a directory', function (string $name) {
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);
    createImage($name);

    expect(Artisan::call('analyze', ['input' => '.', '--json' => true]))->toBe(0)
        ->and(array_column(printedJson()['files'], 'file'))->toBe([$name]);
})->with('names in json');

test('the image commands print the exact name of their output', function (string $command, array $options, string $name) {
    fakeTransform($command);
    $input = createImage($name);
    $output = dirname($input).'/out-'.$name;

    expect(Artisan::call($command, ['input' => $input, '--output' => $output, '--json' => true] + $options))->toBe(0)
        ->and(printedJson()['output'])->toBe($output)
        ->and(file_get_contents($output))->toBe(Images::jpg());
})->with([
    'convert' => ['convert', ['--format' => 'jpg']],
    'optimize' => ['optimize', []],
    'resize' => ['resize', ['--width' => '800']],
    'thumbnail' => ['thumbnail', []],
])->with('names in json');

test('commands that print no file name keep markup in the values they got from the API', function (string $command, string $endpoint, array $response, string $key, int $flags) {
    Http::fake(["*/v1/{$endpoint}" => Http::response(['data' => $response])]);
    $arguments = $command === 'usage' ? [] : ['input' => createImage()];

    expect(Artisan::call($command, $arguments + ['--json' => true]))->toBe(0)
        ->and(data_get(printedJson($flags), $key))->toBe('a\\>b\\<c<info>d');
})->with([
    'info' => fn () => ['info', 'info', ['properties' => ['exif:Model' => 'a\\>b\\<c<info>d']] + fullInfoApiResponse(), 'properties.exif:Model', JSON_PRETTY_PRINT],
    'analyze on a single image' => fn () => ['analyze', 'analyze', [['format' => 'a\\>b\\<c<info>d'] + fakeAnalyzeResponse()['data'][0]], '0.format', 0],
    'usage' => fn () => ['usage', 'usage', [
        'period' => ['from' => '2026-07-01T00:00:00+00:00', 'to' => '2026-07-31T23:59:59+00:00'],
        'by_operation' => ['convert' => 'a\\>b\\<c<info>d'],
    ], 'by_operation.convert', JSON_PRETTY_PRINT],
]);
