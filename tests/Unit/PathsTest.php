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

test('sameFile compares the files, not the text of the paths', function () {
    $photo = createImage('photo.png');
    createImage('copy.png');
    createImage('sub/photo.png');
    chdirWorkspace();
    symlink('photo.png', 'alias.png');
    symlink('.', 'here');
    link('photo.png', 'twin.png');

    foreach (['photo.png', './photo.png', 'sub//../photo.png', $photo, 'alias.png', 'here/photo.png', 'twin.png'] as $path) {
        expect(Paths::sameFile('photo.png', $path))->toBeTrue()
            ->and(Paths::sameFile($path, 'photo.png'))->toBeTrue();
    }

    expect(Paths::sameFile('photo.png', 'copy.png'))->toBeFalse()
        ->and(Paths::sameFile('photo.png', 'sub/photo.png'))->toBeFalse();
});

test('sameFile does not know when a path leads nowhere', function () {
    createImage('photo.png');
    chdirWorkspace();
    symlink('missing.png', 'dangling.png');

    expect(Paths::sameFile('photo.png', 'missing.png'))->toBeNull()
        ->and(Paths::sameFile('missing.png', 'photo.png'))->toBeNull()
        ->and(Paths::sameFile('photo.png', 'dangling.png'))->toBeNull()
        ->and(Paths::sameFile('missing.png', 'missing.png'))->toBeNull();
});

test('isDescriptor recognizes the descriptors of a process, also through links', function () {
    createImage('photo.png');
    chdirWorkspace();
    symlink('/dev/fd/3', 'direct.png');
    symlink('./direct.png', 'indirect.png');
    symlink('/dev', 'devices');
    symlink('loop.png', 'loop.png');
    symlink('photo.png', 'alias.png');

    foreach (['/dev/stdin', '/dev/stdout', '/dev//stderr', '/dev/fd/3', '/proc/self/fd/1', '/proc/12/task/34/fd/5', 'direct.png', './indirect.png', 'devices/stdout'] as $path) {
        expect(Paths::isDescriptor($path))->toBeTrue($path);
    }

    foreach (['photo.png', 'alias.png', 'loop.png', 'missing.png', '/dev/null', '/dev/shm/photo.png', '/dev/fd', 'stdout', 'fd/1'] as $path) {
        expect(Paths::isDescriptor($path))->toBeFalse($path);
    }
});

test('isOpenAs recognizes a stream that leads into the file', function () {
    createImage('photo.png');
    createImage('other.png');
    chdirWorkspace();
    symlink('photo.png', 'alias.png');
    $stream = fopen('photo.png', 'r+');

    expect(Paths::isOpenAs('./photo.png', $stream))->toBeTrue()
        ->and(Paths::isOpenAs('alias.png', $stream))->toBeTrue()
        ->and(Paths::isOpenAs('other.png', $stream))->toBeFalse()
        ->and(Paths::isOpenAs('missing.png', $stream))->toBeFalse()
        ->and(Paths::isOpenAs('photo.png', fopen('php://memory', 'r+')))->toBeFalse();

    // A device is not a file, even when both sides lead to the same one.
    expect(Paths::isOpenAs('/dev/null', fopen('/dev/null', 'r')))->toBeFalse();

    fclose($stream);

    expect(Paths::isOpenAs('photo.png', $stream))->toBeFalse()
        ->and(Paths::isOpenAs('photo.png', null))->toBeFalse();
});
