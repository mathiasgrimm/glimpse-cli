<?php

use Humbug\SelfUpdate\VersionParser;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// A real repository with a local bare remote, released up to v1.1.0, which is
// also what v1 points to. gh and composer are fakes that log their arguments.
beforeEach(function () {
    foreach (['bin', 'releases', 'workspace/scripts', 'workspace/builds'] as $directory) {
        mkdir($this->configHome.'/'.$directory, 0755, true);
    }

    file_put_contents($this->configHome.'/bin/gh', <<<'PHP'
        #!/usr/bin/env php
        <?php
        $home = dirname(__DIR__);
        $arguments = array_slice($argv, 1);
        file_put_contents($home.'/commands.log', implode(' ', ['gh', ...$arguments])."\n", FILE_APPEND);

        // Stands in for somebody else changing the remote in the meantime.
        if (is_file($home.'/race.sh')) {
            passthru('sh '.escapeshellarg($home.'/race.sh'));
        }

        if (array_slice($arguments, 0, 2) === ['release', 'create']) {
            exit(0);
        }

        $version = $arguments[2] ?? '';
        $repository = $arguments[4] ?? '';

        if ($arguments !== ['release', 'view', $version, '--repo', $repository, '--json', 'isDraft,isPrerelease,isImmutable,tagName,assets']
            || realpath($repository) !== $home.'/remote.git') {
            fwrite(STDERR, "unexpected arguments\n");
            exit(2);
        }

        if (! is_file("$home/releases/$version")) {
            fwrite(STDERR, "release not found\n");
            exit(1);
        }

        readfile("$home/releases/$version");
        PHP);
    file_put_contents($this->configHome.'/bin/composer', <<<'SH'
        #!/bin/sh
        home="$(dirname "$0")/.."
        echo "composer $*" >> "$home/commands.log"
        [ ! -f "$home/race.sh" ] || sh "$home/race.sh"
        SH);
    chmod($this->configHome.'/bin/gh', 0755);
    chmod($this->configHome.'/bin/composer', 0755);

    copy(base_path('Makefile'), workspace().'/Makefile');
    copy(base_path('scripts/release-guard.php'), workspace().'/scripts/release-guard.php');
    file_put_contents(workspace().'/scripts/verify-phar.php', '<?php');
    file_put_contents(workspace().'/glimpse', <<<'PHP'
        <?php
        file_put_contents(dirname(__DIR__).'/commands.log', implode(' ', $argv)."\n", FILE_APPEND);
        file_put_contents('builds/glimpse', substr($argv[3], strlen('--build-version=')));
        PHP);

    releaseGit('init', '--bare', '-b', 'main', releaseRemote());
    releaseGit('init', '-b', 'main');
    releaseGit('remote', 'add', 'origin', releaseRemote());
    releaseGit('add', '.');
    $this->first = releaseVersion('v1.0.0');
    $this->current = releaseVersion('v1.1.0');
    releaseGit('push', '-u', 'origin', 'main', $this->current.':refs/tags/v1');
});

function releaseRemote(): string
{
    return test()->configHome.'/remote.git';
}

/**
 * Isolated from the developer's git configuration, and from the variables of
 * the make process that may be running this suite.
 *
 * @return array<string, string|false>
 */
function releaseEnvironment(): array
{
    return [
        'PATH' => test()->configHome.'/bin'.PATH_SEPARATOR.getenv('PATH'),
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_AUTHOR_NAME' => 'Test',
        'GIT_AUTHOR_EMAIL' => 'test@example.com',
        'GIT_COMMITTER_NAME' => 'Test',
        'GIT_COMMITTER_EMAIL' => 'test@example.com',
        'MAKEFLAGS' => false,
        'MFLAGS' => false,
        'MAKELEVEL' => false,
        'VERSION' => false,
        'ROLLBACK' => false,
    ];
}

function releaseGit(string ...$arguments): string
{
    return trim((new Process(['git', ...$arguments], workspace(), releaseEnvironment()))->mustRun()->getOutput());
}

function releaseMake(string ...$arguments): Process
{
    $process = new Process(['make', ...$arguments], workspace(), releaseEnvironment());
    $process->run();

    return $process;
}

/**
 * Commit a build on the current branch, tag it, push only the tag, and
 * publish its release. Returns the commit.
 *
 * @param  array<string, mixed>  $release  overrides for the answer of gh
 */
function releaseVersion(string $version, array $release = [], bool $annotated = false): string
{
    file_put_contents(workspace().'/builds/glimpse', $version);
    releaseGit('add', 'builds/glimpse');
    releaseGit('commit', '-qm', $version);
    releaseGit('tag', ...($annotated ? ['-a', '-m', $version] : []), ...[$version]);
    releaseGit('push', 'origin', 'refs/tags/'.$version);
    publishRelease($version, $release);

    return releaseGit('rev-parse', 'HEAD');
}

/**
 * @param  array<string, mixed>  $release
 */
function publishRelease(string $version, array $release = []): void
{
    file_put_contents(test()->configHome.'/releases/'.$version, json_encode($release + [
        'assets' => [
            ['name' => 'checksums.txt', 'digest' => 'sha256:'.hash('sha256', 'checksums')],
            ['name' => 'glimpse', 'digest' => 'sha256:'.hash('sha256', $version)],
        ],
        'isDraft' => false,
        'isImmutable' => true,
        'isPrerelease' => false,
        'tagName' => $version,
    ]));
}

/**
 * Every ref of the remote. Annotated tags have a second entry, ending in ^{}.
 *
 * @return array<string, string>
 */
function releaseRefs(): array
{
    $refs = [];

    foreach (explode("\n", releaseGit('ls-remote', releaseRemote(), 'refs/*')) as $line) {
        [$sha, $name] = explode("\t", $line);
        $refs[$name] = $sha;
    }

    return $refs;
}

function releaseCommands(): string
{
    return (string) @file_get_contents(test()->configHome.'/commands.log');
}

/**
 * @param  list<string>  $arguments
 */
function expectReleaseRefusal(array $arguments, string $message): void
{
    $refs = releaseRefs();
    $process = releaseMake(...$arguments);

    expect($process->isSuccessful())->toBeFalse($process->getOutput())
        ->and($process->getOutput().$process->getErrorOutput())->toContain($message)
        ->and(releaseRefs())->toBe($refs);
}

test('the major tag moves to the release commit from any branch and with a dirty tree', function () {
    $commit = releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main');
    $refs = releaseRefs();

    // Nothing local may matter: not HEAD, not the files, not the tags.
    releaseGit('checkout', '-q', '-b', 'topic', $this->first);
    file_put_contents(workspace().'/builds/glimpse', 'dirty');
    releaseGit('tag', '-f', 'v1.2.0', $this->first);
    releaseGit('tag', 'v1', $this->first);
    releaseGit('tag', '-a', '-m', 'Not pushed', 'v9.9.9', $this->first);
    releaseGit('config', 'push.followTags', 'true');

    $process = releaseMake('update-major-tag', 'VERSION=v1.2.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('old: '.$this->current)
        ->and($process->getOutput())->toContain('new: '.$commit)
        ->and(releaseRefs())->toEqual(['refs/tags/v1' => $commit] + $refs)
        ->and(releaseGit('rev-parse', 'v1'))->toBe($this->first);
});

test('the major tag moves to a release commit that this clone does not have yet', function () {
    $clone = $this->configHome.'/clone';
    releaseGit('clone', '-q', releaseRemote(), $clone);
    file_put_contents($clone.'/builds/glimpse', 'v1.2.0');
    releaseGit('-C', $clone, 'commit', '-qam', 'v1.2.0');
    releaseGit('-C', $clone, 'push', 'origin', 'main', 'HEAD:refs/tags/v1.2.0');
    publishRelease('v1.2.0');

    $process = releaseMake('update-major-tag', 'VERSION=v1.2.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and(releaseRefs()['refs/tags/v1'])->toBe(releaseGit('-C', $clone, 'rev-parse', 'HEAD'));
});

test('a version tag that moves before its release is published counts at its last commit', function () {
    releaseVersion('v1.2.0');
    releaseGit('commit', '--allow-empty', '-qm', 'Same binary, other workflows');
    releaseGit('push', 'origin', 'main');
    $published = releaseGit('rev-parse', 'HEAD');
    file_put_contents($this->configHome.'/race.sh', sprintf(
        'git --git-dir=%s update-ref refs/tags/v1.2.0 %s', escapeshellarg(releaseRemote()), $published,
    ));

    $process = releaseMake('update-major-tag', 'VERSION=v1.2.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and(releaseRefs()['refs/tags/v1'])->toBe($published);
});

test('a new major gets its own tag and leaves the others alone', function () {
    $commit = releaseVersion('v2.0.0');
    releaseGit('push', 'origin', 'main');
    $refs = releaseRefs();

    $process = releaseMake('update-major-tag', 'VERSION=v2.0.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('old: none')
        ->and(releaseRefs())->toEqual($refs + ['refs/tags/v2' => $commit]);
});

test('an annotated version tag resolves to its commit', function () {
    $commit = releaseVersion('v1.2.0', annotated: true);
    releaseGit('push', 'origin', 'main');
    $refs = releaseRefs();

    $process = releaseMake('update-major-tag', 'VERSION=v1.2.0');

    expect($refs['refs/tags/v1.2.0'])->not->toBe($commit)
        ->and($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and(releaseRefs())->toEqual(['refs/tags/v1' => $commit] + $refs);
});

test('an annotated major tag is compared by its commit and replaced', function () {
    releaseGit('tag', '-a', '-m', 'v1', 'v1', $this->current);
    releaseGit('push', '-f', 'origin', 'refs/tags/v1');
    $commit = releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main');

    $process = releaseMake('update-major-tag', 'VERSION=v1.2.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('old: '.$this->current)
        ->and(releaseRefs()['refs/tags/v1'])->toBe($commit)
        ->and(releaseRefs())->not->toHaveKey('refs/tags/v1^{}');
});

test('moving the major tag to the commit it already has pushes nothing', function () {
    file_put_contents(releaseRemote().'/hooks/pre-receive', "#!/bin/sh\nexit 1\n");
    chmod(releaseRemote().'/hooks/pre-receive', 0755);
    $refs = releaseRefs();

    $process = releaseMake('update-major-tag', 'VERSION=v1.1.0');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('v1 is already at v1.1.0')
        ->and(releaseRefs())->toBe($refs);
});

test('the major tag refuses a release that is not published, stable and immutable', function (array $release, string $message) {
    releaseVersion('v1.2.0', $release);
    releaseGit('push', 'origin', 'main');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], $message);
    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0', 'ROLLBACK=1'], $message);
})->with([
    'draft' => [['isDraft' => true], 'is not published'],
    'prerelease' => [['isPrerelease' => true], 'is marked as a prerelease'],
    'mutable' => [['isImmutable' => false], 'is not immutable'],
    'draft unknown' => [['isDraft' => null], 'is not published'],
    'prerelease unknown' => [['isPrerelease' => null], 'is marked as a prerelease'],
    'immutable unknown' => [['isImmutable' => null], 'is not immutable'],
    'another tag' => [['tagName' => 'v1.1.0'], 'Could not understand the release'],
    'assets unknown' => [['assets' => null], 'Could not understand the release'],
    'no asset' => [['assets' => []], 'has no glimpse asset'],
    'no digest' => [['assets' => [['name' => 'glimpse', 'digest' => null]]], 'has no glimpse asset'],
    'another binary' => [
        ['assets' => [['name' => 'glimpse', 'digest' => 'sha256:'.hash('sha256', 'other')]]],
        'is not the binary attached to its release',
    ],
]);

test('the major tag refuses an answer from gh that it cannot read', function (string $answer) {
    releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main');
    file_put_contents($this->configHome.'/releases/v1.2.0', $answer);

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'Could not understand the release v1.2.0.');
})->with(['', 'not json', 'null', 'true', '{}']);

test('the major tag refuses a version without a release', function () {
    releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main');
    unlink($this->configHome.'/releases/v1.2.0');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'Could not read the release v1.2.0: release not found');
});

test('the major tag refuses a prerelease version', function () {
    releaseVersion('v1.2.0-rc.1');
    releaseGit('push', 'origin', 'main');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0-rc.1'], 'v1.2.0-rc.1 is a prerelease');
    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0-rc.1', 'ROLLBACK=1'], 'v1.2.0-rc.1 is a prerelease');
});

test('the major tag refuses a version tag that exists only locally', function () {
    releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main', ':refs/tags/v1.2.0');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'The tag v1.2.0 does not exist on origin.');
});

test('the major tag refuses a release commit that is not on the main of the remote', function () {
    // On the local main only, and ahead of v1, so nothing else is wrong.
    releaseVersion('v1.2.0');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'is not on main');
    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0', 'ROLLBACK=1'], 'is not on main');
});

test('the major tag refuses a release commit without a build', function () {
    releaseGit('rm', '-q', 'builds/glimpse');
    releaseGit('commit', '-qm', 'Remove the build');
    releaseGit('push', 'origin', 'main', 'HEAD:refs/tags/v1.2.0');
    publishRelease('v1.2.0');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'Could not read builds/glimpse at v1.2.0');
});

test('the major tag refuses when the remote cannot be read', function () {
    releaseVersion('v1.2.0');
    releaseGit('push', 'origin', 'main');
    releaseGit('config', 'remote.origin.uploadpack', 'false');

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.2.0'], 'Could not read origin');
    expectReleaseRefusal(['release', 'VERSION=v1.3.0'], 'Could not read origin');
});

test('the major tag goes back only with ROLLBACK=1', function () {
    $refs = releaseRefs();

    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.0.0'], 'add ROLLBACK=1 to go back');
    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.0.0', 'ROLLBACK=0'], 'add ROLLBACK=1 to go back');
    expectReleaseRefusal(['update-major-tag', 'VERSION=v1.0.0', 'ROLLBACK=no'], 'add ROLLBACK=1 to go back');

    $process = releaseMake('update-major-tag', 'VERSION=v1.0.0', 'ROLLBACK=1');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($process->getOutput())->toContain('old: '.$this->current)
        ->and($process->getOutput())->toContain('new: '.$this->first)
        ->and(releaseRefs())->toEqual(['refs/tags/v1' => $this->first] + $refs);
});

test('ROLLBACK=1 in the environment does not let the major tag go back', function (string ...$make) {
    $refs = releaseRefs();
    $process = new Process([...$make, 'update-major-tag', 'VERSION=v1.0.0'], workspace(), ['ROLLBACK' => '1'] + releaseEnvironment());
    $process->run();

    expect($process->isSuccessful())->toBeFalse($process->getOutput())
        ->and($process->getErrorOutput())->toContain('add ROLLBACK=1 to go back')
        ->and(releaseRefs())->toBe($refs);
})->with([['make'], ['make', '-e']]);

test('a major tag that changes while it is checked is left alone', function (string $version, string $major, string $rollback) {
    releaseVersion($version);
    releaseGit('push', 'origin', 'main');
    $refs = releaseRefs();

    // A git that lets somebody else change the tag just before the push.
    file_put_contents($this->configHome.'/bin/git', sprintf(
        "#!/bin/sh\n[ \"\$1\" != push ] || %1\$s --git-dir=%2\$s update-ref refs/tags/%3\$s %4\$s\nexec %1\$s \"\$@\"\n",
        escapeshellarg((string) (new ExecutableFinder)->find('git')), escapeshellarg(releaseRemote()), $major, $this->first,
    ));
    chmod($this->configHome.'/bin/git', 0755);

    $process = releaseMake('update-major-tag', 'VERSION='.$version, 'ROLLBACK='.$rollback);

    expect($process->isSuccessful())->toBeFalse($process->getOutput())
        ->and($process->getErrorOutput())->toContain('Could not move '.$major)
        ->and(releaseRefs())->toEqual(['refs/tags/'.$major => $this->first] + $refs);
})->with([
    'moved' => ['v1.2.0', 'v1', ''],
    'moved during a rollback' => ['v1.2.0', 'v1', '1'],
    'created' => ['v2.0.0', 'v2', ''],
]);

test('an unsafe or unknown version is refused before it reaches a command', function (string $target) {
    $refs = releaseRefs();

    foreach ([
        'v1.0.0;touch x',
        'v1.0.0 && touch x',
        'v1.0.0$(touch x)',
        'v1.0.0$(shell touch x)',
        'v1.0.0`touch x`',
        'v1.0.0";touch x;"',
        "v1.0.0'",
        "v1.0.0\ntouch x",
        "v1.0.0\n",
        '',
        'v1',
        'v1.0',
        '1.0.0',
        'v01.0.0',
        'v1.0.0.0',
        'v1.0.0-',
        'v1.0.0-preview.1',
        'v1.0.0-rc.1.2',
        'v1.0.0-p1',
    ] as $version) {
        $process = releaseMake($target, 'VERSION='.$version);

        expect($process->isSuccessful())->toBeFalse($version)
            ->and($process->getErrorOutput())->toContain('VERSION must be the tag name')
            ->and(file_exists(workspace().'/x'))->toBeFalse($version);
    }

    expect(releaseCommands())->toBe('')
        ->and(releaseRefs())->toBe($refs);
})->with(['check-version', 'build', 'release', 'update-major-tag']);

test('every accepted prerelease is unstable for self-update', function () {
    foreach (['v1.2.0-rc.1', 'v1.2.0-rc1', 'v1.2.0-rc', 'v1.2.0-beta.12', 'v1.2.0-alpha.1'] as $version) {
        expect(releaseMake('check-version', 'VERSION='.$version)->isSuccessful())->toBeTrue($version)
            ->and((new VersionParser)->isStable($version))->toBeFalse($version);
    }
});

test('a release is built and published without moving the major tag', function (string $version, bool $prerelease) {
    // A bare push would follow all of this and publish or overwrite major tags.
    releaseGit('tag', 'v1', $this->first);
    releaseGit('tag', '-a', '-m', 'Not pushed', 'v2', $this->first);
    releaseGit('config', 'push.followTags', 'true');
    releaseGit('config', '--add', 'remote.origin.push', 'refs/heads/main');
    releaseGit('config', '--add', 'remote.origin.push', '+refs/tags/v1');
    $refs = releaseRefs();

    $process = releaseMake('release', 'VERSION='.$version);
    $commit = releaseGit('rev-parse', 'HEAD');

    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
        ->and($commit)->not->toBe($this->current)
        ->and(releaseGit('log', '-1', '--format=%s'))->toBe('Build '.$version)
        ->and(releaseRefs())->toEqual(['refs/heads/main' => $commit] + $refs)
        ->and(array_map(trim(...), explode("\n", trim(releaseCommands()))))->toBe([
            'composer install --no-interaction',
            'composer test',
            'glimpse app:build glimpse --build-version='.$version,
            "gh release create $version builds/glimpse --repo ".releaseRemote()." --title $version --generate-notes --target $commit".($prerelease ? ' --prerelease' : ''),
        ])
        ->and($process->getOutput())->toContain("Released $version at commit $commit.")
        ->and($process->getOutput())->toContain('try the workflows live at that commit')
        ->and(str_contains($process->getOutput(), 'make update-major-tag VERSION='.$version))->toBe(! $prerelease);
})->with([['v1.2.0', false], ['v1.2.0-rc.1', true]]);

test('a release does not overwrite a main that moved while it was built', function () {
    $other = releaseGit('commit-tree', 'HEAD^{tree}', '-p', 'HEAD', '-m', 'Pushed by somebody else');
    releaseGit('push', 'origin', $other.':refs/heads/other');
    $refs = releaseRefs();
    file_put_contents($this->configHome.'/race.sh', sprintf(
        'git --git-dir=%s update-ref refs/heads/main %s', escapeshellarg(releaseRemote()), $other,
    ));

    $process = releaseMake('release', 'VERSION=v1.2.0');

    expect($process->isSuccessful())->toBeFalse($process->getOutput())
        ->and(releaseRefs())->toEqual(['refs/heads/main' => $other] + $refs)
        ->and(releaseCommands())->toContain('glimpse app:build')
        ->and(releaseCommands())->not->toContain('gh release create');
});

test('a release is refused before it builds, commits or pushes anything', function (Closure $arrange, string $message) {
    $arrange->call($this);
    $head = releaseGit('rev-parse', 'HEAD');

    expectReleaseRefusal(['release', 'VERSION=v1.2.0'], $message);

    expect(releaseCommands())->toBe('')
        ->and(releaseGit('rev-parse', 'HEAD'))->toBe($head)
        ->and(file_get_contents(workspace().'/builds/glimpse'))->not->toBe('v1.2.0');
})->with([
    'ahead of main' => [
        fn () => releaseGit('commit', '--allow-empty', '-qm', 'Not pushed'),
        'HEAD is not the commit of main on origin',
    ],
    // The tracking branch still says that nothing changed.
    'behind main' => [
        function () {
            releaseGit('commit', '--allow-empty', '-qm', 'Pushed by somebody else');
            releaseGit('push', 'origin', 'main');
            releaseGit('reset', '-q', '--hard', $this->current);
            releaseGit('update-ref', 'refs/remotes/origin/main', $this->current);
        },
        'HEAD is not the commit of main on origin',
    ],
    'tag on the remote' => [
        fn () => releaseGit('push', 'origin', $this->first.':refs/tags/v1.2.0'),
        'The tag v1.2.0 already exists on origin.',
    ],
    'local tag' => [
        fn () => releaseGit('tag', 'v1.2.0', $this->first),
        'The tag v1.2.0 already exists locally.',
    ],
    'another branch' => [
        fn () => releaseGit('checkout', '-q', '-b', 'topic'),
        'Releases are cut from main.',
    ],
    'dirty tree' => [
        fn () => file_put_contents(workspace().'/untracked.txt', 'Not committed'),
        'Working tree is dirty',
    ],
    // The real file, so the check has to know how the constant is written.
    'empty public token' => [
        function () {
            mkdir(workspace().'/app/Glimpse', 0755, true);
            file_put_contents(workspace().'/app/Glimpse/Config.php', preg_replace(
                "/(PUBLIC_TOKEN = ')[^']+'/", "$1'", (string) file_get_contents(base_path('app/Glimpse/Config.php')),
            ));
            releaseGit('add', 'app');
            releaseGit('commit', '-qm', 'Empty the token');
            releaseGit('push', 'origin', 'main');
        },
        'Config::PUBLIC_TOKEN is empty.',
    ],
]);
