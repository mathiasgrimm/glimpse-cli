<?php

/**
 * Guards the release targets of the Makefile.
 *
 * Other repositories call this repository's workflows at the moving major tag
 * (v1), so a wrong move reaches all of them at once. The checks for that move
 * read the remote, never the local branch or tags, and any answer from git or
 * gh that is missing or not understood refuses.
 *
 * Run via the Makefile, which passes VERSION and ROLLBACK in the environment:
 *   check-version     VERSION is a version this project can release
 *   check-release     VERSION can be released from the current commit
 *   update-major-tag  move the major tag to the commit of a published release
 */
$version = (string) getenv('VERSION');

// The suffixes are ones that self-update recognises as unstable. It ignores
// GitHub's prerelease flag and takes any other suffix for a stable version.
$number = '(?:0|[1-9][0-9]*)';
$stable = "v$number\\.$number\\.$number";

if (preg_match("/\\A$stable(?:-(?:alpha|beta|rc)(?:\\.?[0-9]+)?)?\\z/", $version) !== 1) {
    refuse('VERSION must be the tag name, vX.Y.Z or a prerelease such as vX.Y.Z-rc.1 (alpha, beta or rc).');
}

match ($argv[1] ?? '') {
    'check-version' => null,
    'check-release' => checkRelease($version),
    'update-major-tag' => preg_match("/\\A$stable\\z/", $version) === 1
        ? updateMajorTag($version, getenv('ROLLBACK') === '1')
        : refuse("$version is a prerelease; the major tag only moves to stable versions."),
    default => refuse('Usage: release-guard.php check-version|check-release|update-major-tag'),
};

function checkRelease(string $version): void
{
    // Read from origin itself: a tracking branch can be out of date.
    $refs = remoteRefs(['refs/heads/main', 'refs/tags/v*']);

    if (trim(output(['git', 'rev-parse', '--verify', 'HEAD'], 'Could not read HEAD')) !== $refs['refs/heads/main']) {
        refuse('HEAD is not the commit of main on origin; pull or push first.');
    }

    if (isset($refs["refs/tags/$version"])) {
        refuse("The tag $version already exists on origin.");
    }

    if (output(['git', 'for-each-ref', "refs/tags/$version"], 'Could not read the local tags') !== '') {
        refuse("The tag $version already exists locally.");
    }

    checkPins($refs);
}

/**
 * The workflow that init writes calls the reusable workflows at the commit of
 * a stable version tag on origin. It does not check that the tag has a
 * published release.
 *
 * @param  array<string, string>  $refs  main and all version tags of origin
 */
function checkPins(array $refs): void
{
    global $stable;

    $file = 'app/Commands/InitCommand.php';
    $code = @file_get_contents(dirname(__DIR__).'/'.$file);

    if ($code === false) {
        refuse("Could not read $file.");
    }

    preg_match_all('~uses: mathiasgrimm/glimpse-cli/[^@\s]+(.*)$~m', $code, $matches);
    $pins = array_unique($matches[1]);

    if (count($matches[1]) < 2) {
        refuse("Could not find both workflow pins in $file.");
    }

    if (count($pins) !== 1) {
        refuse("The workflow pins in $file are not the same.");
    }

    if (preg_match("/\A@([0-9a-f]{40}) # ($stable)\z/", $pins[0], $match) !== 1) {
        refuse("The workflow pins in $file must be a full commit with its version, such as @<commit> # vX.Y.Z.");
    }

    [, $commit, $pinned] = $match;
    $tagged = $refs["refs/tags/$pinned^{}"] ?? $refs["refs/tags/$pinned"] ?? null;

    if ($tagged === null) {
        refuse("The workflow pins in $file name $pinned, which does not exist on origin.");
    }

    if ($tagged !== $commit) {
        refuse("The workflow pins in $file are not the commit of $pinned on origin ($tagged).");
    }

    $newest = $pinned;

    foreach (array_keys($refs) as $ref) {
        $tag = substr($ref, strlen('refs/tags/'));

        if (preg_match("/\A$stable\z/", $tag) === 1 && version_compare(substr($tag, 1), substr($newest, 1), '>')) {
            $newest = $tag;
        }
    }

    if ($newest !== $pinned) {
        fwrite(STDERR, "Warning: init pins the workflows to $pinned, but the newer stable tag $newest exists on origin. Raise the pins in $file with a PR.\n");
    }
}

function updateMajorTag(string $version, bool $rollback): void
{
    $major = explode('.', $version)[0];

    // The release comes first: its tag is locked once it is published and
    // immutable, so the refs read after it are the ones it was made from.
    $digest = releaseDigest($version);

    // An annotated tag has a second, peeled entry (^{}) with its commit.
    $refs = remoteRefs([
        'refs/heads/main',
        "refs/tags/$version", "refs/tags/$version^{}",
        "refs/tags/$major", "refs/tags/$major^{}",
    ]);
    $main = $refs['refs/heads/main'];
    $commit = $refs["refs/tags/$version^{}"] ?? $refs["refs/tags/$version"] ?? null;
    $oldTag = $refs["refs/tags/$major"] ?? null;
    $oldCommit = $refs["refs/tags/$major^{}"] ?? $oldTag;

    if ($commit === null) {
        refuse("The tag $version does not exist on origin.");
    }

    output([
        'git', 'fetch', '--quiet', '--no-tags', '--no-write-fetch-head', 'origin',
        'refs/heads/main', "refs/tags/$version", ...($oldTag === null ? [] : ["refs/tags/$major"]),
    ], 'Could not fetch from origin');

    if (! isAncestor($commit, $main)) {
        refuse("$version ($commit) is not on main.");
    }

    $phar = output(['git', 'cat-file', 'blob', "$commit:builds/glimpse"], "Could not read builds/glimpse at $version");

    if ('sha256:'.hash('sha256', $phar) !== $digest) {
        refuse("builds/glimpse at $version is not the binary attached to its release.");
    }

    if ($commit === $oldCommit) {
        echo "$major is already at $version ($commit).\n";

        return;
    }

    if (! $rollback && $oldCommit !== null && ! isAncestor($oldCommit, $commit)) {
        refuse("$version ($commit) does not come after $major ($oldCommit); add ROLLBACK=1 to go back.");
    }

    // The lease refuses if the tag changed since it was read above. With an
    // empty value it demands that the tag does not exist.
    output([
        'git', 'push', '--quiet', '--no-follow-tags', "--force-with-lease=refs/tags/$major:$oldTag",
        'origin', "$commit:refs/tags/$major",
    ], "Could not move $major");

    echo "Moved $major to $version.\n  old: ".($oldCommit ?? 'none')."\n  new: $commit\n";
}

/**
 * The digest of the PHAR attached to a published, stable, immutable release.
 */
function releaseDigest(string $version): string
{
    // Without --repo, GH_REPO or gh's default repository could answer instead.
    $origin = trim(output(['git', 'remote', 'get-url', 'origin'], 'Could not read the URL of origin'));
    $release = json_decode(output(
        ['gh', 'release', 'view', $version, '--repo', $origin, '--json', 'isDraft,isPrerelease,isImmutable,tagName,assets'],
        "Could not read the release $version",
    ), true);

    if (! is_array($release) || ($release['tagName'] ?? null) !== $version || ! is_array($release['assets'] ?? null)) {
        refuse("Could not understand the release $version.");
    }

    if (($release['isDraft'] ?? null) !== false) {
        refuse("The release $version is not published.");
    }

    if (($release['isPrerelease'] ?? null) !== false) {
        refuse("The release $version is marked as a prerelease.");
    }

    if (($release['isImmutable'] ?? null) !== true) {
        refuse("The release $version is not immutable.");
    }

    $digest = array_column($release['assets'], 'digest', 'name')['glimpse'] ?? null;

    if (! is_string($digest) || preg_match('/\Asha256:[0-9a-f]{64}\z/', $digest) !== 1) {
        refuse("The release $version has no glimpse asset with a sha256 digest.");
    }

    return $digest;
}

/**
 * The named refs that exist on origin, read in one request. Main must be one
 * of them.
 *
 * @param  list<string>  $names
 * @return array<string, string>
 */
function remoteRefs(array $names): array
{
    $refs = [];

    foreach (explode("\n", trim(output(['git', 'ls-remote', 'origin', ...$names], 'Could not read origin'))) as $line) {
        if (preg_match('/\A([0-9a-f]{40,64})\t(refs\/\S+)\z/', $line, $match) !== 1) {
            refuse('Could not understand the refs of origin.');
        }

        $refs[$match[2]] = $match[1];
    }

    return isset($refs['refs/heads/main']) ? $refs : refuse('Could not find main on origin.');
}

function isAncestor(string $ancestor, string $commit): bool
{
    [$exitCode, , $error] = run(['git', 'merge-base', '--is-ancestor', $ancestor, $commit]);

    return match ($exitCode) {
        0 => true,
        1 => false,
        default => refuse("Could not compare $ancestor with $commit: $error"),
    };
}

/**
 * @param  list<string>  $command
 */
function output(array $command, string $failure): string
{
    [$exitCode, $output, $error] = run($command);

    return $exitCode === 0 ? $output : refuse("$failure: $error");
}

/**
 * @param  list<string>  $command
 * @return array{int, string, string}
 */
function run(array $command): array
{
    // Errors go to a file: reading two pipes in turn could block.
    $errors = tmpfile();
    $process = $errors === false ? false : @proc_open($command, [1 => ['pipe', 'w'], 2 => $errors], $pipes);

    if ($process === false) {
        refuse("Could not run $command[0].");
    }

    $output = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exitCode = proc_close($process);
    rewind($errors);

    return [$exitCode, $output, trim((string) preg_replace('/\s+/', ' ', (string) stream_get_contents($errors)))];
}

function refuse(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}
