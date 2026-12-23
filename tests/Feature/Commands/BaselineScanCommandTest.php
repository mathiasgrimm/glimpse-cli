<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Fixtures\Images;

/**
 * The baseline behavior analyze and check share: both scans run through
 * the same partition logic, so these contract tests run against each
 * command, asserting exit codes and API traffic. Command-specific output,
 * JSON shapes, and --update-baseline semantics stay in the per-command
 * test files.
 */
beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');

    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);
});

test('passes without touching the API when the baseline covers every image', function (string $command) {
    chdirWorkspace();
    writeBaseline(['photo.png' => baselineEntry(createImage('photo.png'))]);

    expect(Artisan::call($command, ['input' => workspace()]))->toBe(0)
        ->and(Artisan::output())->toContain('The 1 image is covered by the baseline.');

    Http::assertNothingSent();
})->with(['analyze', 'check']);

test('a baselined file whose content changed re-enters the scan', function (string $command, int $exitCode) {
    chdirWorkspace();
    $path = createImage('photo.png');
    $entry = baselineEntry($path);
    $entry['xxh128'] = 'stale';
    writeBaseline(['photo.png' => $entry]);

    expect(Artisan::call($command, ['input' => workspace()]))->toBe($exitCode);

    Http::assertSentCount(1);
})->with([
    'analyze reports it again' => ['analyze', 0],
    'check flags the offender again' => ['check', 1],
]);

test('an explicit single file is processed even when baselined', function (string $command, int $exitCode) {
    chdirWorkspace();
    $path = createImage('photo.png');
    writeBaseline(['photo.png' => baselineEntry($path)]);

    expect(Artisan::call($command, ['input' => $path]))->toBe($exitCode);

    Http::assertSentCount(1);
})->with([
    'analyze processes it' => ['analyze', 0],
    'check flags the offender' => ['check', 1],
]);

test('a malformed baseline fails loudly before any HTTP request', function (string $command) {
    chdirWorkspace();
    createImage('photo.png');
    writeMalformedBaseline();

    $this->artisan($command, ['input' => workspace()])
        ->expectsOutputToContain('Malformed')
        ->assertExitCode(1);

    Http::assertNothingSent();
})->with(['analyze', 'check']);

test('a baseline entry covers only the one of two images that has its exact name', function (string $command, string $covered, string $other) {
    chdirWorkspace();
    $entry = baselineEntry(createImage($covered, Images::jpg().'covered'));
    createImage($other, Images::jpg().'other');
    writeBaseline([$covered => $entry]);

    Artisan::call($command, ['input' => '.', '--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report['baseline_skipped'])->toBe(1)
        ->and(array_column($report['files'], 'file'))->toBe([$other]);
    Http::assertSentCount(1);
})->with(['analyze', 'check'])->with('backslash twins');

test('an entry recorded for a backslash name under a slash name covers nothing', function (string $command) {
    chdirWorkspace();
    createImage('assets/photo.jpeg', Images::jpg().'nested');
    $path = createImage('assets\\photo.jpeg', Images::jpg().'root');
    writeBaseline(['assets/photo.jpeg' => baselineEntry($path)]);

    Artisan::call($command, ['input' => '.', '--json' => true]);

    expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['baseline_skipped'])->toBe(0);
    Http::assertSentCount(2);
})->with(['analyze', 'check']);

test('a working directory with a backslash in its name uses its own baseline', function (string $command) {
    $entry = baselineEntry(createImage('my\\project/photo.png'));
    writeBaseline(['photo.png' => $entry], workspace().'/my\\project');
    writeBaseline([], workspace().'/my/project');
    chdirWorkspace(workspace().'/my\\project');

    expect(Artisan::call($command, ['input' => '.']))->toBe(0)
        ->and(Artisan::output())->toContain('The 1 image is covered by the baseline.');
    Http::assertNothingSent();
})->with(['analyze', 'check']);

test('a working directory whose name ends in a backslash does not use the baseline of its sibling', function (string $command) {
    $covered = createImage('project\\/covered.png');
    createImage('project\\/new.png', Images::jpg());
    writeBaseline(['covered.png' => baselineEntry($covered)], workspace().'/project\\');
    writeBaseline(['new.png' => baselineEntry(createImage('project/new.png', Images::jpg()))], workspace().'/project');
    chdirWorkspace(workspace().'/project\\');

    Artisan::call($command, ['input' => '.', '--json' => true]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($report['baseline_skipped'])->toBe(1)
        ->and(array_column($report['files'], 'file'))->toBe(['new.png']);
    Http::assertSentCount(1);
})->with(['analyze', 'check']);
