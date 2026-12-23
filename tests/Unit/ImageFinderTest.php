<?php

use MathiasGrimm\GlimpseCli\Support\ImageFinder;

test('finds image files recursively, sorted by pathname', function () {
    createImage('zebra.png');
    createImage('albums/summer/beach.jpg');
    createImage('albums/cover.webp');

    expect((new ImageFinder)->find(workspace()))->toBe([
        workspace().'/albums/cover.webp',
        workspace().'/albums/summer/beach.jpg',
        workspace().'/zebra.png',
    ]);
});

test('filters by image extension, case-insensitively', function () {
    createImage('photo.JPG');
    createImage('scan.jpeg');
    createImage('notes.txt', 'not an image');
    createImage('report.pdf', 'not an image');

    expect((new ImageFinder)->find(workspace()))->toBe([
        workspace().'/photo.JPG',
        workspace().'/scan.jpeg',
    ]);
});

test('skips dot-directories and dot-files', function () {
    createImage('photo.png');
    createImage('.git/logo.png');
    createImage('._photo.jpg');

    expect((new ImageFinder)->find(workspace()))->toBe([workspace().'/photo.png']);
});

test('skips symlinked directories and image files', function () {
    createImage('photo.png');
    $outside = createImage('../outside/linked.png');

    symlink(dirname($outside), workspace().'/storage');
    symlink($outside, workspace().'/alias.png');

    expect((new ImageFinder)->find(workspace()))->toBe([
        workspace().'/photo.png',
    ]);
});

test('returns an empty list for a directory with no images', function () {
    createImage('readme.md', 'text');

    expect((new ImageFinder)->find(workspace()))->toBe([]);
});

test('excludes files matching .glimpseignore patterns', function () {
    chdirWorkspace();
    createImage('photo.png');
    createImage('logo.webp');
    createImage('albums/cover.webp');

    file_put_contents(workspace().'/.glimpseignore', "*.webp\n");

    expect((new ImageFinder)->find(workspace()))->toBe([workspace().'/photo.png']);
});

test('prunes directories matching .glimpseignore patterns', function () {
    chdirWorkspace();
    createImage('photo.png');
    createImage('vendor/package/logo.png');

    file_put_contents(workspace().'/.glimpseignore', "vendor/\n");

    expect((new ImageFinder)->find(workspace()))->toBe([workspace().'/photo.png']);
});

test('negated .glimpseignore patterns re-include files', function () {
    chdirWorkspace();
    createImage('logo.webp');
    createImage('albums/cover.webp');

    file_put_contents(workspace().'/.glimpseignore', "*.webp\n!albums/cover.webp\n");

    expect((new ImageFinder)->find(workspace()))->toBe([workspace().'/albums/cover.webp']);
});

test('the cwd ignore file governs a subdirectory scan with cwd-relative patterns', function () {
    chdirWorkspace();
    createImage('assets/a.png');
    createImage('assets/generated/b.png');

    file_put_contents(workspace().'/.glimpseignore', "assets/generated/\n");

    expect((new ImageFinder)->find(workspace().'/assets'))->toBe([workspace().'/assets/a.png']);
});

test('an ignore file in the scanned directory is not consulted when running from elsewhere', function () {
    createImage('photo.png');
    file_put_contents(workspace().'/.glimpseignore', "*.png\n");
    chdirWorkspace(test()->configHome.'/elsewhere');

    expect((new ImageFinder)->find(workspace()))->toBe([workspace().'/photo.png']);
});

test('scans normally without a .glimpseignore file', function () {
    createImage('photo.png');
    createImage('albums/cover.webp');

    expect((new ImageFinder)->find(workspace()))->toBe([
        workspace().'/albums/cover.webp',
        workspace().'/photo.png',
    ]);
});

test('ignore rules apply to a name with a backslash as it is on disk', function (string $rule, array $found) {
    chdirWorkspace();
    createImage('assets/photo.png');
    createImage('assets\\photo.png');
    createImage('\\photo.png');
    createImage('photo.png');

    file_put_contents(workspace().'/.glimpseignore', $rule.PHP_EOL);

    expect((new ImageFinder)->find('.'))->toBe($found);
})->with([
    'the directory' => ['assets/', ['./\\photo.png', './assets\\photo.png', './photo.png']],
    'the file in the directory' => ['/assets/photo.png', ['./\\photo.png', './assets\\photo.png', './photo.png']],
    'the name with a backslash' => ['/assets?photo.png', ['./\\photo.png', './assets/photo.png', './photo.png']],
    'the file in the root' => ['/photo.png', ['./\\photo.png', './assets/photo.png', './assets\\photo.png']],
    'the name with a leading backslash' => ['/?photo.png', ['./assets/photo.png', './assets\\photo.png', './photo.png']],
]);

test('ignore rules apply inside a directory with a backslash in its name', function () {
    chdirWorkspace();
    createImage('vendor/logo.png');
    createImage('vendor\\own/logo.png');
    createImage('vendor\\own/skip.png');

    file_put_contents(workspace().'/.glimpseignore', "vendor/\nvendor?own/skip.png\n");

    expect((new ImageFinder)->find('.'))->toBe(['./vendor\\own/logo.png'])
        ->and((new ImageFinder)->find('vendor\\own'))->toBe(['vendor\\own/logo.png']);
});
