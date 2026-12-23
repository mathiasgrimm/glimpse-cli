<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use MathiasGrimm\GlimpseCli\Glimpse\Config;
use Tests\Fixtures\Images;

beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');
});

/**
 * Fake the analyze endpoint. The default canned response saves 81.2%
 * at best; tests exercising the passing path fake a response whose
 * best saving stays under the threshold instead. One fake per test:
 * stacked Http::fake() stubs resolve in registration order, so a
 * beforeEach default could not be overridden.
 */
function fakeAnalyze(?float $bestPercent = null): void
{
    Http::fake(['*/v1/analyze' => Http::response($bestPercent === null ? fakeAnalyzeResponse() : ['data' => [
        ['format' => 'webp', 'size' => 68, 'saved' => 2, 'saved_percent' => $bestPercent, 'quality' => 85],
        ['format' => 'png', 'size' => 71, 'saved' => -1, 'saved_percent' => -1.4, 'quality' => null],
    ]])]);
}

test('rides out a rate limit waiting the Retry-After delay and still succeeds', function () {
    $sleeper = fakeSleeper();

    Http::fake(['*/v1/analyze' => Http::sequence()
        ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '17'])
        ->push(['data' => [
            ['format' => 'webp', 'size' => 68, 'saved' => 2, 'saved_percent' => 2.8, 'quality' => 85],
        ]])]);

    $path = createImage();

    expect(Artisan::call('check', ['input' => $path]))->toBe(0)
        ->and($sleeper->delays)->toBe([17]);

    Http::assertSentCount(2);
});

test('a rate limit without Retry-After waits the default delay', function () {
    $sleeper = fakeSleeper();

    Http::fake(['*/v1/analyze' => Http::sequence()
        ->push(['message' => 'Too Many Requests'], 429)
        ->push(['data' => [
            ['format' => 'webp', 'size' => 68, 'saved' => 2, 'saved_percent' => 2.8, 'quality' => 85],
        ]])]);

    $path = createImage();

    expect(Artisan::call('check', ['input' => $path]))->toBe(0)
        ->and($sleeper->delays)->toBe([5]);
});

test('a Retry-After beyond the cap aborts the batch without retrying or sleeping', function () {
    $sleeper = fakeSleeper();

    Http::fake(['*/v1/analyze' => Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '300'])]);

    createImage('a.png');
    createImage('b.png');

    $exitCode = Artisan::call('check', ['input' => workspace()]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Retry after 300 seconds.')
        ->and($sleeper->delays)->toBe([]);

    // The first file aborts the whole batch: the second file is never sent.
    Http::assertSentCount(1);
});

test('gives up after repeated rate limits and suggests a personal token on the public one', function () {
    putenv('GLIMPSE_TOKEN');
    app()->instance(Config::class, new Config(publicTokenOverride: 'pub-token'));
    $sleeper = fakeSleeper();

    Http::fake(['*/v1/analyze' => Http::response(['message' => 'Too Many Requests'], 429, ['Retry-After' => '0'])]);

    $path = createImage();

    $exitCode = Artisan::call('check', ['input' => $path]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Too Many Requests')
        ->and($output)->toContain('Get your own free token at https://glimpseimg.com')
        ->and($sleeper->delays)->toBe([0, 0, 0]);

    // One initial attempt plus three retries, then the batch aborts.
    Http::assertSentCount(4);
});

test('an ability rejection aborts the batch with the public token hint', function () {
    putenv('GLIMPSE_TOKEN');
    app()->instance(Config::class, new Config(publicTokenOverride: 'pub-token'));

    Http::fake(['*/v1/analyze' => Http::response(['message' => 'Invalid ability provided.'], 403)]);

    createImage('a.png');
    createImage('b.png');

    $exitCode = Artisan::call('check', ['input' => workspace()]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Invalid ability provided.')
        ->and($output)->toContain('Get your own free token at https://glimpseimg.com');

    Http::assertSentCount(1);
});

test('a rejected public token gets the hint on 401 too', function () {
    putenv('GLIMPSE_TOKEN');
    app()->instance(Config::class, new Config(publicTokenOverride: 'pub-token'));

    Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    $path = createImage();

    $exitCode = Artisan::call('check', ['input' => $path]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('Run: glimpse auth')
        ->and($output)->toContain('Get your own free token at https://glimpseimg.com');
});

test('lists images over the threshold and exits 1', function () {
    fakeAnalyze();
    createImage('photo.png');
    createImage('nested/big.png');

    $exitCode = Artisan::call('check', ['input' => workspace()]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('photo.png')
        ->and($output)->toContain('nested/big.png')
        ->and($output)->toContain('70 B')
        ->and($output)->toContain('~459 KB')
        ->and($output)->toContain('AVIF')
        ->and($output)->toContain('81.2%')
        ->and($output)->toContain('2 of 2 images need optimization (threshold: 10%).');
});

test('passes when every image is within the threshold', function () {
    fakeAnalyze(bestPercent: 3.2);

    createImage('photo.png');

    $exitCode = Artisan::call('check', ['input' => workspace()]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0)
        ->and($output)->toContain('The 1 image is within the 10% threshold.')
        ->and($output)->not->toContain('photo.png');
});

test('flags a saving exactly at the threshold', function () {
    fakeAnalyze(bestPercent: 10.0);

    createImage('photo.png');

    expect(Artisan::call('check', ['input' => workspace()]))->toBe(1);
});

test('respects a custom --threshold', function () {
    fakeAnalyze();
    createImage('photo.png');

    expect(Artisan::call('check', ['input' => workspace(), '--threshold' => 90]))->toBe(0)
        ->and(Artisan::call('check', ['input' => workspace(), '--threshold' => 50]))->toBe(1);
});

test('rejects invalid thresholds before calling the api', function (string $threshold) {
    fakeAnalyze();
    createImage('photo.png');

    $this->artisan('check', ['input' => workspace(), '--threshold' => $threshold])
        ->expectsOutputToContain('The --threshold option must be a number between 0 and 100.')
        ->assertExitCode(1);

    Http::assertNothingSent();
})->with(['abc', '-5', '150']);

test('checks a single file by its basename', function () {
    fakeAnalyze();
    $path = createImage('photo.png');

    $exitCode = Artisan::call('check', ['input' => $path]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('photo.png')
        ->and($output)->toContain('1 of 1 image needs optimization');
});

test('a bare file name is checked like the same path with a directory', function (array $options, ?float $percent, int $exitCode) {
    chdirWorkspace();
    Http::preventStrayRequests();
    fakeAnalyze($percent);
    fakeTransform('optimize');
    $results = [];

    foreach (['./photo.jpeg', 'photo.jpeg'] as $input) {
        $path = createImage('photo.jpeg', Images::jpg().'padding');
        $entry = baselineEntry($path);
        // Neither file applies to an image that is named explicitly.
        writeBaseline(['photo.jpeg' => $entry]);
        file_put_contents(workspace().'/.glimpseignore', "*.jpeg\n");

        expect(Artisan::call('check', ['input' => $input] + $options))->toBe($exitCode);
        $results[] = [Artisan::output(), file_get_contents($path), baselineFiles(), scandir(workspace())];
    }

    expect($results[1])->toBe($results[0])
        ->and($results[1][0])->toContain(isset($options['--json']) ? '"total":1' : '1 image')
        ->and($results[1][1])->toBe(Images::jpg().(isset($options['--fix']) ? '' : 'padding'))
        ->and($results[1][3])->toBe(['.', '..', '.glimpse-baseline.json', '.glimpseignore', 'photo.jpeg']);
})->with([
    'over the threshold' => [[], null, 1],
    'within the threshold' => [[], 2.9, 0],
    '--json' => [['--json' => true], null, 1],
    '--fix' => [['--fix' => true], null, 0],
    '--fix --json' => [['--fix' => true, '--json' => true], null, 0],
]);

test('a bare file name is refused with --skips-from like any other single file', function () {
    chdirWorkspace();
    Http::fake();
    $path = createImage('photo.png');
    writeBaseline(['photo.png' => baselineEntry($path, 'skip')], workspace().'/branch');

    $this->artisan('check', ['input' => 'photo.png', '--fix' => true, '--skips-from' => 'branch/.glimpse-baseline.json'])
        ->expectsOutputToContain('--skips-from requires the input to be the current working directory or a directory inside it.')
        ->assertExitCode(1);

    expect(file_get_contents($path))->toBe(Images::png());
    Http::assertNothingSent();
});

test('fails cleanly when the path does not exist', function () {
    fakeAnalyze();
    $this->artisan('check', ['input' => '/nope/missing.jpg'])
        ->expectsOutputToContain('File not found: /nope/missing.jpg')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

test('emits a json report when failing', function () {
    fakeAnalyze();
    createImage('photo.png');

    $exitCode = Artisan::call('check', ['input' => workspace(), '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(1)
        ->and($decoded['threshold'])->toEqual(10)
        ->and($decoded['total'])->toBe(1)
        ->and($decoded['needs_optimization'])->toBe(1)
        ->and($decoded['files'][0]['file'])->toBe('photo.png')
        ->and($decoded['files'][0]['format'])->toBe('avif')
        ->and($decoded['files'][0]['saved_percent'])->toBe(81.2)
        ->and($decoded['failed'])->toBe([]);
});

test('emits a json report when passing', function () {
    fakeAnalyze(bestPercent: 3.2);

    createImage('photo.png');

    $exitCode = Artisan::call('check', ['input' => workspace(), '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($decoded['total'])->toBe(1)
        ->and($decoded['needs_optimization'])->toBe(0)
        ->and($decoded['files'])->toBe([]);
});

test('fails when a file cannot be checked', function () {
    fakeAnalyze(bestPercent: 3.2);

    createImage('good.png');
    createImage('bad.png', 'not an image');

    $exitCode = Artisan::call('check', ['input' => workspace()]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('1 file could not be checked:')
        ->and($output)->toContain('bad.png')
        ->and($output)->toContain('Unrecognized image format.');
});

test('passes when the directory contains no images', function () {
    fakeAnalyze();
    mkdir(workspace(), 0755, true);

    $exitCode = Artisan::call('check', ['input' => workspace()]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No images found in');

    Http::assertNothingSent();
});

test('passes when .glimpseignore excludes every offender', function () {
    chdirWorkspace();
    fakeAnalyze();
    createImage('photo.png');
    file_put_contents(workspace().'/.glimpseignore', "*.png\n");

    $exitCode = Artisan::call('check', ['input' => workspace()]);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('No images found in');

    Http::assertNothingSent();
});

test('reports the baseline-skipped count alongside remaining offenders', function () {
    chdirWorkspace();
    fakeAnalyze();
    createImage('photo.png');
    writeBaseline(['covered.png' => baselineEntry(createImage('covered.png'))]);

    $exitCode = Artisan::call('check', ['input' => workspace()]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('1 of 1 image needs optimization')
        ->and($output)->toContain('1 file skipped by baseline.');

    Http::assertSentCount(1);
});

test('the cwd baseline governs a subdirectory scan', function () {
    chdirWorkspace();
    fakeAnalyze();
    $covered = createImage('sub/photo.png');
    writeBaseline(['sub/photo.png' => baselineEntry($covered)]);

    $exitCode = Artisan::call('check', ['input' => workspace().'/sub']);

    expect($exitCode)->toBe(0)
        ->and(Artisan::output())->toContain('The 1 image is covered by the baseline.');

    Http::assertNothingSent();
});

test('a baseline is not picked up from outside the current working directory', function () {
    fakeAnalyze();
    writeBaseline(['photo.png' => baselineEntry(createImage('photo.png'))]);
    chdirWorkspace(workspace().'/elsewhere');

    $exitCode = Artisan::call('check', ['input' => workspace()]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('1 of 1 image needs optimization');

    Http::assertSentCount(1);
});

test('the json report for a fully covered directory is machine readable', function () {
    chdirWorkspace();
    fakeAnalyze();
    writeBaseline(['photo.png' => baselineEntry(createImage('photo.png'))]);

    $exitCode = Artisan::call('check', ['input' => workspace(), '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($decoded['total'])->toBe(0)
        ->and($decoded['needs_optimization'])->toBe(0)
        ->and($decoded['baseline_skipped'])->toBe(1);

    Http::assertNothingSent();
});

test('the json report includes the baseline-skipped count', function () {
    chdirWorkspace();
    fakeAnalyze();
    createImage('photo.png');
    writeBaseline(['covered.png' => baselineEntry(createImage('covered.png'))]);

    $exitCode = Artisan::call('check', ['input' => workspace(), '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(1)
        ->and($decoded['total'])->toBe(1)
        ->and($decoded['baseline_skipped'])->toBe(1);
});

test('fails with an auth error when no token is configured', function () {
    fakeAnalyze();
    putenv('GLIMPSE_TOKEN');

    createImage('photo.png');

    $exitCode = Artisan::call('check', ['input' => workspace()]);

    expect($exitCode)->toBe(1)
        ->and(Artisan::output())->toContain('Not authenticated. Run: glimpse auth');

    Http::assertNothingSent();
});

describe('--fix', function () {
    beforeEach(function () {
        chdirWorkspace();
        Http::preventStrayRequests();
    });

    test('checks every image before optimizing only flagged files with the optimize default', function () {
        $first = createImage('first.jpeg', Images::jpg().'padding');
        $second = createImage('second.jpeg', Images::jpg().'padding');
        $requests = [];

        Http::fake(function (Request $request) use (&$requests) {
            $requests[] = $request->url();

            if (str_ends_with($request->url(), '/analyze')) {
                $response = fakeAnalyzeResponse();
                if (count($requests) === 2) {
                    foreach ($response['data'] as &$estimate) {
                        $estimate['saved_percent'] = 0;
                    }
                }

                return Http::response($response);
            }

            expect(count($requests))->toBe(3)
                ->and($request->data())->not->toHaveKey('quality');

            return Http::response(fakeTransformResponse());
        });

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($report['fixed'])->toBe(['first.jpeg'])
            ->and($report['failed'])->toBe([])
            ->and(file_get_contents($first))->toBe(Images::jpg())
            ->and(file_get_contents($second))->toBe(Images::jpg().'padding')
            ->and(file_exists(baselinePath()))->toBeFalse();
    });

    test('writes the scores of the optimized images to a report', function () {
        fakeAnalyze();
        fakeTransform('optimize', overrides: ['psnr' => 43.75, 'ssimulacra2' => 91.2]);
        mkdir('sub');
        createImage('sub/photo.jpeg', Images::jpg().'padding');

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--report' => 'scores.json', '--json' => true]))->toBe(0)
            ->and(json_decode(Artisan::output(), true))->not->toHaveKeys(['report', 'scores'])
            ->and(json_decode((string) file_get_contents('scores.json'), true))->toBe([
                'version' => 1,
                'images' => [[
                    'file' => 'sub/photo.jpeg',
                    'before' => hash('sha256', Images::jpg().'padding'),
                    'after' => hash('sha256', Images::jpg()),
                    'ssimulacra2' => 91.2,
                    'psnr' => 43.75,
                ]],
            ]);
    });

    test('reports an image that the API did not score', function () {
        fakeAnalyze();
        fakeTransform('optimize');
        createImage('photo.jpeg', Images::jpg().'padding');

        expect(Artisan::call('check', ['input' => 'photo.jpeg', '--fix' => true, '--report' => 'scores.json']))->toBe(0)
            ->and(json_decode((string) file_get_contents('scores.json'), true)['images'][0])
            ->toMatchArray(['file' => 'photo.jpeg', 'ssimulacra2' => null, 'psnr' => null]);
    });

    test('writes an empty report when nothing was optimized', function (bool $withImage) {
        fakeAnalyze(1.0);

        if ($withImage) {
            createImage('photo.jpeg');
        }

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--report' => 'scores.json']))->toBe(0)
            ->and(json_decode((string) file_get_contents('scores.json'), true))->toBe(['version' => 1, 'images' => []]);
    })->with([true, false]);

    test('a report covers its own run only', function () {
        fakeAnalyze();
        fakeTransform('optimize');
        createImage('123', Images::jpg().'padding');

        expect(Artisan::call('check', ['input' => '123', '--fix' => true, '--report' => 'first.json']))->toBe(0)
            ->and(Artisan::call('check', ['input' => '123', '--fix' => true, '--threshold' => '99', '--report' => 'second.json']))->toBe(0)
            ->and(json_decode((string) file_get_contents('first.json'), true)['images'][0]['file'])->toBe('123')
            ->and(json_decode((string) file_get_contents('second.json'), true)['images'])->toBe([]);
    });

    test('leaves out an image that changed again through its other name', function () {
        fakeAnalyze();
        Http::fake(['*/v1/optimize' => Http::sequence()
            ->push(fakeTransformResponse(overrides: ['output' => ['type' => 'BASE64', 'data' => base64_encode(Images::jpg().'x')]]))
            ->push(fakeTransformResponse())]);
        createImage('a.jpeg', Images::jpg().'padding');
        link('a.jpeg', 'b.jpeg');

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--report' => 'scores.json']))->toBe(0);
        $images = json_decode((string) file_get_contents('scores.json'), true)['images'];

        expect(array_column($images, 'file'))->toBe(['b.jpeg'])
            ->and($images[0]['before'])->toBe(hash('sha256', Images::jpg().'x'))
            ->and($images[0]['after'])->toBe(hash_file('sha256', 'b.jpeg'));
    });

    test('never writes the scores into a file that took the place of the report', function () {
        $path = createImage('photo.jpeg', Images::jpg().'padding');
        createImage('other.txt', 'precious');
        Http::fake(function (Request $request) {
            if (str_ends_with($request->url(), '/analyze')) {
                return Http::response(fakeAnalyzeResponse());
            }

            unlink('scores.json');
            symlink('other.txt', 'scores.json');

            return Http::response(fakeTransformResponse());
        });

        expect(Artisan::call('check', ['input' => $path, '--fix' => true, '--report' => 'scores.json']))->toBe(0)
            ->and(file_get_contents('other.txt'))->toBe('precious');
    });

    test('leaves the report of a failed check empty, also when a later one succeeds', function () {
        Http::fake([
            '*/v1/analyze' => Http::sequence()->push(['message' => 'Broken'], 500)->push(fakeAnalyzeResponse()),
            '*/v1/optimize' => Http::response(fakeTransformResponse()),
        ]);
        $path = createImage('photo.jpeg', Images::jpg().'padding');

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--report' => 'scores.json']))->toBe(1)
            ->and(file_get_contents('scores.json'))->toBe('')
            ->and(Artisan::call('check', ['input' => $path, '--fix' => true]))->toBe(0)
            ->and(file_get_contents($path))->toBe(Images::jpg())
            ->and(file_get_contents('scores.json'))->toBe('');
    });

    test('refuses a report that it cannot create, before any request', function (array $options, string $message) {
        Http::fake();
        $path = createImage('photo.jpeg', Images::jpg().'padding');
        file_put_contents('taken.json', 'mine');

        expect(Artisan::call('check', ['input' => '.'] + $options))->toBe(1)
            ->and(Artisan::output())->toContain($message)
            ->and(file_get_contents('taken.json'))->toBe('mine')
            ->and(file_get_contents($path))->toBe(Images::jpg().'padding');
        Http::assertNothingSent();
    })->with([
        'without --fix' => [['--report' => 'scores.json'], '--report requires --fix.'],
        'without a file' => [['--report' => '', '--fix' => true], '--report requires a file.'],
        'the baseline' => [['--report' => './.Glimpse-baseline.json', '--fix' => true], '--report cannot be .glimpse-baseline.json.'],
        'an existing file' => [['--report' => 'taken.json', '--fix' => true], 'The report taken.json already exists.'],
        'a missing directory' => [['--report' => 'no/scores.json', '--fix' => true], 'Could not write the report no/scores.json.'],
    ]);

    test('preserves filenames and updates the baseline so the next scan skips fixed images', function (string $filename) {
        fakeAnalyze();
        fakeTransform('optimize');
        $path = createImage($filename, Images::jpg().'padding');
        writeBaseline();

        expect(Artisan::call('check', ['input' => '.', '--fix' => true]))->toBe(0)
            ->and(file_get_contents($path))->toBe(Images::jpg())
            ->and(baselineFiles())->toBe([$filename => baselineEntry($path, 'optimize')]);

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['baseline_skipped'])->toBe(1)->and($report['fixed'])->toBe([]);
        Http::assertSentCount(2);
    })->with(['photo.jpeg', 'PHOTO.JPG', '-leading.jpeg', 'nested/space and "quote".jpeg', "newline\nimage.jpeg"]);

    test('optimizes the image it flagged, not the one that differs by a backslash', function (string $flagged, string $other) {
        $flaggedPath = createImage($flagged, Images::jpg().'flagged');
        $otherPath = createImage($other, Images::jpg().'other bytes');
        $flaggedSize = filesize($flaggedPath);
        $optimized = [];

        Http::fake(function (Request $request) use ($flaggedSize, &$optimized) {
            if (str_ends_with($request->url(), '/analyze')) {
                $response = fakeAnalyzeResponse();

                foreach ($response['data'] as &$estimate) {
                    $estimate['saved_percent'] = $request['size'] === $flaggedSize ? 50 : 0;
                }

                return Http::response($response);
            }

            $optimized[] = base64_decode($request['input']['data']);

            return Http::response(fakeTransformResponse());
        });

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($report['total'])->toBe(2)
            ->and(array_column($report['files'], 'file'))->toBe([$flagged])
            ->and($report['fixed'])->toBe([$flagged])
            ->and($optimized)->toBe([Images::jpg().'flagged'])
            ->and(file_get_contents($flaggedPath))->toBe(Images::jpg())
            ->and(file_get_contents($otherPath))->toBe(Images::jpg().'other bytes');
    })->with('backslash twins');

    test('leaves a hidden image alone when fixing one that differs by a backslash', function () {
        fakeAnalyze();
        fakeTransform('optimize');
        $found = createImage('assets\\.private.png', Images::jpg().'found');
        $hidden = createImage('assets/.private.png', Images::jpg().'hidden');
        writeBaseline();

        expect(Artisan::call('check', ['input' => '.', '--fix' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('Wrote ./assets\\.private.png ')
            ->and(file_get_contents($found))->toBe(Images::jpg())
            ->and(file_get_contents($hidden))->toBe(Images::jpg().'hidden')
            ->and(baselineFiles())->toBe(['assets\\.private.png' => baselineEntry($found, 'optimize')]);
        Http::assertSentCount(2);
    });

    test('fixes the given image or directory when its own name has a backslash', function (string $input) {
        fakeAnalyze();
        fakeTransform('optimize');
        $path = createImage('my\\assets/photo.jpeg', Images::jpg().'padding');
        $twin = createImage('my/assets/photo.jpeg', Images::jpg().'twin');
        writeBaseline();

        expect(Artisan::call('check', ['input' => $input, '--fix' => true]))->toBe(0)
            ->and(file_get_contents($path))->toBe(Images::jpg())
            ->and(file_get_contents($twin))->toBe(Images::jpg().'twin')
            ->and(baselineFiles())->toBe(['my\\assets/photo.jpeg' => baselineEntry($path, 'optimize')]);
        Http::assertSentCount(2);
    })->with(['my\\assets', './my\\assets/', 'my\\assets/photo.jpeg']);

    test('directory fixes do not read or modify external and ignored symlink targets', function (string $target) {
        fakeAnalyze();
        fakeTransform('optimize');
        $image = createImage('photo.jpeg', Images::jpg().'padding');
        $linked = createImage($target, Images::jpg().'do not touch');
        file_put_contents(workspace().'/.glimpseignore', "ignored/\n");
        symlink($linked, workspace().'/alias.jpeg');
        writeBaseline();

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        expect($report['fixed'])->toBe(['photo.jpeg'])
            ->and(file_get_contents($image))->toBe(Images::jpg())
            ->and(file_get_contents($linked))->toBe(Images::jpg().'do not touch')
            ->and(is_link(workspace().'/alias.jpeg'))->toBeTrue()
            ->and(baselineFiles())->toBe(['photo.jpeg' => baselineEntry($image, 'optimize')]);
        Http::assertSentCount(2);
    })->with(['../outside.jpeg', 'ignored/target.jpeg']);

    test('passes explicit quality to optimize without changing checking estimates', function () {
        fakeAnalyze();
        fakeTransform('optimize');
        $path = createImage();

        $this->artisan('check', ['input' => $path, '--fix' => true, '--quality' => '73'])
            ->expectsOutputToContain('Optimized 1 image.')
            ->assertExitCode(0);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/optimize') && $request['quality'] === 73);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/analyze') && ! array_key_exists('quality', $request->data()));
    });

    test('refuses an image behind an open descriptor before any request', function (string $input, bool $json) {
        createImage('photo.png');
        symlink('/dev/fd/3', workspace().'/alias.png');
        $log = test()->configHome.'/requests.log';

        $process = runInShell('exec "$@" 3<> photo.png', 'png', ['check', $input, '--fix', ...($json ? ['--json'] : [])], ['REQUEST_LOG' => $log]);

        expect($json ? $process->getErrorOutput() : $process->getOutput())
            ->toContain("--fix cannot replace {$input}: it leads to an open file descriptor. Nothing changed.")
            ->and($process->getExitCode())->toBe(1)
            ->and(file_exists($log))->toBeFalse()
            ->and(file_get_contents(workspace().'/photo.png'))->toBe(Images::png())
            ->and(readlink(workspace().'/alias.png'))->toBe('/dev/fd/3')
            ->and(scandir(workspace()))->toBe(['.', '..', 'alias.png', 'photo.png']);
    })->with([
        'a link' => ['alias.png', false],
        'a link, --json' => ['alias.png', true],
        'the descriptor itself' => ['/dev/fd/3', false],
    ]);

    test('still checks an image behind an open descriptor without --fix', function () {
        createImage('photo.png');
        symlink('/dev/fd/3', workspace().'/alias.png');

        $process = runInShell('exec "$@" 3<> photo.png', 'png', ['check', 'alias.png']);

        expect($process->getOutput())->toContain('1 of 1 image needs optimization')
            ->and($process->getExitCode())->toBe(1)
            ->and(file_get_contents(workspace().'/photo.png'))->toBe(Images::png());
    });

    test('fixes an image behind an ordinary link', function () {
        createImage('photo.png');
        symlink('photo.png', workspace().'/alias.png');

        $process = runInShell('exec "$@"', 'png', ['check', 'alias.png', '--fix']);

        expect($process->getExitCode())->toBe(0)
            ->and(file_get_contents(workspace().'/photo.png'))->toBe(str_repeat('R', 5000))
            ->and(is_link(workspace().'/alias.png'))->toBeTrue();
    });

    test('rejects invalid quality and quality without fix before requests', function (array $options, string $message) {
        Http::fake();
        $this->artisan('check', ['input' => createImage()] + $options)
            ->expectsOutputToContain($message)
            ->assertExitCode(1);
        Http::assertNothingSent();
    })->with([
        'non-numeric quality' => [['--fix' => true, '--quality' => 'high'], 'The --quality option must be a number.'],
        'quality without fix' => [['--quality' => '85'], '--quality requires --fix.'],
    ]);

    test('leaves every image untouched if checking any file fails', function () {
        fakeAnalyze();
        $path = createImage('good.png');
        createImage('broken.png', 'broken');
        writeBaseline();

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(1);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['fixed'])->toBe([])
            ->and($report['failed'][0]['file'])->toBe('broken.png')
            ->and(file_get_contents($path))->toBe(Images::png())
            ->and(baselineFiles())->toBe([]);
        Http::assertSentCount(1);
    });

    test('respects ignore rules and the threshold when fixing', function () {
        fakeAnalyze();
        createImage('ignored.png');
        createImage('within-threshold.png');
        file_put_contents(workspace().'/.glimpseignore', 'ignored.png');

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--threshold' => '90', '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['total'])->toBe(1)->and($report['fixed'])->toBe([]);
        Http::assertSentCount(1);
    });

    test('succeeds on an empty directory without making requests', function () {
        Http::fake();
        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        expect($report['total'])->toBe(0)->and($report['fixed'])->toBe([]);
        Http::assertNothingSent();
    });

    test('retries optimization rate limits using the existing retry behavior', function () {
        fakeAnalyze();
        $sleeper = fakeSleeper();
        Http::fake(['*/v1/optimize' => Http::sequence()
            ->push(['message' => 'Too Many Requests'], 429, ['Retry-After' => '2'])
            ->push(fakeTransformResponse())]);

        $this->artisan('check', ['input' => createImage(), '--fix' => true])->assertExitCode(0);
        expect($sleeper->delays)->toBe([2]);
        Http::assertSentCount(3);
    });

    test('stops on an optimization failure and reports earlier successful writes', function () {
        fakeAnalyze();
        Http::fake(['*/v1/optimize' => Http::sequence()
            ->push(fakeTransformResponse())
            ->push(['message' => 'Optimization failed'], 500)]);
        foreach (['a.jpeg', 'b.jpeg', 'c.jpeg'] as $name) {
            createImage($name, Images::jpg().'padding');
        }
        writeBaseline();

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--report' => 'scores.json', '--json' => true]))->toBe(1);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $scores = json_decode((string) file_get_contents('scores.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($report['fixed'])->toBe(['a.jpeg'])
            ->and(array_column($scores['images'], 'file'))->toBe(['a.jpeg'])
            ->and($report['failed'][0]['file'])->toBe('b.jpeg')
            ->and($report['failed'][0]['error'])->toContain('Optimization failed')
            ->and(file_get_contents(workspace().'/a.jpeg'))->toBe(Images::jpg())
            ->and(file_get_contents(workspace().'/b.jpeg'))->toBe(Images::jpg().'padding')
            ->and(file_get_contents(workspace().'/c.jpeg'))->toBe(Images::jpg().'padding')
            ->and(array_keys(baselineFiles()))->toBe(['a.jpeg']);
        Http::assertSentCount(5);
    });
});

describe('--skips-from', function () {
    beforeEach(function () {
        chdirWorkspace();
        Http::preventStrayRequests();
    });

    /**
     * Write the baseline copied from the other branch and return its path.
     */
    function writeSkips(array $files): string
    {
        writeBaseline($files, test()->configHome.'/branch');

        return baselinePath(test()->configHome.'/branch');
    }

    /**
     * Every file under the workspace by relative path, with its bytes.
     */
    function workspaceFiles(): array
    {
        $files = [];

        foreach (File::allFiles(workspace(), hidden: true) as $file) {
            $files[$file->getRelativePathname()] = $file->getContents();
        }

        return $files;
    }

    function checkWithSkips(string $from, array $options = []): int
    {
        return Artisan::call('check', $options + ['input' => '.', '--fix' => true, '--skips-from' => $from]);
    }

    function checkReport(): array
    {
        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    test('keeps an image skipped on the branch when the run starts again from the old baseline', function (bool $hasBaseline) {
        fakeAnalyze();
        fakeTransform('optimize');
        $original = Images::jpg().'keep me';
        $kept = createImage('kept.jpeg', $original);
        $other = createImage('other.jpeg', Images::jpg().'padding');
        $covered = createImage('covered.jpeg', Images::jpg().'covered');
        $old = $hasBaseline ? ['covered.jpeg' => baselineEntry($covered)] : [];
        $hasBaseline ? writeBaseline($old) : unlink($covered);

        // Without the skips the image is flagged and optimized.
        expect(Artisan::call('check', ['input' => '.', '--fix' => true]))->toBe(0)
            ->and(file_get_contents($kept))->toBe(Images::jpg());

        // The branch restores and skips it; the base branch knows nothing.
        file_put_contents($kept, $original);
        file_put_contents($other, Images::jpg().'padding');
        $from = writeSkips($old + ['kept.jpeg' => baselineEntry($kept, 'skip')]);
        $fromBytes = file_get_contents($from);
        $hasBaseline ? writeBaseline($old) : expect(file_exists(baselinePath()))->toBeFalse();

        expect(checkWithSkips($from))->toBe(0);
        $output = Artisan::output();

        expect($output)->toContain("Kept 1 skip from {$from}.")
            ->and($output)->toContain('Optimized 1 image.')
            ->and($output)->toContain($hasBaseline ? '2 files skipped by baseline.' : '1 file skipped by baseline.')
            ->and(file_get_contents($kept))->toBe($original)
            ->and(file_get_contents($other))->toBe(Images::jpg())
            ->and(file_get_contents($from))->toBe($fromBytes)
            ->and(baselineFiles())->toBe($old + [
                'kept.jpeg' => baselineEntry($kept, 'skip'),
                'other.jpeg' => baselineEntry($other, 'optimize'),
            ]);
        // Two analyses and two fixes first, then one of each.
        Http::assertSentCount(6);
    })->with(['with a baseline' => true, 'without a baseline' => false]);

    test('writes the baseline when carrying covers every image', function (bool $hasBaseline) {
        Http::fake();
        $a = createImage('a.png');
        $b = createImage('b.png');
        if ($hasBaseline) {
            writeBaseline();
        }
        $from = writeSkips(['a.png' => baselineEntry($a, 'skip'), 'b.png' => baselineEntry($b, 'skip')]);

        expect(checkWithSkips($from))->toBe(0);
        $output = Artisan::output();

        expect($output)->toContain("Kept 2 skips from {$from}.")
            ->and($output)->toContain('All 2 images are covered by the baseline.')
            ->and(baselineFiles())->toBe(['a.png' => baselineEntry($a, 'skip'), 'b.png' => baselineEntry($b, 'skip')]);
        Http::assertNothingSent();
    })->with(['with a baseline' => true, 'without a baseline' => false]);

    test('writes the baseline when no remaining image is flagged', function () {
        fakeAnalyze(bestPercent: 3.2);
        $kept = createImage('kept.png');
        createImage('fine.png');
        $from = writeSkips(['kept.png' => baselineEntry($kept, 'skip')]);

        expect(checkWithSkips($from, ['--json' => true]))->toBe(0);
        $report = checkReport();

        expect($report['total'])->toBe(1)
            ->and($report['needs_optimization'])->toBe(0)
            ->and($report['baseline_skipped'])->toBe(1)
            ->and($report['kept_skips'])->toBe(1)
            ->and(baselineFiles())->toBe(['kept.png' => baselineEntry($kept, 'skip')]);
        Http::assertSentCount(1);
    });

    test('carries nothing from an entry that is not a matching skip of a scanned image', function (Closure $arrange) {
        fakeAnalyze(bestPercent: 3.2);
        createImage('photo.png');
        $from = writeSkips($arrange());
        $before = workspaceFiles();

        expect(checkWithSkips($from, ['input' => is_dir('sub') ? 'sub' : '.']))->toBe(0)
            ->and(Artisan::output())->not->toContain('Kept')
            ->and(workspaceFiles())->toBe($before)
            ->and(file_exists(baselinePath()))->toBeFalse();
        Http::assertSentCount(1);
    })->with([
        'analyze' => [fn () => ['photo.png' => baselineEntry(workspace().'/photo.png', 'analyze')]],
        'optimize' => [fn () => ['photo.png' => baselineEntry(workspace().'/photo.png', 'optimize')]],
        'skip in another case' => [fn () => ['photo.png' => baselineEntry(workspace().'/photo.png', 'SKIP')]],
        'changed bytes of the same size' => [function () {
            $entry = baselineEntry(createImage('photo.png', strrev(Images::png())), 'skip');
            createImage('photo.png');

            return ['photo.png' => $entry];
        }],
        'different size' => [fn () => ['photo.png' => ['size' => 71] + baselineEntry(workspace().'/photo.png', 'skip')]],
        'missing file' => [function () {
            $entry = baselineEntry(createImage('gone.png'), 'skip');
            unlink(workspace().'/gone.png');

            return ['gone.png' => $entry];
        }],
        'ignored file' => [function () {
            file_put_contents(workspace().'/.glimpseignore', "ignored.png\n");

            return ['ignored.png' => baselineEntry(createImage('ignored.png'), 'skip')];
        }],
        'file outside the scan directory' => [function () {
            createImage('sub/inside.png');

            return ['photo.png' => baselineEntry(workspace().'/photo.png', 'skip')];
        }],
        'no entries' => [fn () => []],
    ]);

    test('does not need the baseline lock when there is nothing to carry', function () {
        fakeAnalyze(bestPercent: 3.2);
        createImage('photo.png');
        writeBaseline();
        $from = writeSkips([]);
        $before = workspaceFiles();
        $lock = fopen(baselinePath(), 'r+');
        flock($lock, LOCK_EX);

        try {
            expect(checkWithSkips($from, ['--json' => true]))->toBe(0)
                ->and(checkReport()['kept_skips'])->toBe(0)
                ->and(workspaceFiles())->toBe($before);
        } finally {
            fclose($lock);
        }
    });

    test('leaves the baseline alone when it already covers the skipped image', function () {
        fakeAnalyze(bestPercent: 3.2);
        $path = createImage('photo.png');
        createImage('fine.png');
        // Formatted unlike a save would, so any rewrite shows.
        file_put_contents(baselinePath(), json_encode(['files' => ['photo.png' => baselineEntry($path, 'optimize')]]));
        $before = workspaceFiles();
        $from = writeSkips(['photo.png' => baselineEntry($path, 'skip')]);

        expect(checkWithSkips($from))->toBe(0)
            ->and(Artisan::output())->toContain('1 file skipped by baseline.')->not->toContain('Kept')
            ->and(workspaceFiles())->toBe($before);
        Http::assertSentCount(1);
    });

    test('keeps covering entries and replaces a stale one while carrying', function () {
        Http::fake();
        $covered = createImage('covered.png');
        $stale = createImage('stale.png', 'old bytes');
        writeBaseline(['covered.png' => baselineEntry($covered, 'optimize'), 'stale.png' => baselineEntry($stale, 'optimize')]);
        createImage('stale.png');
        $from = writeSkips(['covered.png' => baselineEntry($covered, 'skip'), 'stale.png' => baselineEntry($stale, 'skip')]);

        expect(checkWithSkips($from))->toBe(0)
            ->and(Artisan::output())->toContain('Kept 1 skip from')
            ->and(baselineFiles())->toBe(['covered.png' => baselineEntry($covered, 'optimize'), 'stale.png' => baselineEntry($stale, 'skip')]);
        Http::assertNothingSent();
    });

    test('a subdirectory scan matches and records keys relative to the working directory', function (string $input) {
        Http::fake();
        $path = createImage('assets/img/photo.png');
        $outside = createImage('photo.png');
        $from = writeSkips(['assets/img/photo.png' => baselineEntry($path, 'skip'), 'photo.png' => baselineEntry($outside, 'skip')]);

        expect(checkWithSkips($from, ['input' => $input]))->toBe(0)
            ->and(baselineFiles())->toBe(['assets/img/photo.png' => baselineEntry($path, 'skip')]);
        Http::assertNothingSent();
    })->with(['assets', './assets/', 'assets/img']);

    test('a second identical run changes nothing', function () {
        fakeAnalyze();
        fakeTransform('optimize');
        $kept = createImage('kept.jpeg', Images::jpg().'keep me');
        createImage('other.jpeg', Images::jpg().'padding');
        $from = writeSkips(['kept.jpeg' => baselineEntry($kept, 'skip')]);

        expect(checkWithSkips($from))->toBe(0);
        $after = workspaceFiles();
        Artisan::output();

        expect(checkWithSkips($from))->toBe(0)
            ->and(Artisan::output())->not->toContain('Kept')
            ->and(workspaceFiles())->toBe($after);
        Http::assertSentCount(2);
    });

    test('saves the skips after checking and before optimizing', function () {
        $kept = createImage('kept.jpeg', Images::jpg().'keep me');
        createImage('other.jpeg', Images::jpg().'padding');
        $from = writeSkips(['kept.jpeg' => baselineEntry($kept, 'skip')]);
        $recorded = [];

        Http::fake(function (Request $request) use (&$recorded) {
            $recorded[basename($request->url())] = file_exists(baselinePath()) ? array_keys(baselineFiles()) : null;

            return str_ends_with($request->url(), '/analyze')
                ? Http::response(fakeAnalyzeResponse())
                : Http::response(['message' => 'Optimization failed'], 500);
        });

        expect(checkWithSkips($from, ['--json' => true]))->toBe(1)
            ->and($recorded)->toBe(['analyze' => null, 'optimize' => ['kept.jpeg']])
            ->and(checkReport()['kept_skips'])->toBe(1)
            ->and(baselineFiles())->toBe(['kept.jpeg' => baselineEntry($kept, 'skip')]);
    });

    test('changes nothing when checking a file fails', function () {
        fakeAnalyze();
        $kept = createImage('kept.png');
        createImage('good.png');
        createImage('broken.png', 'broken');
        $from = writeSkips(['kept.png' => baselineEntry($kept, 'skip')]);
        $before = workspaceFiles();

        expect(checkWithSkips($from, ['--json' => true]))->toBe(1)
            ->and(checkReport()['kept_skips'])->toBe(0)
            ->and(workspaceFiles())->toBe($before)
            ->and(checkWithSkips($from))->toBe(1)
            ->and(Artisan::output())->toContain('1 file could not be checked:')->not->toContain('Kept')
            ->and(workspaceFiles())->toBe($before);
    });

    test('changes nothing when checking aborts', function () {
        Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);
        $kept = createImage('kept.png');
        createImage('other.png');
        $from = writeSkips(['kept.png' => baselineEntry($kept, 'skip')]);
        $before = workspaceFiles();

        expect(checkWithSkips($from))->toBe(1)
            ->and(workspaceFiles())->toBe($before);
        Http::assertSentCount(1);
    });

    test('keeps entries another process wrote while checking', function (bool $hasBaseline) {
        $kept = createImage('kept.png');
        $other = createImage('other.png');
        $theirs = ['elsewhere.png' => baselineEntry($other, 'convert')];
        if ($hasBaseline) {
            writeBaseline();
        }
        $from = writeSkips(['kept.png' => baselineEntry($kept, 'skip')]);

        Http::fake(function () use ($theirs) {
            writeBaseline($theirs);

            return Http::response(fakeAnalyzeResponse());
        });

        expect(checkWithSkips($from, ['--threshold' => '90']))->toBe(0)
            ->and(baselineFiles())->toBe($theirs + ['kept.png' => baselineEntry($kept, 'skip')]);
    })->with(['with a baseline' => true, 'without a baseline' => false]);

    test('writes nothing for a skip another process recorded while checking', function () {
        $kept = createImage('kept.jpeg', Images::jpg().'keep me');
        $other = createImage('other.jpeg', Images::jpg().'padding');
        $theirs = ['kept.jpeg' => baselineEntry($kept, 'analyze')];
        $from = writeSkips(['kept.jpeg' => baselineEntry($kept, 'skip')]);

        Http::fake(function (Request $request) use ($theirs) {
            if (str_ends_with($request->url(), '/analyze')) {
                writeBaseline($theirs);

                return Http::response(fakeAnalyzeResponse());
            }

            return Http::response(fakeTransformResponse());
        });

        expect(checkWithSkips($from))->toBe(0)
            ->and(Artisan::output())->not->toContain('Kept')
            // The optimize step could take its own lock, so ours was released.
            ->and(baselineFiles())->toBe($theirs + ['other.jpeg' => baselineEntry($other, 'optimize')]);
    });

    test('still records the other skips when another process recorded one while checking', function () {
        $a = createImage('a.png');
        $b = createImage('b.png');
        createImage('fine.png');
        $from = writeSkips(['a.png' => baselineEntry($a, 'skip'), 'b.png' => baselineEntry($b, 'skip')]);

        Http::fake(function () use ($a) {
            writeBaseline(['a.png' => baselineEntry($a, 'analyze')]);

            return Http::response(fakeAnalyzeResponse());
        });

        expect(checkWithSkips($from, ['--threshold' => '90', '--json' => true]))->toBe(0);
        $report = checkReport();

        expect($report['kept_skips'])->toBe(1)
            ->and($report['baseline_skipped'])->toBe(2)
            ->and(baselineFiles())->toBe(['a.png' => baselineEntry($a, 'analyze'), 'b.png' => baselineEntry($b, 'skip')]);
        Http::assertSentCount(1);
    });

    test('optimizes nothing when the skips cannot be saved', function (bool $hasBaseline, string $message) {
        fakeAnalyze();
        fakeTransform('optimize');
        $kept = createImage('kept.jpeg', Images::jpg().'keep me');
        createImage('other.jpeg', Images::jpg().'padding');
        $from = writeSkips(['kept.jpeg' => baselineEntry($kept, 'skip')]);
        $lock = null;

        if ($hasBaseline) {
            writeBaseline();
            $lock = fopen(baselinePath(), 'r+');
            flock($lock, LOCK_EX);
        } else {
            chmod(workspace(), 0555);
        }

        $before = workspaceFiles();

        try {
            expect(checkWithSkips($from))->toBe(1)
                ->and(Artisan::output())->toContain(getcwd().'/.glimpse-baseline.json'.$message)
                ->and(workspaceFiles())->toBe($before);
        } finally {
            $lock === null ? chmod(workspace(), 0755) : fclose($lock);
        }

        Http::assertSentCount(1);
    })->with([
        'locked by another process' => [true, ' is locked by another glimpse process.'],
        'directory not writable' => [false, '.'],
    ]);

    test('refuses a symlinked baseline only when there is something to save', function () {
        fakeAnalyze(bestPercent: 3.2);
        $kept = createImage('kept.png');
        createImage('other.png');
        writeBaseline([], test()->configHome.'/shared');
        symlink(baselinePath(test()->configHome.'/shared'), baselinePath());
        $from = writeSkips(['kept.png' => baselineEntry($kept, 'skip')]);
        $before = workspaceFiles();

        expect(checkWithSkips($from))->toBe(1)
            ->and(trim(Artisan::output()))->toBe('The baseline must not be a symlink. Nothing changed.')
            ->and(is_link(baselinePath()))->toBeTrue()
            ->and(workspaceFiles())->toBe($before);
        Http::assertNothingSent();

        expect(checkWithSkips(writeSkips([])))->toBe(0)
            ->and(is_link(baselinePath()))->toBeTrue()
            ->and(workspaceFiles())->toBe($before);
    });

    test('refuses a symlinked baseline in the working directory when scanning a subdirectory', function () {
        Http::fake();
        $path = createImage('assets/photo.png');
        createImage('assets/other.png');
        writeBaseline([], test()->configHome.'/shared');
        symlink(baselinePath(test()->configHome.'/shared'), baselinePath());
        $from = writeSkips(['assets/photo.png' => baselineEntry($path, 'skip')]);

        expect(checkWithSkips($from, ['input' => 'assets']))->toBe(1)
            ->and(trim(Artisan::output()))->toBe('The baseline must not be a symlink. Nothing changed.')
            ->and(is_link(baselinePath()))->toBeTrue()
            ->and(baselineFiles())->toBe([]);
        Http::assertNothingSent();
    });

    test('refuses a baseline that became a symlink while checking', function () {
        $kept = createImage('kept.jpeg', Images::jpg().'keep me');
        $other = createImage('other.jpeg', Images::jpg().'padding');
        writeBaseline([], test()->configHome.'/shared');
        $target = baselinePath(test()->configHome.'/shared');
        $before = file_get_contents($target);
        $from = writeSkips(['kept.jpeg' => baselineEntry($kept, 'skip')]);

        Http::fake(function (Request $request) use ($target) {
            if (str_ends_with($request->url(), '/analyze')) {
                symlink($target, baselinePath());

                return Http::response(fakeAnalyzeResponse());
            }

            return Http::response(fakeTransformResponse());
        });

        expect(checkWithSkips($from))->toBe(1)
            ->and(Artisan::output())->toContain('The baseline must not be a symlink. Nothing changed.')->not->toContain('Kept')
            ->and(is_link(baselinePath()))->toBeTrue()
            ->and(readlink(baselinePath()))->toBe($target)
            ->and(file_get_contents($target))->toBe($before)
            ->and(file_get_contents($kept))->toBe(Images::jpg().'keep me')
            ->and(file_get_contents($other))->toBe(Images::jpg().'padding');
        Http::assertSentCount(1);
    });

    test('refuses a file it cannot use before any request', function (Closure $arrange, string $message) {
        Http::fake();
        createImage('photo.png');
        writeBaseline();
        $before = workspaceFiles();
        $from = test()->configHome.'/skips.json';
        $arrange($from);

        expect(checkWithSkips($from))->toBe(1)
            ->and(trim(Artisan::output()))->toBe(sprintf($message, $from))
            ->and(workspaceFiles())->toBe($before);
        Http::assertNothingSent();
    })->with([
        'missing' => [fn (string $from) => null, 'Could not read %s.'],
        'unreadable' => [function (string $from) {
            file_put_contents($from, '{"files": {}}');
            chmod($from, 0000);
        }, 'Could not read %s.'],
        'a directory' => [fn (string $from) => mkdir($from), 'Could not read %s.'],
        'empty' => [fn (string $from) => file_put_contents($from, ''), '%s is empty: expected a JSON object with a "files" object.'],
        'only whitespace' => [fn (string $from) => file_put_contents($from, " \n\n"), '%s is empty: expected a JSON object with a "files" object.'],
        'malformed' => [fn (string $from) => file_put_contents($from, '{nope'), 'Malformed %s: expected a JSON object with a "files" object.'],
        'malformed entry' => [
            fn (string $from) => file_put_contents($from, '{"files": {"photo.png": {"size": 70, "via": "skip"}}}'),
            'Malformed %s: every entry needs an integer "size", a string "xxh128", and a string "via".',
        ],
    ]);

    test('keeps only the named one of two images that differ by a backslash', function (string $kept, string $other) {
        fakeAnalyze();
        fakeTransform('optimize');
        $keptPath = createImage($kept, Images::jpg().'keep me');
        $otherPath = createImage($other, Images::jpg().'padding');
        $from = writeSkips([$kept => baselineEntry($keptPath, 'skip')]);

        expect(checkWithSkips($from, ['--json' => true]))->toBe(0);
        $report = checkReport();

        expect($report['kept_skips'])->toBe(1)
            ->and($report['fixed'])->toBe([$other])
            ->and(file_get_contents($keptPath))->toBe(Images::jpg().'keep me')
            ->and(file_get_contents($otherPath))->toBe(Images::jpg())
            ->and(baselineFiles())->toEqual([
                $kept => baselineEntry($keptPath, 'skip'),
                $other => baselineEntry($otherPath, 'optimize'),
            ]);
        Http::assertSentCount(2);
    })->with('backslash twins');

    test('refuses options and inputs it cannot work with before any request', function (array $arguments, string $message) {
        Http::fake();
        $path = createImage('sub/photo.png');
        createImage('../outside/photo.png');
        $from = writeSkips(['sub/photo.png' => baselineEntry($path, 'skip')]);
        $before = workspaceFiles();

        expect(Artisan::call('check', $arguments + ['input' => '.', '--skips-from' => $from]))->toBe(1)
            ->and(trim(Artisan::output()))->toBe($message)
            ->and(workspaceFiles())->toBe($before);
        Http::assertNothingSent();
    })->with([
        'without --fix' => [[], '--skips-from requires --fix.'],
        'a single file' => [
            ['--fix' => true, 'input' => 'sub/photo.png'],
            '--skips-from requires the input to be the current working directory or a directory inside it.',
        ],
        'a directory outside the working directory' => [
            ['--fix' => true, 'input' => '../outside'],
            '--skips-from requires the input to be the current working directory or a directory inside it.',
        ],
        'an empty value' => [['--fix' => true, '--skips-from' => ''], '--skips-from requires a file.'],
        'no value' => [['--fix' => true, '--skips-from' => null], '--skips-from requires a file.'],
    ]);

    test('the json report has the count only when the option is given', function () {
        Http::fake();
        $path = createImage('photo.png');
        $from = writeSkips(['photo.png' => baselineEntry($path, 'skip')]);

        expect(checkWithSkips($from, ['--json' => true]))->toBe(0);
        $report = checkReport();
        expect($report)->toHaveKey('kept_skips', 1)
            ->and($report['baseline_skipped'])->toBe(1);

        expect(Artisan::call('check', ['input' => '.', '--fix' => true, '--json' => true]))->toBe(0);
        $without = checkReport();
        unset($report['kept_skips']);
        expect($without)->toBe($report);
        Http::assertNothingSent();
    });
});
