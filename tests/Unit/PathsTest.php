<?php

use MathiasGrimm\GlimpseCli\Support\Paths;

test('normalize rewrites backslashes only where they separate directories', function () {
    expect(Paths::normalize('C:\\scan\\root/sub\\a.png', '\\'))->toBe('C:/scan/root/sub/a.png')
        ->and(Paths::normalize('sub/a.png', '\\'))->toBe('sub/a.png')
        ->and(Paths::normalize('/scan/sub\\a.png', '/'))->toBe('/scan/sub\\a.png')
        ->and(Paths::normalize('/scan/sub\\a.png'))->toBe('/scan/sub\\a.png');
});

test('root is the current working directory, whatever its name', function (string $directory) {
    chdirWorkspace(workspace().$directory);

    expect(Paths::root())->toBe(realpath(workspace()).$directory);
})->with(['', '/my\\project', '/project\\']);

test('canonical keeps a backslash in the name of a directory, existing or not', function () {
    chdirWorkspace(workspace().'/my\\project');

    expect(Paths::canonical('.'))->toBe(realpath(workspace()).'/my\\project')
        ->and(Paths::canonical('/no/such\\directory/'))->toBe('/no/such\\directory')
        ->and(Paths::canonical('/no/such\\/'))->toBe('/no/such\\');
});

test('contains accepts only paths strictly inside the directory', function () {
    expect(Paths::contains('/scan/root', '/scan/root/a.png'))->toBeTrue()
        ->and(Paths::contains('/scan/root/', '/scan/root/sub/a.png'))->toBeTrue()
        ->and(Paths::contains('/scan\\root', '/scan\\root/a.png'))->toBeTrue()
        ->and(Paths::contains('/scan/root', '/scan/root\\a.png'))->toBeFalse()
        ->and(Paths::contains('/scan/root\\', '/scan/root\\/a.png'))->toBeTrue()
        ->and(Paths::contains('/scan/root\\', '/scan/root/a.png'))->toBeFalse()
        ->and(Paths::contains('/scan\\root', '/scan/root/a.png'))->toBeFalse()
        ->and(Paths::contains('/scan/root', '/scan/root'))->toBeFalse()
        ->and(Paths::contains('/scan/root', '/scan/rootbeer/a.png'))->toBeFalse()
        ->and(Paths::contains('/scan/root', '/elsewhere/a.png'))->toBeFalse()
        ->and(Paths::contains('', '/a.png'))->toBeFalse();
});

test('relativePath strips the directory prefix and keeps the rest of the name', function () {
    expect(Paths::relativePath('/scan/root', '/scan/root/sub/a.png'))->toBe('sub/a.png')
        ->and(Paths::relativePath('/scan/root/', '/scan/root/a.png'))->toBe('a.png')
        ->and(Paths::relativePath('/scan/root', '/scan/root/sub\\a.png'))->toBe('sub\\a.png')
        ->and(Paths::relativePath('/scan/root', '/scan/root/\\a.png'))->toBe('\\a.png')
        ->and(Paths::relativePath('/scan\\root', '/scan\\root/a.png'))->toBe('a.png')
        ->and(Paths::relativePath('/scan/root\\', '/scan/root\\/a.png'))->toBe('a.png');
});

test('relativePath rejects a path outside the directory instead of mangling a key', function (string $path) {
    Paths::relativePath('/scan/root', $path);
})->throws(InvalidArgumentException::class, 'is not inside')->with([
    'unrelated path' => '/elsewhere/a.png',
    'sibling sharing a prefix' => '/scan/rootbeer/a.png',
    'the directory itself' => '/scan/root',
    'sibling with a backslash in its name' => '/scan/root\\a.png',
]);

test('keyPrefix maps scan directories to root-relative key prefixes', function () {
    createImage('sub/photo.png');
    createImage('sub\\deep/photo.png');
    chdirWorkspace();

    expect(Paths::keyPrefix(Paths::root(), workspace()))->toBe('')
        ->and(Paths::keyPrefix(Paths::root(), workspace().'/sub'))->toBe('sub/')
        ->and(Paths::keyPrefix(Paths::root(), workspace().'/sub\\deep'))->toBe('sub\\deep/')
        ->and(Paths::keyPrefix(Paths::root(), '/tmp'))->toBeNull();
});
