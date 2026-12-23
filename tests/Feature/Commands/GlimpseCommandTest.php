<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Images;
use Tests\Fixtures\LossyDisk;

/**
 * The --in-place contract every transform command honors through the shared
 * base class. Each test compares the whole workspace, names and bytes, with
 * what it should hold afterwards: the bug these guard against deleted the
 * image and still reported success.
 */
beforeEach(function () {
    putenv('GLIMPSE_TOKEN=test-token');
    chdirWorkspace();
});

afterEach(fn () => LossyDisk::unmount());

/**
 * Every file below the workspace with its content, dot files included, so a
 * leftover temporary file shows up too. A link is listed with its target.
 *
 * @return array<string, string|array{link: string, content: string}>
 */
function filesOnDisk(string $directory = '.'): array
{
    $files = [];

    foreach (array_diff((array) scandir($directory), ['.', '..']) as $name) {
        $path = $directory === '.' ? (string) $name : $directory.'/'.$name;

        if (is_link($path)) {
            $files[$path] = ['link' => (string) readlink($path), 'content' => is_file($path) ? (string) file_get_contents($path) : ''];
        } elseif (is_dir($path)) {
            $files += filesOnDisk($path);
        } else {
            $files[$path] = (string) file_get_contents($path);
        }
    }

    ksort($files);

    return $files;
}

function diskIgnoresCase(): bool
{
    createImage('case-probe');
    $ignoresCase = file_exists(workspace().'/CASE-PROBE');
    unlink(workspace().'/case-probe');

    return $ignoresCase;
}

/**
 * Run optimize in a process that may not write a file beyond 512 or 1024
 * bytes, depending on the shell. The write then stops halfway, like on a
 * full disk.
 *
 * @param  list<string>  $arguments
 */
function optimizeWithWriteLimit(string $format, array $arguments): Process
{
    return runInShell('trap "" XFSZ; ulimit -f 1; exec "$@"', $format, ['optimize', ...$arguments]);
}

/**
 * Answer the optimize call and break the disk for the write that follows.
 */
function fakeOptimizeOnLossyDisk(string $format, string $name, int $losses = 1): void
{
    Http::fake(['*/v1/optimize' => function () use ($format, $name, $losses) {
        LossyDisk::mount($name, $losses);

        return Http::response(fakeTransformResponse($format));
    }]);
}

dataset('in-place commands', [
    'optimize' => ['optimize', []],
    'convert' => ['convert', ['--format' => 'FORMAT']],
    'resize' => ['resize', ['--width' => '800']],
    'thumbnail' => ['thumbnail', []],
]);

dataset('force', ['without --force' => [[]], 'with --force' => [['--force' => true]]]);

/**
 * @param  array<string, mixed>  $arguments
 * @return array{int, string}
 */
function runInPlace(string $command, array $arguments, string $format, string $input): array
{
    fakeTransform($command, $format);

    $arguments = array_map(fn (mixed $value): mixed => $value === 'FORMAT' ? $format : $value, $arguments);
    $exitCode = Artisan::call($command, ['input' => $input, '--in-place' => true] + $arguments);

    return [$exitCode, Artisan::output()];
}

test('--in-place keeps the image it wrote, however the path is spelled', function (string $command, array $arguments, string $input, string $file, array $force) {
    mkdir('dir');
    symlink('dir', 'link');
    createImage($file);
    createImage('other.png');
    $input = str_replace('WORKSPACE', workspace(), $input);

    [$exitCode, $output] = runInPlace($command, $arguments + $force, 'png', $input);

    $expected = [
        $file => Images::jpg(),
        'link' => ['link' => 'dir', 'content' => ''],
        'other.png' => Images::png(),
    ];
    ksort($expected);

    expect($output)->toContain("Wrote {$input} (")
        ->and($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe($expected);
})->with('in-place commands')->with([
    'bare name' => ['photo.png', 'photo.png'],
    'current directory' => ['./photo.png', 'photo.png'],
    'current directory twice' => ['././/photo.png', 'photo.png'],
    'doubled separator' => ['dir//photo.png', 'dir/photo.png'],
    'parent directory' => ['dir/../photo.png', 'photo.png'],
    'absolute path' => ['WORKSPACE/photo.png', 'photo.png'],
    'absolute path with a doubled separator' => ['WORKSPACE//photo.png', 'photo.png'],
    'symlinked directory' => ['link/photo.png', 'dir/photo.png'],
])->with('force');

test('--in-place writes through a symlinked image and keeps the link', function (string $command, array $arguments, string $input, array $force) {
    createImage('photo.png');
    symlink('photo.png', 'alias.png');

    [$exitCode] = runInPlace($command, $arguments + $force, 'png', $input);

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe([
            'alias.png' => ['link' => 'photo.png', 'content' => Images::jpg()],
            'photo.png' => Images::jpg(),
        ]);
})->with('in-place commands')->with(['alias.png', './alias.png'])->with('force');

test('--in-place keeps both names of a hard link', function (string $command, array $arguments, string $input, array $force) {
    createImage('photo.png');
    link('photo.png', 'twin.png');

    [$exitCode] = runInPlace($command, $arguments + $force, 'png', $input);

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(['photo.png' => Images::jpg(), 'twin.png' => Images::jpg()]);
})->with('in-place commands')->with(['photo.png', './photo.png'])->with('force');

test('--in-place keeps both names when the name of the result is the input under another name', function (string $command, array $arguments, Closure $arrange, array $force) {
    $arrange();
    writeBaseline();

    [$exitCode, $output] = runInPlace($command, $arguments + $force, 'jpg', 'photo.jpeg');
    unlink(baselinePath());

    expect($output)->toContain('Wrote photo.jpeg (')
        ->and($exitCode)->toBe(0)
        ->and(array_map(fn (string|array $file): string => is_array($file) ? $file['content'] : $file, filesOnDisk()))
        ->toBe(['photo.jpeg' => Images::jpg(), 'photo.jpg' => Images::jpg()]);
})->with('in-place commands')->with([
    'hard link' => [function () {
        createImage('photo.jpeg');
        link('photo.jpeg', 'photo.jpg');
    }],
    'the result name is a link to the input' => [function () {
        createImage('photo.jpeg');
        symlink('photo.jpeg', 'photo.jpg');
    }],
    'the input is a link to the result name' => [function () {
        createImage('photo.jpg');
        symlink('photo.jpg', 'photo.jpeg');
    }],
])->with('force');

test('--in-place keeps the image when only the letter case differs on a disk that ignores case', function (string $command, array $arguments, string $file, string $input, array $force) {
    if (! diskIgnoresCase()) {
        $this->markTestSkipped('This disk tells letter case apart.');
    }

    createImage($file);
    writeBaseline();

    [$exitCode] = runInPlace($command, $arguments + $force, 'png', $input);
    $recorded = array_keys(baselineFiles());
    unlink(baselinePath());

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe([$file => Images::jpg()])
        ->and($recorded)->toBe([basename($input)]);
})->with('in-place commands')->with([
    'upper case extension' => ['photo.PNG', 'photo.PNG'],
    'upper case name with a directory' => ['PHOTO.PNG', './PHOTO.PNG'],
    'typed in another case than on disk' => ['photo.png', 'PHOTO.PNG'],
])->with('force');

test('--in-place replaces an upper case name where the disk tells letter case apart', function (string $command, array $arguments, array $force) {
    if (diskIgnoresCase()) {
        $this->markTestSkipped('This disk ignores letter case.');
    }

    createImage('photo.PNG');

    [$exitCode] = runInPlace($command, $arguments + $force, 'png', 'photo.PNG');

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(['photo.png' => Images::jpg()]);
})->with('in-place commands')->with('force');

test('--in-place with an extension change replaces the input', function (string $command, array $arguments, string $input, string $written, array $force) {
    createImage('photo.jpeg');

    [$exitCode, $output] = runInPlace($command, $arguments + $force, 'jpg', $input);

    expect($output)->toContain("Wrote {$written} (")
        ->and($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(['photo.jpg' => Images::jpg()]);
})->with('in-place commands')->with([
    'bare name' => ['photo.jpeg', 'photo.jpg'],
    'current directory' => ['./photo.jpeg', 'photo.jpg'],
])->with('force');

test('--in-place with an extension change removes a symlinked input but not the file behind it', function (string $command, array $arguments) {
    createImage('dir/photo.jpeg');
    symlink('dir/photo.jpeg', 'alias.jpeg');

    [$exitCode] = runInPlace($command, $arguments, 'jpg', 'alias.jpeg');

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(['alias.jpg' => Images::jpg(), 'dir/photo.jpeg' => Images::png()]);
})->with('in-place commands');

test('--in-place refuses to replace another file without --force', function (string $command, array $arguments, string $input) {
    createImage('photo.jpeg');
    createImage('photo.jpg', 'taken');

    [$exitCode, $output] = runInPlace($command, $arguments, 'jpg', $input);

    expect($output)->toContain('photo.jpg already exists. Use --force to overwrite.')
        ->and($exitCode)->toBe(1)
        ->and(filesOnDisk())->toBe(['photo.jpeg' => Images::png(), 'photo.jpg' => 'taken']);
})->with('in-place commands')->with(['photo.jpeg', './photo.jpeg']);

test('--in-place replaces another file with --force', function (string $command, array $arguments, string $input) {
    createImage('photo.jpeg');
    createImage('photo.jpg', 'taken');

    [$exitCode] = runInPlace($command, $arguments + ['--force' => true], 'jpg', $input);

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(['photo.jpg' => Images::jpg()]);
})->with('in-place commands')->with(['photo.jpeg', './photo.jpeg']);

test('--in-place records the image under its own key, however the path is spelled', function (string $command, array $arguments, string $input) {
    $path = createImage('dir/photo.png');
    writeBaseline();

    [$exitCode] = runInPlace($command, $arguments, 'png', $input);

    expect($exitCode)->toBe(0)
        ->and(baselineFiles())->toBe(['dir/photo.png' => baselineEntry($path, $command)]);
})->with('in-place commands')->with(['./dir/photo.png', 'dir//photo.png', 'dir/../dir/photo.png']);

test('--in-place reports the path as given in the JSON output', function () {
    createImage('photo.png');

    [$exitCode, $output] = runInPlace('optimize', ['--json' => true], 'png', './photo.png');

    expect($exitCode)->toBe(0)
        ->and(json_decode($output, true)['output'])->toBe('./photo.png')
        ->and(filesOnDisk())->toBe(['photo.png' => Images::jpg()]);
});

test('overwriting an image keeps its permissions', function (array $options) {
    createImage('photo.png');
    chmod('photo.png', 0640);
    fakeTransform('optimize', 'png');

    expect(Artisan::call('optimize', ['input' => './photo.png'] + $options))->toBe(0);
    clearstatcache();

    expect(fileperms('photo.png') & 0777)->toBe(0640)
        ->and(filesOnDisk())->toBe(['photo.png' => Images::jpg()]);
})->with([
    '--in-place' => [['--in-place' => true]],
    '--output' => [['--output' => 'photo.png', '--force' => true]],
]);

test('an input that is gone when the result arrives needs no removal', function () {
    createImage('photo.jpeg');
    Http::fake(['*/v1/optimize' => function () {
        unlink('photo.jpeg');

        return Http::response(fakeTransformResponse());
    }]);

    expect(Artisan::call('optimize', ['input' => 'photo.jpeg', '--in-place' => true]))->toBe(0)
        ->and(filesOnDisk())->toBe(['photo.jpg' => Images::jpg()]);
});

test('an API error leaves the input alone', function () {
    createImage('photo.png');
    Http::fake(['*/v1/optimize' => Http::response(['message' => 'Broken image.'], 422)]);

    expect(Artisan::call('optimize', ['input' => './photo.png', '--in-place' => true, '--force' => true]))->toBe(1)
        ->and(filesOnDisk())->toBe(['photo.png' => Images::png()]);
});

test('a write that stops halfway leaves every file as it was', function (string $format, array $files, array $arguments, string $target) {
    foreach ($files as $name => $contents) {
        createImage($name, $contents);
    }

    $process = optimizeWithWriteLimit($format, $arguments);

    expect($process->getOutput())->toContain("Could not write {$target}")
        ->and($process->getExitCode())->toBe(1)
        ->and(filesOnDisk())->toBe($files);
})->with([
    'over the input' => ['png', ['photo.png' => 'original'], ['./photo.png', '--in-place'], './photo.png'],
    'over an input that leaves no room for a backup' => ['png', ['photo.png' => str_repeat('o', 3000)], ['photo.png', '--in-place'], 'photo.png'],
    'to a new name' => ['jpg', ['photo.png' => 'original'], ['photo.png', '--in-place'], 'photo.jpg'],
    'over another file' => ['jpg', ['photo.jpg' => 'taken', 'photo.png' => 'original'], ['photo.png', '--in-place', '--force'], 'photo.jpg'],
    'over the input named as the output' => ['png', ['photo.png' => 'original'], ['photo.png', '--output', 'photo.png', '--force'], 'photo.png'],
    'to a new explicit output' => ['png', ['photo.png' => 'original'], ['photo.png', '--output', 'small.png'], 'small.png'],
]);

test('a directory that is not writable never costs the input', function (string $format, int $exitCode, string $message, array $expected) {
    createImage('dir/photo.png');
    chmod('dir', 0555);

    if (is_writable('dir')) {
        $this->markTestSkipped('This user can write everywhere.');
    }

    try {
        [$status, $output] = runInPlace('optimize', [], $format, 'dir/photo.png');
        $files = filesOnDisk();
    } finally {
        chmod('dir', 0755);
    }

    expect($output)->toContain($message)
        ->and($status)->toBe($exitCode)
        ->and($files)->toBe($expected);
})->with([
    'the image itself can still be overwritten' => ['png', 0, 'Wrote dir/photo.png (', ['dir/photo.png' => Images::jpg()]],
    'a new name cannot be created' => ['jpg', 1, 'Could not write dir/photo.jpg.', ['dir/photo.png' => Images::png()]],
]);

test('an input that cannot be removed is reported and both files stay', function () {
    createImage('dir/photo.jpeg');
    createImage('dir/photo.jpg', 'taken');
    chmod('dir', 0555);

    if (is_writable('dir')) {
        $this->markTestSkipped('This user can write everywhere.');
    }

    try {
        [$status, $output] = runInPlace('optimize', ['--force' => true], 'jpg', 'dir/photo.jpeg');
        $files = filesOnDisk();
    } finally {
        chmod('dir', 0755);
    }

    expect($output)->toContain('Wrote dir/photo.jpg, but could not remove dir/photo.jpeg.')
        ->and($status)->toBe(1)
        ->and($files)->toBe(['dir/photo.jpeg' => Images::png(), 'dir/photo.jpg' => Images::jpg()]);
});

test('an image that is write protected stays as it is', function () {
    createImage('photo.png');
    chmod('photo.png', 0444);

    if (is_writable('photo.png')) {
        $this->markTestSkipped('This user can write everywhere.');
    }

    [$status, $output] = runInPlace('optimize', ['--force' => true], 'png', './photo.png');

    expect($output)->toContain('Could not write ./photo.png.')
        ->and($status)->toBe(1)
        ->and(filesOnDisk())->toBe(['photo.png' => Images::png()]);
});

test('a write that stops halfway behind a link restores the file and keeps the link', function () {
    createImage('photo.png', 'original');
    symlink('photo.png', 'alias.png');

    $process = optimizeWithWriteLimit('png', ['alias.png', '--in-place']);

    expect($process->getOutput())->toContain('Could not write alias.png.')
        ->and($process->getExitCode())->toBe(1)
        ->and(filesOnDisk())->toBe([
            'alias.png' => ['link' => 'photo.png', 'content' => 'original'],
            'photo.png' => 'original',
        ]);
});

test('a write that stops halfway behind a dangling link removes the partial file and keeps the link', function () {
    createImage('photo.png', 'original');
    symlink('elsewhere.jpg', 'photo.jpg');

    $process = optimizeWithWriteLimit('jpg', ['photo.png', '--in-place']);

    expect($process->getOutput())->toContain('Could not write photo.jpg.')
        ->and($process->getExitCode())->toBe(1)
        ->and(filesOnDisk())->toBe([
            'photo.jpg' => ['link' => 'elsewhere.jpg', 'content' => ''],
            'photo.png' => 'original',
        ]);
});

test('a write that reports success but keeps nothing leaves every file as it was', function (string $format, array $files, array $arguments, string $target) {
    foreach ($files as $name => $contents) {
        createImage($name, $contents);
    }

    fakeOptimizeOnLossyDisk($format, basename($target));

    $exitCode = Artisan::call('optimize', $arguments);
    LossyDisk::unmount();

    expect(Artisan::output())->toContain("Could not write {$target}.")
        ->and($exitCode)->toBe(1)
        ->and(filesOnDisk())->toBe($files);
})->with([
    'over the input' => ['png', ['photo.png' => 'original'], ['input' => './photo.png', '--in-place' => true], './photo.png'],
    'to a new name' => ['jpg', ['photo.png' => 'original'], ['input' => 'photo.png', '--in-place' => true], 'photo.jpg'],
    'over another file' => ['jpg', ['photo.jpg' => 'taken', 'photo.png' => 'original'], ['input' => 'photo.png', '--in-place' => true, '--force' => true], 'photo.jpg'],
    'over the input named as the output' => ['png', ['photo.png' => 'original'], ['input' => 'photo.png', '--output' => 'photo.png', '--force' => true], 'photo.png'],
]);

test('when the old content cannot be put back, the message names the copy next to the image', function () {
    createImage('dir/photo.png', 'original');
    fakeOptimizeOnLossyDisk('png', 'photo.png', losses: PHP_INT_MAX);

    $exitCode = Artisan::call('optimize', ['input' => 'dir/photo.png', '--in-place' => true]);
    LossyDisk::unmount();

    expect(preg_match('/Could not write dir\/photo\.png\. Its previous content is in (\S+)\.\s/', Artisan::output(), $matches))->toBe(1)
        ->and($exitCode)->toBe(1)
        ->and(realpath(dirname($matches[1])))->toBe(realpath('dir'))
        ->and(basename($matches[1]))->toStartWith('.glimpse-backup-')
        ->and(file_get_contents($matches[1]))->toBe('original')
        ->and(scandir('dir'))->toBe(['.', '..', basename($matches[1]), 'photo.png']);
});

test('--in-place keeps an input that already had the bytes of the result unless the result got a new file', function (bool $taken) {
    // Two names of one file read the same after the write. Some disks give
    // them different numbers, so equal content is what gives them away.
    createImage('photo.jpeg', Images::jpg());

    if ($taken) {
        createImage('photo.jpg', 'taken');
    }

    [$exitCode] = runInPlace('optimize', ['--force' => true], 'jpg', 'photo.jpeg');

    expect($exitCode)->toBe(0)
        ->and(filesOnDisk())->toBe(($taken ? ['photo.jpeg' => Images::jpg()] : []) + ['photo.jpg' => Images::jpg()]);
})->with(['the result replaced a file' => true, 'the result got a new file' => false]);

test('--in-place refuses a target that is not a regular file', function (Closure $arrange, string $redirect) {
    createImage('photo.png', 'original');
    $arrange();

    $process = runInShell('exec "$@" '.$redirect, 'jpg', ['optimize', 'photo.png', '--in-place', '--force']);

    expect($process->getOutput().$process->getErrorOutput())->toContain('Could not write photo.jpg: it is not a regular file.')
        ->and($process->getExitCode())->toBe(1)
        ->and(file_get_contents('photo.png'))->toBe('original')
        ->and(glob('.glimpse-*'))->toBe([]);
})->with([
    'a link to a device' => [fn () => symlink('/dev/null', 'photo.jpg'), ''],
    'a directory' => [fn () => mkdir('photo.jpg'), ''],
    'a named pipe' => [fn () => (new Process(['mkfifo', 'photo.jpg'], workspace()))->mustRun(), ''],
    'a link to a redirected descriptor' => [fn () => symlink('/dev/fd/3', 'photo.jpg'), '3> redirected.jpg'],
    'a link to a link to a redirected descriptor' => [function () {
        symlink('/dev/fd/3', 'hop');
        symlink('hop', 'photo.jpg');
    }, '3> redirected.jpg'],
]);

test('an explicit output can be a redirected descriptor', function (string $output, string $redirect) {
    createImage('photo.png', 'original');
    symlink('/dev/fd/3', 'alias.jpg');

    $process = runInShell('exec "$@" '.$redirect.' redirected.jpg', 'jpg', ['optimize', 'photo.png', '--output', $output, '--force']);

    expect($process->getExitCode())->toBe(0)
        ->and(file_get_contents('redirected.jpg'))->toBe(str_repeat('R', 5000))
        ->and(file_get_contents('photo.png'))->toBe('original')
        ->and(glob('.glimpse-*'))->toBe([]);
})->with([
    '/dev/stderr' => ['/dev/stderr', '2>'],
    '/dev/fd/3' => ['/dev/fd/3', '3>'],
    'a link to /dev/fd/3' => ['alias.jpg', '3>'],
]);

test('an explicit output can be the redirected /dev/stdout', function () {
    createImage('photo.png', 'original');

    $process = runInShell('exec "$@" > redirected.jpg', 'jpg', ['optimize', 'photo.png', '--output', '/dev/stdout', '--force']);

    // The summary line goes to the same place. Where it lands depends on
    // the system: macOS appends it, Linux writes it over the start.
    expect($process->getExitCode())->toBe(0)
        ->and((string) file_get_contents('redirected.jpg'))->toContain('Wrote /dev/stdout (', str_repeat('R', 4500))
        ->and(file_get_contents('photo.png'))->toBe('original');
});

test('an explicit output may be the file that the output of the command goes to', function (string $redirect) {
    createImage('photo.png', 'original');

    $process = runInShell('exec "$@" '.$redirect.' small.jpg', 'jpg', ['optimize', 'photo.png', '--output', 'small.jpg', '--force']);

    // The input stays, so nothing is lost when a message ends up in there.
    expect($process->getExitCode())->toBe(0)
        ->and((string) file_get_contents('small.jpg'))->toContain(str_repeat('R', 4500))
        ->and(file_get_contents('photo.png'))->toBe('original');
})->with(['STDOUT' => '>', 'STDERR' => '2>']);

test('an explicit output can be a named pipe', function () {
    createImage('photo.png', 'original');
    writeBaseline();
    (new Process(['mkfifo', 'pipe.jpg'], workspace()))->mustRun();
    $reader = new Process(['cat', 'pipe.jpg'], workspace(), timeout: 20);
    $reader->start();

    try {
        $process = runInShell('exec "$@"', 'jpg', ['optimize', 'photo.png', '--output', 'pipe.jpg', '--force']);
        $reader->wait();
    } finally {
        $reader->stop(0);
    }

    expect($process->getExitCode())->toBe(0)
        ->and($reader->getOutput())->toBe(str_repeat('R', 5000))
        ->and(filetype('pipe.jpg'))->toBe('fifo')
        ->and(array_keys(baselineFiles()))->toBe(['photo.png'])
        ->and(glob('.glimpse-backup-*'))->toBe([]);
});

test('an explicit output that is a directory is reported', function () {
    createImage('photo.png');
    mkdir('taken.png');
    fakeTransform('optimize', 'png');

    expect(Artisan::call('optimize', ['input' => 'photo.png', '--output' => 'taken.png', '--force' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Could not write taken.png.')
        ->and(filesOnDisk())->toBe(['photo.png' => Images::png()]);
});

test('--in-place refuses a target that the output of the command goes to', function (array $command, string $redirect, string $target, array $before, array $after, string $stream) {
    foreach ($before as $name => $contents) {
        createImage($name, $contents);
    }

    $process = runInShell('exec "$@" '.$redirect, pathinfo($target, PATHINFO_EXTENSION), [...$command, '--in-place', '--force']);

    // The message goes where the user can see it, not into the image.
    expect($stream === 'stderr' ? $process->getErrorOutput() : $process->getOutput())
        ->toContain("Could not write {$target}: the output of this command goes to the same file. Redirect it somewhere else.")
        ->and($process->getExitCode())->toBe(1)
        ->and(filesOnDisk())->toBe($after);
})->with([
    'convert, STDOUT' => [
        ['convert', 'photo.png', '--format', 'jpg'], '> photo.jpg', 'photo.jpg',
        ['photo.png' => 'original'], ['photo.jpg' => '', 'photo.png' => 'original'], 'stderr',
    ],
    'optimize, STDOUT' => [
        ['optimize', 'photo.png'], '> photo.jpg', 'photo.jpg',
        ['photo.png' => 'original'], ['photo.jpg' => '', 'photo.png' => 'original'], 'stderr',
    ],
    'STDOUT added to an image' => [
        ['optimize', 'photo.png'], '>> photo.jpg', 'photo.jpg',
        ['photo.jpg' => 'taken', 'photo.png' => 'original'], ['photo.jpg' => 'taken', 'photo.png' => 'original'], 'stderr',
    ],
    'STDOUT added to the input itself' => [
        ['optimize', './photo.png'], '>> photo.png', './photo.png',
        ['photo.png' => 'original'], ['photo.png' => 'original'], 'stderr',
    ],
    'convert, STDERR' => [
        ['convert', 'photo.png', '--format', 'jpg'], '2> photo.jpg', 'photo.jpg',
        ['photo.png' => 'original'], ['photo.jpg' => '', 'photo.png' => 'original'], 'stdout',
    ],
    'STDERR added to an image' => [
        ['optimize', 'photo.png'], '2>> photo.jpg', 'photo.jpg',
        ['photo.jpg' => 'taken', 'photo.png' => 'original'], ['photo.jpg' => 'taken', 'photo.png' => 'original'], 'stdout',
    ],
]);

test('a refusal never prints into the image it protects', function (array $command, string $redirect, string $image, string $message, string $stream) {
    createImage('photo.png', 'original');
    createImage($image, 'original');

    // <> opens the file without emptying it and starts writing at its first
    // byte, so any output shows up as damage.
    $process = runInShell('exec "$@" '.$redirect, 'jpg', [...$command, '--no-ansi']);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toBe($stream === 'stdout' ? $message.PHP_EOL : '')
        ->and($process->getErrorOutput())->toBe($stream === 'stderr' ? $message.PHP_EOL : '')
        ->and(file_get_contents($image))->toBe('original')
        ->and(file_get_contents('photo.png'))->toBe('original');
})->with(function () {
    $own = 'Could not write %s: the output of this command goes to the same file. Redirect it somewhere else.';
    $taken = '%s already exists. Use --force to overwrite.';
    $fix = '--fix cannot replace %s: it leads to an open file descriptor. Nothing changed.';

    $commands = [
        'own output' => [['optimize', 'photo.jpg', '--in-place'], 'photo.jpg', sprintf($own, 'photo.jpg')],
        'taken target, convert' => [['convert', 'photo.png', '--format', 'jpg', '--in-place'], 'photo.jpg', sprintf($taken, 'photo.jpg')],
        'taken target, optimize' => [['optimize', 'photo.png', '--in-place'], 'photo.jpg', sprintf($taken, 'photo.jpg')],
        'taken explicit output' => [['optimize', 'photo.png', '--output', './photo.jpg'], 'photo.jpg', sprintf($taken, './photo.jpg')],
        'taken report' => [['check', 'photo.png', '--fix', '--report', 'photo.jpg'], 'photo.jpg', 'The report photo.jpg already exists.'],
        'check --fix, STDOUT' => [['check', '/dev/fd/1', '--fix'], 'photo.jpg', sprintf($fix, '/dev/fd/1')],
        'check --fix, STDERR' => [['check', '/dev/fd/2', '--fix'], 'photo.jpg', sprintf($fix, '/dev/fd/2')],
    ];

    foreach ($commands as $name => [$command, $image, $message]) {
        foreach (['' => [], ' --json' => ['--json']] as $suffix => $json) {
            foreach (['1<>' => 'stderr', '2<>' => 'stdout', 'both' => 'none'] as $redirect => $stream) {
                // check needs the image on the descriptor that it is given.
                if (($name === 'check --fix, STDOUT' && $redirect === '2<>') || ($name === 'check --fix, STDERR' && $redirect === '1<>')) {
                    continue;
                }

                yield "{$name}{$suffix}, {$redirect}" => [
                    [...$command, ...$json], $redirect === 'both' ? '1<>photo.jpg 2>&1' : $redirect.$image, $image, $message, $stream,
                ];
            }
        }
    }
});

test('a refusal uses the usual stream when that one does not lead into the image', function (array $command, string $redirect, bool $onStderr) {
    createImage('photo.png', 'original');
    createImage('photo.jpg', 'taken');

    $process = runInShell('exec "$@" '.$redirect, 'jpg', $command);
    [$used, $unused] = $onStderr
        ? [$process->getErrorOutput(), $process->getOutput()]
        : [$process->getOutput(), $process->getErrorOutput()];

    expect($process->getExitCode())->toBe(1)
        ->and($used)->toContain(in_array('--fix', $command, true) ? '--fix cannot replace' : 'already exists. Use --force to overwrite.')
        ->and($unused)->toBe('')
        ->and(filesOnDisk())->toBe(['photo.jpg' => 'taken', 'photo.png' => 'original']);
})->with([
    'taken target' => [['optimize', 'photo.png', '--in-place'], '', false],
    'taken target, --json' => [['optimize', 'photo.png', '--in-place', '--json'], '', true],
    'check --fix' => [['check', '/dev/fd/3', '--fix'], '3<>photo.png', false],
    'check --fix, --json' => [['check', '/dev/fd/3', '--fix', '--json'], '3<>photo.png', true],
    'taken output that is a pipe' => [['optimize', 'photo.png', '--output', '/dev/stdout'], '', false],
    'taken output that is the pipe of both streams' => [['optimize', 'photo.png', '--output', '/dev/stdout'], '2>&1', false],
]);

test('--in-place works while the output goes somewhere else', function (string $redirect, array $files) {
    createImage('photo.jpg', 'taken');
    createImage('photo.png', 'original');

    $process = runInShell('exec "$@" '.$redirect, 'jpg', ['convert', 'photo.png', '--format', 'jpg', '--in-place', '--force']);

    expect($process->getExitCode())->toBe(0)
        ->and(file_get_contents('photo.jpg'))->toBe(str_repeat('R', 5000))
        ->and(array_keys(filesOnDisk()))->toBe($files);
})->with([
    'pipes' => ['', ['photo.jpg']],
    'other files' => ['> out.txt 2> errors.txt', ['errors.txt', 'out.txt', 'photo.jpg']],
    '/dev/null' => ['> /dev/null 2>&1', ['photo.jpg']],
    'closed streams' => ['>&- 2>&-', ['photo.jpg']],
]);
