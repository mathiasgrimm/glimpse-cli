<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Images;

beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');
});

test('optimizes and writes a .optimized output next to the input', function () {
    fakeTransform('optimize');

    $input = createImage('photo.png');
    $expectedOutput = dirname($input).'/photo.optimized.jpg';

    $this->artisan('optimize', ['input' => $input, '--quality' => '70'])
        ->expectsOutputToContain("Wrote {$expectedOutput}")
        ->assertExitCode(0);

    expect(file_get_contents($expectedOutput))->toBe(Images::jpg());

    Http::assertSent(fn (Request $request) => $request['quality'] === 70);
});

test('appends the psnr to the summary when the API reports one', function () {
    fakeTransform('optimize', 'jpg', ['psnr' => 43.75]);

    $input = createImage('photo.png');
    $expectedOutput = dirname($input).'/photo.optimized.jpg';

    $this->artisan('optimize', ['input' => $input])
        ->expectsOutputToContain("Wrote {$expectedOutput} (image/jpeg, ".strlen(Images::jpg()).' B, 1280x720, PSNR 43.75 dB)')
        ->assertExitCode(0);
});

test('reports the SSIMULACRA2 score in both outputs', function () {
    fakeTransform('optimize', 'jpg', ['psnr' => 43.75, 'ssimulacra2' => 91.2]);

    $this->artisan('optimize', ['input' => createImage('photo.png')])
        ->expectsOutputToContain('1280x720, PSNR 43.75 dB, SSIMULACRA2 91.20)')
        ->assertExitCode(0);

    expect(Artisan::call('optimize', ['input' => createImage('other.png'), '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toMatchArray(['psnr' => 43.75, 'ssimulacra2' => 91.2]);
});

test('--in-place overwrites the input file without --force', function () {
    fakeTransform('optimize', 'png');

    $input = createImage('photo.png');

    $this->artisan('optimize', ['input' => $input, '--in-place' => true])
        ->expectsOutputToContain("Wrote {$input}")
        ->assertExitCode(0);

    expect(file_get_contents($input))->toBe(Images::jpg())
        ->and(file_exists(dirname($input).'/photo.optimized.png'))->toBeFalse();
});

test('--in-place records the overwritten input with its new content', function () {
    chdirWorkspace();
    fakeTransform('optimize', 'png');

    $input = createImage('photo.png');
    writeBaseline();

    $this->artisan('optimize', ['input' => $input, '--in-place' => true])
        ->assertExitCode(0);

    expect(baselineFiles())->toBe([
        'photo.png' => baselineEntry($input, 'optimize'),
    ]);
});

test('rejects a non-numeric quality before any HTTP request', function () {
    Http::fake();

    $this->artisan('optimize', ['input' => createImage(), '--quality' => 'high'])
        ->expectsOutputToContain('The --quality option must be a number.')
        ->assertExitCode(1);

    Http::assertNothingSent();
});

test('explicit same-path output keeps noncanonical filenames and updates the baseline', function (string $filename) {
    chdirWorkspace();
    fakeTransform('optimize', 'jpg');
    $input = createImage($filename, Images::jpg().'padding');
    writeBaseline();

    $this->artisan('optimize', [
        'input' => './'.$filename,
        '--output' => './'.$filename,
        '--quality' => '85',
        '--force' => true,
    ])->assertExitCode(0);

    expect(scandir(workspace()))->toContain($filename)
        ->and(file_get_contents($input))->toBe(Images::jpg())
        ->and(baselineFiles())->toBe([$filename => baselineEntry($input, 'optimize')]);
    Http::assertSent(fn (Request $request): bool => $request['quality'] === 85);
})->with(['photo.jpeg', 'PHOTO.JPG', '-leading.jpeg']);

test('records only the optimized one of two images that differ by a backslash', function (string $name, string $twin) {
    chdirWorkspace();
    fakeTransform('optimize', 'jpg');
    $input = createImage($name, Images::jpg().'padding');
    $twinEntry = baselineEntry(createImage($twin, Images::jpg().'twin'));
    writeBaseline([$twin => $twinEntry]);

    $this->artisan('optimize', ['input' => $name, '--output' => $name, '--force' => true])->assertExitCode(0);

    expect(file_get_contents($input))->toBe(Images::jpg())
        ->and(file_get_contents(workspace().'/'.$twin))->toBe(Images::jpg().'twin')
        ->and(baselineFiles())->toEqual([$name => baselineEntry($input, 'optimize'), $twin => $twinEntry]);
})->with('backslash twins');

test('records a source with a backslash in its name next to its output', function () {
    chdirWorkspace();
    fakeTransform('optimize', 'jpg');
    $input = createImage('assets\\photo.jpeg', Images::jpg().'padding');
    createImage('assets/photo.jpeg', Images::jpg().'twin');
    writeBaseline();

    $this->artisan('optimize', ['input' => 'assets\\photo.jpeg'])->assertExitCode(0);

    expect(baselineFiles())->toBe([
        'assets\\photo.jpeg' => baselineEntry($input, 'optimize'),
        'assets\\photo.optimized.jpg' => baselineEntry(workspace().'/assets\\photo.optimized.jpg', 'optimize'),
    ]);
});

test('ignore rules for a directory do not stop recording an image that differs by a backslash', function () {
    chdirWorkspace();
    fakeTransform('optimize', 'jpg');
    createImage('assets\\photo.jpeg', Images::jpg().'padding');
    writeBaseline();
    file_put_contents(workspace().'/.glimpseignore', "assets/\n");

    $this->artisan('optimize', ['input' => 'assets\\photo.jpeg'])->assertExitCode(0);

    expect(array_keys(baselineFiles()))->toBe(['assets\\photo.jpeg', 'assets\\photo.optimized.jpg']);
});
