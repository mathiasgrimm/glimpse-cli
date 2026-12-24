<?php

use MathiasGrimm\GlimpseCli\Commands\InitCommand;
use MathiasGrimm\GlimpseCli\Support\BaselineFile;
use MathiasGrimm\GlimpsePhp\ApiException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Fixtures\Images;

/**
 * Strictly equal, except that the order of the keys does not matter, as in
 * YAML itself.
 */
expect()->extend('toBeMapping', function (array $expected) {
    $actual = $this->value;
    ksort($actual);
    ksort($expected);
    expect($actual)->toBe($expected);

    return $this;
});

/**
 * A workflow file of this repository, parsed.
 *
 * @return array<string, mixed>
 */
function workflow(string $file): array
{
    return Yaml::parseFile(base_path('.github/workflows/'.$file));
}

/**
 * A job of a workflow, the first one by default. Only the reusable workflows
 * have more than one. Any other job would escape the assertions below, so it
 * fails here.
 *
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function workflowJob(array $workflow, ?string $name = null): array
{
    $names = array_keys($workflow['jobs']);
    expect($names)->toBeIn([['process', 'publish', 'link'], ['check', 'skip', 'reply'], [$names[0]]]);

    return $workflow['jobs'][$name ?? $names[0]];
}

/**
 * What a step is known by: the action it uses without its version, or its
 * name when it runs a script.
 *
 * @param  array<string, mixed>  $step
 */
function workflowStepId(array $step): string
{
    return isset($step['uses']) ? explode('@', $step['uses'])[0] : $step['name'];
}

/**
 * The steps of a workflow's job with the given action or name, in order.
 *
 * @param  array<string, mixed>  $workflow
 * @return non-empty-list<array<string, mixed>>
 */
function workflowSteps(array $workflow, string $id, ?string $job = null): array
{
    $steps = array_filter(workflowJob($workflow, $job)['steps'], fn (array $step): bool => workflowStepId($step) === $id);

    return array_values($steps) ?: throw new RuntimeException("The workflow has no step [{$id}].");
}

/**
 * The first step of a workflow's job with the given action or name.
 *
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function workflowStep(array $workflow, string $id, ?string $job = null): array
{
    return workflowSteps($workflow, $id, $job)[0];
}

/**
 * The inputs of the two checkouts of the first job of a workflow: first the
 * CLI, then the repository of the caller.
 *
 * @return array{cli: array<string, mixed>, caller: array<string, mixed>}
 */
function workflowCheckouts(string $file): array
{
    $steps = workflowSteps(workflow($file), 'actions/checkout');
    expect($steps)->toHaveCount(2);

    return ['cli' => $steps[0]['with'], 'caller' => $steps[1]['with']];
}

/**
 * Replace the expressions in a workflow value the way GitHub does before a
 * step runs: a name, or the first of several names that has a value. An
 * expression the test does not know is an error.
 *
 * @param  array<string, mixed>  $context
 */
function resolveExpressions(string $value, array $context): string
{
    return (string) preg_replace_callback('/\$\{\{ *(.+?) *\}\}/', function (array $match) use ($context): string {
        $value = '';
        foreach (explode(' || ', $match[1]) as $name) {
            array_key_exists($name, $context) || throw new RuntimeException("Unexpected expression [{$match[1]}].");
            $value = (string) $context[$name];
            if ($value !== '') {
                break;
            }
        }

        return $value;
    }, $value);
}

/**
 * The function of GitHub expressions with this name. It ignores case.
 */
function startsWith(?string $text, string $start): bool
{
    return str_starts_with(strtolower((string) $text), strtolower($start));
}

/**
 * The function of GitHub expressions with this name, for text. It ignores case.
 */
function contains(?string $text, string $part): bool
{
    return str_contains(strtolower((string) $text), strtolower($part));
}

/**
 * What GitHub knows about an event for the given destination branch: a push to
 * it, or the merge of a pull request into it. A property that the event does
 * not have is null.
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function githubEvent(string $event = 'push', string $branch = 'main', array $changes = []): array
{
    $push = $event === 'push';

    return array_replace([
        'github.event_name' => $event,
        // The events of a pull request do not run on its base.
        'github.ref_name' => match ($event) {
            'push' => $branch,
            'pull_request', 'pull_request_review_comment' => '7/merge',
            default => 'the-default-branch',
        },
        'github.ref_type' => 'branch',
        'github.event.deleted' => $push ? false : null,
        'github.event.pull_request.merged' => $push ? null : true,
        'github.event.pull_request.base.ref' => $push ? null : $branch,
        'github.event.comment.body' => null,
    ], $changes);
}

/**
 * The environment of a step that runs the CLI: the given script in place of
 * the PHAR, and the PHP of this test run as php. That is a bash script
 * because a symlink would change where PHP looks for its configuration.
 *
 * @return array{PATH: string, RUNNER_TEMP: string}
 */
function runnerWithCli(string $script): array
{
    $bin = test()->configHome.'/bin';
    mkdir($bin, 0755, true);
    file_put_contents($bin.'/php', "#!/bin/bash\nexec ".escapeshellarg(PHP_BINARY).' "$@"'."\n");
    chmod($bin.'/php', 0755);

    $temp = test()->configHome.'/runner temp';
    mkdir($temp);
    symlink($script, $temp.'/glimpse');

    return ['PATH' => $bin.':'.getenv('PATH'), 'RUNNER_TEMP' => $temp];
}

/**
 * Runs the reusable workflows as GitHub does: the real scripts, expressions
 * and conditions, with a bare repository as GitHub, a fake gh in front of it, a
 * fake CLI, and a few lines in place of each action.
 */
final class OptimizeRun
{
    /** @var array<string, string> What the CLI finds to optimize, by path. */
    public array $images = [];

    /** @var array<string, array{float|null, float|null}> The SSIMULACRA2 and PSNR that the CLI reports, by path. */
    public array $scores = [];

    public int $cliStatus = 0;

    /** The gh call that fails, by a part of its arguments. */
    public string $ghFails = '';

    /** Where the PR branch moves right after a run has read its head. */
    public string $branchMovesTo = '';

    /** @var list<array<string, mixed>> The PRs of the repository, as in the API. */
    public array $pulls = [];

    /** @var array<string, string> success, failure or skipped, by job. */
    public array $results = [];

    /** @var array<string, string> The outputs of the first job. */
    public array $outputs = [];

    /** @var array<string, string> The permission in the repository, by user. */
    public array $permissions = ['writer' => 'write'];

    /** @var list<string> What happens on GitHub right before each push: arguments of git, run in its repository. */
    public array $beforePush = [];

    /** @var list<array{string, string}> The replies on GitHub: the comment they answer, and their text. */
    public array $replies = [];

    /** @var array<string, string> The log of each script that ran. */
    public array $logs = [];

    /** @var array<string, array{mode: string, contents: string}>|null What the PR step commits. */
    public ?array $published = null;

    /** @var array<string, mixed> The event that starts the workflow. */
    public array $event;

    /** @var array<string, bool|string> The inputs of the caller. */
    public array $inputs = ['quality' => '', 'threshold' => '', 'comments' => true];

    /** @var array<int, array{state: string, body: ?string}> The reviews of people on GitHub, by ID. */
    public array $approvals = [];

    /** @var list<array{state: string, commit: string, body: string, comments: list<array{path: string, body: string}>}> The reviews of the bot on GitHub. */
    public array $reviews = [];

    /** @var list<array<string, mixed>> Reviews of a person that say the same as the bot. */
    public array $copied = [];

    /** @var array<string, string> The outputs of the publish job. */
    public array $described = [];

    private int $run = 0;

    private int $runs = 0;

    private const GH = <<<'PHP'
    <?php
    $run = json_decode(file_get_contents(getenv('FAKE_RUN')), true);
    $git = function (string ...$arguments) use ($run): string {
        exec('git --git-dir='.implode(' ', array_map(escapeshellarg(...), [$run['remote'], ...$arguments])).' 2>/dev/null', $lines, $status);

        return $status === 0 ? implode("\n", $lines) : '';
    };
    $fields = $words = [];
    for ($i = 2; $i < $argc; $i++) {
        match ($argv[$i]) {
            '-f' => [$name, $fields[$name]] = explode('=', $argv[++$i], 2),
            '-H' => $header = $argv[++$i],
            '-F' => [$name, $fields[$name]] = explode('=', $argv[++$i], 2),
            '--method' => $method = $argv[++$i],
            '--paginate' => $paginate = true,
            default => $words[] = $argv[$i],
        };
    }
    $call = $words[0];
    file_put_contents($run['calls'], json_encode(['gh', $call, getenv('GH_TOKEN')])."\n", FILE_APPEND);
    // The first word of a GraphQL call that is not about a branch.
    preg_match('/^(?:mutation|query)\(.*?\) \{ (\w+)(?=.*(reviews)?)/', $fields['query'] ?? '', $operation);
    $operation = str_contains($fields['query'] ?? '', 'reviews(') ? 'reviews' : ($operation[1] ?? '');
    if (count($words) !== 1 || ($run['ghFails'] !== '' && $operation !== '' && str_contains($operation.' '.($fields['path'] ?? ''), $run['ghFails'])) || ($run['ghFails'] !== '' && str_contains(($method ?? 'GET').' '.$call.' ', $run['ghFails']))) {
        fwrite(STDERR, "gh: Server Error (HTTP 500)\n");
        exit(1);
    }
    if (is_file($run['reviews'])) {
        $run['botReviews'] = json_decode(file_get_contents($run['reviews']), true);
    }
    $changed = fn (): array => array_filter(explode("\0", $git('diff', '--name-only', '-z', 'main...automation/glimpse-main')));
    $answer = function (array $reviews, array $data) use ($run, $operation): never {
        file_put_contents($run['reviews'], json_encode($reviews));
        // GitHub did it, but the answer got lost.
        if ($run['ghFails'] === 'after '.$operation) {
            exit(1);
        }
        exit(json_encode(['data' => $data]));
    };
    $pending = array_search('PENDING', array_column($run['botReviews'], 'state'), true);
    if ($operation === 'reviews') {
        [$fields['owner'], $fields['name'], $fields['pull']] === ['owner', 'repo', '7'] || exit(1);
        echo json_encode(['data' => ['repository' => ['pullRequest' => ['id' => 'PR_7', 'state' => 'OPEN', 'headRefOid' => $git('rev-parse', 'refs/heads/automation/glimpse-main'), 'reviews' => ['nodes' => [
            ['id' => 'somebody else', 'body' => '<!-- glimpse-score-comments -->', 'viewerDidAuthor' => false],
            ...($pending === false ? [] : [['id' => 'R_'.$pending, 'body' => $run['botReviews'][$pending]['body'], 'viewerDidAuthor' => true]]),
        ]]]]]]);
    } elseif ($operation === 'deletePullRequestReview' && $fields['review'] === 'R_'.$pending) {
        unset($run['botReviews'][$pending]);
        $answer(array_values($run['botReviews']), ['deletePullRequestReview' => []]);
    } elseif ($operation === 'addPullRequestReview' && $pending === false && $fields['pull'] === 'PR_7') {
        $run['botReviews'][] = ['state' => 'PENDING', 'commit' => $fields['commit'], 'body' => $fields['body'], 'comments' => []];
        $answer($run['botReviews'], ['addPullRequestReview' => ['pullRequestReview' => ['id' => 'R_'.array_key_last($run['botReviews'])]]]);
    } elseif ($operation === 'addPullRequestReviewThread' && $fields['review'] === 'R_'.$pending && str_contains($fields['query'], 'subjectType: FILE')
        // Only a file that the PR changes can get a comment.
        && $git('--literal-pathspecs', 'diff', '--name-only', 'main...automation/glimpse-main', '--', $fields['path']) !== '') {
        $run['botReviews'][$pending]['comments'][] = ['path' => $fields['path'], 'body' => $fields['body']];
        $answer($run['botReviews'], ['addPullRequestReviewThread' => ['thread' => ['id' => 'T']]]);
    } elseif ($operation === 'submitPullRequestReview' && $fields['review'] === 'R_'.$pending && str_contains($fields['query'], 'event: COMMENT')) {
        $run['botReviews'][$pending]['state'] = 'COMMENTED';
        $answer($run['botReviews'], ['submitPullRequestReview' => ['pullRequestReview' => ['state' => 'COMMENTED']]]);
    } elseif ($call === 'repos/owner/repo/pulls/7/comments?per_page=100') {
        // A person can copy a comment of the bot. Each page is its own list.
        foreach ([['user' => 'somebody', 'reviews' => $run['copied']], ['user' => 'github-actions[bot]', 'reviews' => $run['botReviews']]] as $page) {
            $comments = array_merge(...array_column(array_filter($page['reviews'], fn (array $review): bool => $review['state'] !== 'PENDING'), 'comments'));
            echo json_encode(array_map(fn (array $comment): array => $comment + ['user' => ['login' => $page['user']]], $comments));
            if (! isset($paginate)) {
                break;
            }
        }
    } elseif ($call === 'repos/owner/repo/pulls/7/reviews?per_page=100') {
        // One on each page.
        foreach ($run['approvals'] as $id => $review) {
            echo json_encode([$review + ['id' => $id]]);
            if (! isset($paginate)) {
                break;
            }
        }
    } elseif ($call === 'repos/owner/repo/pulls/7/files?per_page=100') {
        // In the order of GitHub, which is not that of the alphabet here.
        foreach (array_reverse($changed()) as $file) {
            echo json_encode([['filename' => $file, 'sha' => $git('rev-parse', 'automation/glimpse-main:'.$file)]]);
            if (! isset($paginate)) {
                break;
            }
        }
    } elseif (preg_match('~^repos/owner/repo/pulls/7/reviews/(\d+)/dismissals$~', $call, $match) && $method === 'PUT' && $fields['event'] === 'DISMISS' && ($fields['message'] ?? '') !== '') {
        file_put_contents($run['dismissed'], $match[1]."\n", FILE_APPEND);
    } elseif ($call === 'graphql') {
        if ([$fields['owner'], $fields['name']] !== ['owner', 'repo']) {
            exit(1);
        }
        $head = $git('rev-parse', '--verify', '--quiet', $fields['ref']);
        if ($run['ghFails'] === 'no repository') {
            exit('{"data":{"repository":null}}');
        }
        echo json_encode(['data' => ['repository' => ['ref' => $head === '' ? null : ['target' => ['oid' => $head]]]]]);
        if ($run['branchMovesTo'] !== '') {
            $git('update-ref', $fields['ref'], $run['branchMovesTo']);
        }
    } elseif ($call === 'repos/owner/repo/pulls' && $method === 'GET') {
        echo json_encode(array_values(array_filter($run['pulls'], fn (array $pull): bool => $pull['state'] === $fields['state']
            && $pull['base']['ref'] === $fields['base']
            && explode('/', $pull['head']['repo']['full_name'])[0].':'.$pull['head']['ref'] === $fields['head'])));
    } elseif (preg_match('~^repos/owner/repo/git/trees/(.+)$~', $call, $match) && $git('rev-parse', $match[1].'^{tree}') !== '') {
        preg_match_all('/^(\d+) (\w+) (\w+)\t(.+)$/m', $git('ls-tree', $match[1]), $entries, PREG_SET_ORDER);
        echo json_encode(['truncated' => $run['ghFails'] === 'truncated', 'tree' => array_map(
            fn (array $entry): array => ['path' => $entry[4], 'mode' => $entry[1], 'type' => $entry[2], 'sha' => $entry[3]],
            $entries,
        )]);
    } elseif (preg_match('~^repos/owner/repo/git/blobs/(\w+)$~', $call, $match) && $header === 'Accept: application/vnd.github.raw+json') {
        echo $git('cat-file', 'blob', $match[1]);
    } elseif (preg_match('~^repos/owner/repo/collaborators/(.+)/permission$~', $call, $match) && isset($run['permissions'][$match[1]])) {
        echo json_encode(['permission' => $run['permissions'][$match[1]]]);
    } elseif ($call === 'repos/owner/repo/pulls/7' && ($method ?? '') === 'PATCH') {
        file_put_contents($run['body'], $fields['body']);
        echo '{"number":7}';
    } elseif ($call === 'repos/owner/repo/pulls/7' && $run['pulls'] !== []) {
        echo json_encode($run['pulls'][0] + ['changed_files' => count($changed())]);
    } elseif (preg_match('~^repos/owner/repo/pulls/7/comments/(\d+)/replies$~', $call, $match) && $method === 'POST') {
        file_put_contents($run['replies'], json_encode([$match[1], $fields['body']])."\n", FILE_APPEND);
        echo "The answer of GitHub\n";
    } else {
        // Like the real gh, which prints the answer also when it is an error.
        echo '{"message":"Not Found","permission":"admin","status":"404"}';
        fwrite(STDERR, "gh: Not Found (HTTP 404)\n");
        exit(1);
    }
    PHP;

    /** The real git, with something else happening on GitHub before a push. */
    private const GIT = <<<'BASH'
    #!/bin/bash
    for argument; do
        if [[ "$argument" == push && -s "$BEFORE_PUSH" ]]; then
            next=$(head -n 1 "$BEFORE_PUSH")
            tail -n +2 "$BEFORE_PUSH" > "$BEFORE_PUSH.rest"
            mv "$BEFORE_PUSH.rest" "$BEFORE_PUSH"
            "$REAL_GIT" --git-dir="$REMOTE" $next
        fi
    done
    exec "$REAL_GIT" "$@"
    BASH;

    /** Like the real check --fix, with the images to optimize given by the test. */
    private const CLI = <<<'PHP'
    <?php
    use MathiasGrimm\GlimpseCli\Support\BaselineFile;

    $run = json_decode(file_get_contents(getenv('FAKE_RUN')), true);
    require $run['autoload'];
    file_put_contents($run['calls'], json_encode(['cli', array_slice($argv, 1), getenv('GLIMPSE_TOKEN'), getenv('GH_TOKEN')])."\n", FILE_APPEND);
    if ($run['cliStatus'] !== 0) {
        exit($run['cliStatus']);
    }
    $root = getcwd();
    $images = array_map(base64_decode(...), $run['images']);
    foreach (preg_grep('/^--skips-from=/', $argv) as $option) {
        $baseline = BaselineFile::load($root, forUpdate: true);
        $files = array_map(fn (string $path): string => $root.'/'.$path, array_combine(array_keys($images), array_keys($images)));
        if ($baseline->carrySkips(BaselineFile::read(substr($option, 13)), $files) !== []) {
            $baseline->save($root);
        }
        unset($baseline);
    }
    $report = ['version' => 1, 'images' => []];
    foreach ($images as $path => $contents) {
        if (BaselineFile::load($root)->skips($path, $root.'/'.$path)) {
            continue;
        }
        [$ssimulacra2, $psnr] = $run['scores'][$path] ?? [null, null];
        $report['images'][] = [
            'file' => $path,
            'before' => hash_file('sha256', $root.'/'.$path),
            'after' => hash('sha256', $contents),
            'ssimulacra2' => $ssimulacra2,
            'psnr' => $psnr,
        ];
        file_put_contents($root.'/'.$path, $contents);
        if (is_file($root.'/'.BaselineFile::FILENAME)) {
            $baseline = BaselineFile::load($root, forUpdate: true);
            $baseline->record($path, $root.'/'.$path, 'optimize');
            $baseline->save($root);
        }
    }
    foreach (preg_grep('/^--report=/', $argv) as $option) {
        file_put_contents(substr($option, 9), json_encode($report));
    }
    PHP;

    public function __construct(private readonly string $root)
    {
        $this->event = githubEvent();
        mkdir($root.'/bin', 0755, true);
        foreach (['php' => '', 'gh' => escapeshellarg($root.'/gh.php')] as $name => $script) {
            file_put_contents($root.'/bin/'.$name, "#!/bin/bash\nexec ".escapeshellarg(PHP_BINARY).' '.$script.' "$@"'."\n");
            chmod($root.'/bin/'.$name, 0755);
        }
        file_put_contents($root.'/gh.php', self::GH);
        file_put_contents($root.'/bin/git', self::GIT);
        chmod($root.'/bin/git', 0755);
        $this->git(['init', '--quiet', '--bare', '--initial-branch=main', $root.'/remote.git'], $root);
        // As on GitHub, for a clone without the images.
        $this->git(['config', 'uploadpack.allowFilter', 'true'], $root.'/remote.git');
        mkdir($root.'/owner');
        symlink($root.'/remote.git', $root.'/owner/repo');
        $this->git(['clone', '--quiet', $root.'/remote.git', $root.'/author'], $root);
    }

    /**
     * Commit to a branch on GitHub, a new branch starting from main: the given
     * files, where null deletes one, or whatever the callback changes.
     *
     * @param  array<string, string|null>|Closure(string): void  $change
     */
    public function commit(array|Closure $change, string $branch = 'main'): string
    {
        $author = $this->root.'/author';
        $this->git(['fetch', '--quiet', 'origin'], $author);
        $start = $this->head($branch) ?: $this->head('main');
        $this->git(['checkout', '--quiet', '-B', $branch, ...array_filter([$start])], $author);
        if ($change instanceof Closure) {
            $change($author);
        } else {
            foreach ($change as $path => $contents) {
                $contents === null ? unlink($author.'/'.$path) : file_put_contents($author.'/'.$path, $contents);
            }
        }
        $this->git(['add', '--all'], $author);
        $this->git(['commit', '--quiet', '--allow-empty', '--message=A commit'], $author);
        $this->git(['push', '--quiet', 'origin', 'HEAD:refs/heads/'.$branch], $author);

        return $this->head($branch);
    }

    /** Rewrite the last commit of main. */
    public function rewriteMain(): void
    {
        $author = $this->root.'/author';
        $this->git(['commit', '--quiet', '--amend', '--message=Rewritten'], $author);
        $this->git(['push', '--quiet', '--force', 'origin', 'HEAD:refs/heads/main'], $author);
    }

    /** @return list<string> The branches on GitHub. */
    public function branches(): array
    {
        return explode("\n", $this->git(['for-each-ref', '--format=%(refname:lstrip=2)', 'refs/heads'], $this->root.'/remote.git'));
    }

    /**
     * Commit like commit(), but leave the branch where it is: a commit that
     * somebody is about to push.
     *
     * @param  array<string, string|null>|Closure(string): void  $change
     */
    public function prepare(array|Closure $change, string $branch): string
    {
        $head = $this->head($branch);
        $commit = $this->commit($change, $branch);
        $this->move($branch, $head);

        return $commit;
    }

    public function move(string $branch, string $commit): void
    {
        $this->git(['update-ref', 'refs/heads/'.$branch, $commit], $this->root.'/remote.git');
    }

    /**
     * The files that a commit on GitHub changed.
     *
     * @return list<string>
     */
    public function changes(string $commit): array
    {
        return array_values(array_filter(explode("\0", $this->git(['diff-tree', '--no-commit-id', '--name-only', '-r', '-z', $commit], $this->root.'/remote.git'))));
    }

    /**
     * A file in a commit on GitHub.
     *
     * @return array{mode: string, contents: string}|null
     */
    public function file(string $commit, string $path): ?array
    {
        $entry = $this->git(['--literal-pathspecs', 'ls-tree', '--format=%(objectmode) %(objectname)', $commit, '--', $path], $this->root.'/remote.git');
        if ($entry === '') {
            return null;
        }
        [$mode, $blob] = explode(' ', $entry);

        return ['mode' => $mode, 'contents' => (new Process(['git', 'cat-file', 'blob', $blob], $this->root.'/remote.git'))->mustRun()->getOutput()];
    }

    /** One line about a commit on GitHub, in the given format of git log. */
    public function describe(string $commit, string $format): string
    {
        return $this->git(['log', '-1', '--format='.$format, $commit], $this->root.'/remote.git');
    }

    /**
     * What the real CLI writes for a skip in a checkout of a commit.
     *
     * @return array{image: array{mode: string, contents: string}, baseline: string}
     */
    public function skipWithCli(string $commit, string $path, string $source): array
    {
        $clone = $this->root.'/cli '.++$this->runs;
        $this->git(['clone', '--quiet', $this->root.'/remote.git', $clone], $this->root);
        $this->git(['checkout', '--quiet', $commit], $clone);
        (new Process([PHP_BINARY, base_path('glimpse'), 'skip', '--from='.$source, '--', $path], $clone))->mustRun();

        return [
            'image' => ['mode' => is_executable($clone.'/'.$path) ? '100755' : '100644', 'contents' => file_get_contents($clone.'/'.$path)],
            'baseline' => file_get_contents($clone.'/'.BaselineFile::FILENAME),
        ];
    }

    /** @return list<string> The branches on GitHub that have a commit in their history. */
    public function branchesWith(string $commit): array
    {
        return array_values(array_filter(explode("\n", $this->git(['for-each-ref', '--format=%(refname:lstrip=2)', '--contains='.$commit, 'refs/heads'], $this->root.'/remote.git'))));
    }

    /** The commit of a branch on GitHub, or an empty string without it. */
    public function head(string $branch): string
    {
        return $this->git(['for-each-ref', '--format=%(objectname)', 'refs/heads/'.$branch], $this->root.'/remote.git');
    }

    public function deleteBranch(string $branch): void
    {
        $this->git(['update-ref', '-d', 'refs/heads/'.$branch], $this->root.'/remote.git');
    }

    /** @param array<string, mixed> $changes */
    public function openPull(string $source, array $changes = []): void
    {
        $this->pulls[] = array_replace_recursive([
            'state' => 'open',
            'body' => "Optimize images\n\n<!-- glimpse-source: {$source} -->",
            'head' => ['ref' => 'automation/glimpse-main', 'repo' => ['full_name' => 'owner/repo']],
            'base' => ['ref' => 'main'],
        ], $changes);
    }

    /** Where the artifact keeps the new version of an image. */
    public function artifact(string $path): string
    {
        return $this->directory('artifact').'/'.hash('sha256', $path);
    }

    public function artifactBaseline(): string
    {
        return $this->directory('artifact').'/baseline.json';
    }

    /** @return list<string> */
    public function artifactFiles(): array
    {
        return is_dir($this->directory('artifact')) ? array_values(array_diff(scandir($this->directory('artifact')), ['.', '..'])) : [];
    }

    /** Change the entries of the baseline in the artifact. */
    public function editBaseline(Closure $edit): void
    {
        $baseline = json_decode(file_get_contents($this->artifactBaseline()), true);
        $baseline['files'] = $edit($baseline['files']);
        file_put_contents($this->artifactBaseline(), json_encode($baseline));
    }

    /** @return list<array<int, mixed>> The calls of this run to gh or to the CLI. */
    public function calls(string $program): array
    {
        $calls = is_file($this->directory('calls')) ? file($this->directory('calls')) : [];

        return array_values(array_filter(array_map(fn (string $line): array => json_decode($line, true), $calls), fn (array $call): bool => $call[0] === $program));
    }

    public function directory(string $name): string
    {
        return "{$this->root}/run {$this->run}/{$name}";
    }

    public function run(): self
    {
        return $this->process()->publish();
    }

    private function start(): void
    {
        $this->run = ++$this->runs;
        $this->results = $this->outputs = $this->logs = [];
        $this->published = null;
        mkdir($this->directory(''), 0755, true);
    }

    public function process(): self
    {
        $this->start();
        $this->outputs = $this->job('optimize-images.yml', 'process', []);

        return $this;
    }

    /**
     * The skip workflow for a comment on a file of the PR. The callback is what
     * happens while the skip job waits in the queue, and $handover replaces
     * outputs of the check job.
     *
     * @param  array<string, string|null>  $comment
     * @param  array<string, string>  $handover
     */
    public function skip(string $path, array $comment = [], ?Closure $meanwhile = null, array $handover = [], bool $timeout = false): self
    {
        $this->start();
        $event = $this->event;
        $this->event = githubEvent('pull_request_review_comment', $event['github.event.pull_request.base.ref'] ?? 'main', $comment + [
            'github.event.pull_request.number' => '7',
            'github.event.comment.body' => 'glimpse skip',
            'github.event.comment.id' => '501',
            'github.event.comment.in_reply_to_id' => null,
            'github.event.comment.path' => $path,
            'github.event.comment.user.login' => 'writer',
            'github.event.comment.original_commit_id' => $this->head('automation/glimpse-main'),
        ]);
        $this->outputs = $handover + $this->job('skip-image.yml', 'check', []);
        $needs = fn (string $job, array $outputs): array => array_combine(
            array_map(fn (string $name): string => "needs.{$job}.outputs.{$name}", $names = array_keys(workflowJob(workflow('skip-image.yml'), $job)['outputs'])),
            array_map(fn (string $name): string => $outputs[$name] ?? '', $names),
        );

        if ($meanwhile !== null) {
            $state = [$this->run, $this->event, $this->results, $this->outputs, $this->logs];
            $this->event = $event;
            $meanwhile($this);
            [$this->run, $this->event, $this->results, $this->outputs, $this->logs] = $state;
        }
        $outputs = [];
        if ($timeout) {
            $this->results['skip'] = 'cancelled';
        } else {
            $outputs = $this->job('skip-image.yml', 'skip', $needs('check', $this->outputs));
        }
        $this->job('skip-image.yml', 'reply', $needs('check', $this->outputs) + $needs('skip', $outputs));
        $this->event = $event;

        return $this;
    }

    public function publish(): self
    {
        $needs = [];
        if ((workflowJob(workflow('optimize-images.yml'), 'publish')['needs'] ?? null) === 'process') {
            foreach (array_keys(workflowJob(workflow('optimize-images.yml'))['outputs']) as $name) {
                $needs["needs.process.outputs.{$name}"] = $this->outputs[$name] ?? '';
            }
        }

        $this->described = $this->job('optimize-images.yml', 'publish', $needs);

        return $this;
    }

    /** The last job of the optimization workflow, which run() leaves out. A repeated job starts on a new machine. */
    public function link(): self
    {
        if (is_dir($this->directory('link'))) {
            rename($this->directory('link'), $this->directory('link '.uniqid()));
        }
        $needs = [];
        foreach (array_keys(workflowJob(workflow('optimize-images.yml'), 'publish')['outputs']) as $name) {
            $needs["needs.publish.outputs.{$name}"] = $this->described[$name] ?? '';
        }
        $this->job('optimize-images.yml', 'link', $needs);

        return $this;
    }

    /** What the last run says about its images. */
    public function received(string $file): string
    {
        return $this->directory('artifact').'/'.$file;
    }

    /**
     * Run a job and return its outputs.
     *
     * @param  array<string, string>  $context
     * @return array<string, string>
     */
    private function job(string $file, string $name, array $context): array
    {
        $workflow = workflow($file);
        $job = workflowJob($workflow, $name);
        $temp = $this->directory($name.'/temp');
        $workspace = $this->directory($name.'/workspace');
        mkdir($temp, 0755, true);
        mkdir($workspace);
        $context += $this->event + [
            'github.token' => $name.'-token',
            'secrets.GITHUB_TOKEN' => $name.'-token',
            'secrets.GLIMPSE_TOKEN' => 'personal-token',
            'inputs.quality' => $this->inputs['quality'],
            'inputs.threshold' => $this->inputs['threshold'],
            'inputs.comments' => $this->inputs['comments'],
            'job.workflow_repository' => 'mathiasgrimm/glimpse-cli',
            'job.workflow_sha' => str_repeat('c', 40),
            'runner.temp' => $temp,
        ];
        $env = array_map(fn (string $value): string => resolveExpressions($value, $context), $workflow['env'] ?? []);
        foreach ($env as $variable => $value) {
            $context["env.{$variable}"] = $value;
        }

        if (! $this->holds($job['if'] ?? 'success()', $context, array_diff($this->results, ['success']) === [])) {
            $this->results[$name] = 'skipped';

            return [];
        }
        $success = true;
        foreach ($job['steps'] as $step) {
            // Without a value, as on GitHub, when the step was skipped.
            preg_match_all('/steps\.(\w+)\.outputs\.[\w-]+/', json_encode($step), $outputs, PREG_SET_ORDER);
            foreach ($outputs as [$output, $id]) {
                expect(array_column($job['steps'], 'id'))->toContain($id);
                $context[$output] ??= '';
            }
            if (! $this->holds($step['if'] ?? 'success()', $context, $success)) {
                continue;
            }
            $resolve = fn (array $values): array => array_map(fn (mixed $value): mixed => is_string($value) ? resolveExpressions($value, $context) : $value, $values);
            $id = workflowStepId($step);
            if (isset($step['uses'])) {
                foreach ($this->action($id, $resolve($step['with'] ?? []), $workspace) as $output => $value) {
                    $context["steps.{$step['id']}.outputs.{$output}"] = $value;
                }

                continue;
            }
            file_put_contents($temp.'/script.sh', $step['run']);
            file_put_contents($temp.'/output', '');
            file_put_contents($temp.'/fake.json', json_encode([
                'autoload' => base_path('vendor/autoload.php'),
                'remote' => $this->root.'/remote.git',
                'calls' => $this->directory('calls'),
                'images' => array_map(base64_encode(...), $this->images),
                'pulls' => $this->pulls,
                'ghFails' => $this->ghFails,
                'branchMovesTo' => $name === 'process' ? $this->branchMovesTo : '',
                'cliStatus' => $this->cliStatus,
                'permissions' => $this->permissions,
                'replies' => $temp.'/replies',
                'body' => $temp.'/new-body',
                'reviews' => $temp.'/reviews',
                'botReviews' => $this->reviews,
                'approvals' => $this->approvals,
                'dismissed' => $temp.'/dismissed',
                'copied' => $this->copied,
                'scores' => $this->scores,
            ], JSON_THROW_ON_ERROR));
            file_put_contents($this->root.'/before-push', implode('', array_map(fn (string $line): string => $line."\n", $this->beforePush)));
            $process = new Process(['bash', '--noprofile', '--norc', '-eo', 'pipefail', $temp.'/script.sh'], $workspace, $resolve($step['env'] ?? []) + $env + [
                'PATH' => $this->root.'/bin:'.getenv('PATH'),
                'RUNNER_TEMP' => $temp,
                'GITHUB_OUTPUT' => $temp.'/output',
                'GITHUB_REPOSITORY' => 'owner/repo',
                'GITHUB_REPOSITORY_OWNER' => 'owner',
                'GITHUB_SERVER_URL' => 'file://'.$this->root,
                'FAKE_RUN' => $temp.'/fake.json',
                'BEFORE_PUSH' => $this->root.'/before-push',
                'REMOTE' => $this->root.'/remote.git',
                'REAL_GIT' => (new ExecutableFinder)->find('git'),
                'GH_TOKEN' => false,
                'GLIMPSE_TOKEN' => false,
                'GIT_CONFIG_GLOBAL' => '/dev/null',
            ]);
            $success = $process->run() === 0 && $success;
            $this->logs[$id] = $process->getOutput().$process->getErrorOutput();
            $this->beforePush = file($this->root.'/before-push', FILE_IGNORE_NEW_LINES);
            if (is_file($temp.'/replies')) {
                array_push($this->replies, ...array_map(fn (string $line): array => json_decode($line, true), file($temp.'/replies')));
                unlink($temp.'/replies');
            }
            if (is_file($temp.'/dismissed')) {
                foreach (file($temp.'/dismissed') as $id) {
                    $this->approvals[(int) $id]['state'] = 'DISMISSED';
                }
                unlink($temp.'/dismissed');
            }
            if (is_file($temp.'/reviews')) {
                $this->reviews = json_decode(file_get_contents($temp.'/reviews'), true);
                unlink($temp.'/reviews');
            }
            if (is_file($temp.'/new-body')) {
                $this->pulls[0]['body'] = file_get_contents($temp.'/new-body');
                unlink($temp.'/new-body');
            }
            foreach (file($temp.'/output', FILE_IGNORE_NEW_LINES) as $line) {
                [$output, $value] = explode('=', $line, 2);
                $context["steps.{$step['id']}.outputs.{$output}"] = $value;
            }
        }
        $this->results[$name] = $success ? 'success' : 'failure';
        $outputs = [];
        foreach ($job['outputs'] ?? [] as $output => $value) {
            preg_match('/steps\S+/', $value, $match);
            $outputs[$output] = $context[$match[0]] ?? '';
        }

        return $outputs;
    }

    /**
     * Evaluate a condition. After its names have a value, an expression of
     * GitHub is also one of PHP. All text is in lower case then, because
     * GitHub ignores case when it compares.
     *
     * @param  array<string, mixed>  $context
     */
    public function holds(string $condition, array $context, bool $success): bool
    {
        $context += ['always()' => true, 'success()' => $success, 'failure()' => ! $success, 'cancelled()' => false];
        // Without a status function, GitHub adds success().
        if (! preg_match('/\b(always|success|failure|cancelled)\(\)/', $condition)) {
            $condition = "success() && ({$condition})";
        }
        $code = preg_replace_callback("/'[^']*'|\w+\(\)|[a-z_]+(\.\w+)+/", function (array $match) use ($context): string {
            if ($match[0][0] === "'") {
                return strtolower($match[0]);
            }
            expect(array_keys($context))->toContain($match[0]);
            $value = $context[$match[0]];

            return var_export(is_string($value) ? strtolower($value) : $value, true);
        }, $condition);

        return (bool) eval("return {$code};");
    }

    /**
     * @param  array<string, mixed>  $with
     * @return array<string, string> The outputs of the action that a workflow uses.
     */
    private function action(string $id, array $with, string $workspace): array
    {
        if ($id === 'actions/checkout' && isset($with['path'])) {
            mkdir($workspace.'/'.$with['path'].'/builds', 0755, true);
            file_put_contents($workspace.'/'.$with['path'].'/builds/glimpse', self::CLI);
        } elseif ($id === 'actions/checkout') {
            $this->git(['clone', '--quiet', '--depth='.($with['fetch-depth'] ?? 1), '--branch='.substr($with['ref'], strlen('refs/heads/')), 'file://'.$this->root.'/remote.git', $workspace], $this->root);
        } elseif ($id === 'actions/upload-artifact') {
            mkdir($this->directory('artifact'));
            (new Process(['bash', '-ec', 'cp "$1"/* "$2"', '-', $with['path'], $this->directory('artifact')]))->mustRun();
        } elseif ($id === 'actions/download-artifact') {
            (new Process(['cp', '-R', $this->directory('artifact'), $with['path']]))->mustRun();
        } elseif ($id === 'peter-evans/create-pull-request') {
            $this->pullRequest($with, $workspace);

            return $this->published === [] ? [] : ['pull-request-number' => '7', 'pull-request-head-sha' => $this->head($with['branch'])];
        } else {
            expect($id)->toBe('shivammathur/setup-php');
        }

        return [];
    }

    /**
     * Replace the branch with one commit of everything that changed. Without
     * changes, delete it, which closes its PR.
     *
     * @param  array<string, mixed>  $with
     */
    private function pullRequest(array $with, string $workspace): void
    {
        $this->git(['add', '--all'], $workspace);
        $this->published = [];
        foreach (array_filter(explode("\0", $this->git(['diff', '--cached', '--name-only', '-z'], $workspace))) as $path) {
            $entry = $this->git(['--literal-pathspecs', 'ls-files', '-s', '--', $path], $workspace);
            $this->published[$path] = ['mode' => substr($entry, 0, 6), 'contents' => file_get_contents($workspace.'/'.$path)];
        }
        // The next run reads it, so it must never be published broken.
        if (isset($this->published[BaselineFile::FILENAME])) {
            BaselineFile::read($workspace.'/'.BaselineFile::FILENAME);
        }
        $this->pulls = array_values(array_filter($this->pulls, fn (array $pull): bool => $pull['head'] !== ['ref' => $with['branch'], 'repo' => ['full_name' => 'owner/repo']]));
        if ($this->published === []) {
            $this->deleteBranch($with['branch']);

            return;
        }
        $this->git(['commit', '--quiet', '--message='.$with['commit-message']], $workspace);
        $this->git(['push', '--quiet', '--force', 'origin', 'HEAD:refs/heads/'.$with['branch']], $workspace);
        $this->openPull('', ['body' => file_get_contents($with['body-path']), 'head' => ['ref' => $with['branch']], 'base' => ['ref' => $with['base']]]);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments, string $directory): string
    {
        $process = new Process(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...$arguments], $directory, ['GIT_CONFIG_GLOBAL' => '/dev/null']);

        return rtrim($process->mustRun()->getOutput(), "\n");
    }
}

/**
 * An image with bytes after its end, for the CLI to remove.
 */
function wasteful(string $image): string
{
    return $image.str_repeat('waste', 20);
}

/**
 * A baseline file with one entry per given file.
 *
 * @param  array<string, array{string, string}>  $files  Contents and via, by path.
 */
function baselineOf(array $files): string
{
    return json_encode(['files' => array_map(fn (array $file): array => [
        'size' => strlen($file[0]),
        'xxh128' => hash('xxh128', $file[0]),
        'via' => $file[1],
    ], $files)], JSON_THROW_ON_ERROR);
}

test('external actions are pinned to a commit with a full version comment', function (string $yaml) {
    $uses = [];
    foreach (Yaml::parse($yaml)['jobs'] as $job) {
        array_push($uses, ...array_column([$job, ...($job['steps'] ?? [])], 'uses'));
    }
    preg_match_all('/^[ -]*uses: (.+)$/m', $yaml, $lines);

    // Every parsed reference must be on a line this test can read.
    expect($uses)->not->toBeEmpty()
        ->and($lines[1])->toHaveCount(count($uses));

    foreach ($lines[1] as $line) {
        if (! str_starts_with($line, 'mathiasgrimm/glimpse-cli/')) {
            // Dependabot only updates a comment that names the version of the commit.
            expect($line)->toMatch('/^[^@\s]+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/');
        }
    }
})->with(function () {
    foreach (glob(dirname(__DIR__, 2).'/.github/workflows/*.{yml,yaml}', GLOB_BRACE) as $file) {
        yield basename($file) => [file_get_contents($file)];
    }
    yield 'check-only template' => [InitCommand::WORKFLOW_TEMPLATE];
    yield 'optimize template' => [InitCommand::OPTIMIZE_TEMPLATE];
});

test('CI runs with a read-only token that is not left in the checkout', function () {
    $workflow = workflow('ci.yml');

    expect($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and(workflowJob($workflow))->not->toHaveKey('permissions')
        ->and(workflowStep($workflow, 'actions/checkout')['with'])->toBe(['persist-credentials' => false]);
});

test('the reusable workflows only run for their event', function (string $file, string $condition, array $env) {
    $workflow = workflow($file);

    expect(array_keys($workflow['on']))->toBe(['workflow_call'])
        ->and($workflow['env'] ?? [])->toBe($env)
        ->and(workflowJob($workflow)['if'])->toBe($condition);
    foreach ($workflow['jobs'] as $job) {
        expect($job)->not->toHaveKey('env')
            ->and($job)->not->toHaveKey('continue-on-error')
            ->and($job['runs-on'])->toBe('ubuntu-latest')
            ->and($job['timeout-minutes'])->toBeInt();
    }
})->with([
    [
        'optimize-images.yml',
        "(github.event_name == 'push' && github.ref_type == 'branch' && github.event.deleted == false && !startsWith(github.ref_name, 'automation/glimpse-'))"
            ." || (github.event_name == 'pull_request_target' && github.event.pull_request.merged == true)",
        ['BASE' => '${{ github.event.pull_request.base.ref || github.ref_name }}'],
    ],
    ['skip-image.yml', "github.event_name == 'pull_request_review_comment' && (github.event.comment.body == 'glimpse skip' || (startsWith(github.event.comment.body, 'glimpse skip ') && contains(github.event.comment.body, '<!-- glimpse-skip:')))", []],
]);

test('the optimization workflow queues whole runs per destination branch instead of replacing them', function () {
    $workflow = workflow('optimize-images.yml');

    expect($workflow['concurrency'])->toBeMapping([
        'group' => 'glimpse-optimize-${{ github.event.pull_request.base.ref || github.ref_name }}',
        'queue' => 'max',
        'cancel-in-progress' => false,
    ]);
    // A job that waits for the group of its own run would wait forever.
    foreach ($workflow['jobs'] as $job) {
        expect($job)->not->toHaveKey('concurrency');
    }
});

test('the conditions in these tests ignore case like those of GitHub', function (string $condition, bool $holds) {
    $run = new OptimizeRun($this->configHome);

    expect($run->holds($condition, ['github.ref_name' => 'Main'], true))->toBe($holds);
})->with([
    ["github.ref_name == 'mAIN'", true],
    ["github.ref_name != 'mAIN'", false],
    ["github.ref_name == 'mai'", false],
    ["startsWith(github.ref_name, 'mA')", true],
    ["startsWith(github.ref_name, 'ain')", false],
    ["contains(github.ref_name, 'AI')", true],
    ["contains(github.ref_name, 'x')", false],
]);

test('each job of the skip workflow has a time limit', function () {
    expect(array_map(fn (array $job): int => $job['timeout-minutes'], workflow('skip-image.yml')['jobs']))
        ->toBe(['check' => 10, 'skip' => 10, 'reply' => 5]);
});

test('only the write job of the skip workflow waits in the queue of the destination branch', function () {
    $workflow = workflow('skip-image.yml');

    expect($workflow)->not->toHaveKey('concurrency')
        ->and(workflowJob($workflow, 'check'))->not->toHaveKey('concurrency')
        ->and(workflowJob($workflow, 'reply'))->not->toHaveKey('concurrency')
        ->and(workflowJob($workflow, 'skip')['concurrency'])->toBeMapping([
            'group' => 'glimpse-optimize-${{ github.event.pull_request.base.ref }}',
            'queue' => 'max',
            'cancel-in-progress' => false,
        ]);
});

test('only a comment by a writer starts the later jobs of the skip workflow, and the reply always runs then', function () {
    $workflow = workflow('skip-image.yml');

    expect(workflowJob($workflow, 'check'))->not->toHaveKey('needs')
        ->and(workflowJob($workflow, 'skip')['needs'])->toBe('check')
        ->and(workflowJob($workflow, 'skip')['if'])->toBe("needs.check.outputs.writer == 'yes'")
        ->and(workflowJob($workflow, 'reply')['needs'])->toBe(['check', 'skip'])
        // always() because a job that runs out of time counts as cancelled.
        ->and(workflowJob($workflow, 'reply')['if'])->toBe("always() && needs.check.outputs.writer == 'yes'");
});

test('both workflows use the same group for a destination branch with every event', function (string $branch) {
    $optimize = workflow('optimize-images.yml')['concurrency']['group'];
    $skip = workflowJob(workflow('skip-image.yml'), 'skip')['concurrency']['group'];

    expect(resolveExpressions($optimize, githubEvent('push', $branch)))->toBe('glimpse-optimize-'.$branch)
        ->and(resolveExpressions($optimize, githubEvent('pull_request_target', $branch)))->toBe('glimpse-optimize-'.$branch)
        ->and(resolveExpressions($skip, githubEvent('pull_request_review_comment', $branch)))->toBe('glimpse-optimize-'.$branch);
})->with(['main', 'release/1.x']);

test('only the publish job of the optimization workflow can write to the repository', function () {
    $workflow = workflow('optimize-images.yml');

    expect($workflow['permissions'])->toBe([])
        ->and(workflowJob($workflow, 'process')['permissions'])->toBeMapping(['contents' => 'read', 'pull-requests' => 'read'])
        ->and(workflowJob($workflow, 'publish')['permissions'])->toBeMapping(['contents' => 'write', 'pull-requests' => 'write'])
        ->and(workflowJob($workflow, 'link')['permissions'])->toBe(['pull-requests' => 'write']);
});

test('each job of the skip workflow has only the permissions it needs', function () {
    $workflow = workflow('skip-image.yml');

    expect($workflow['permissions'])->toBe([])
        ->and(workflowJob($workflow, 'check')['permissions'])->toBeMapping(['contents' => 'read', 'pull-requests' => 'read'])
        ->and(workflowJob($workflow, 'skip')['permissions'])->toBeMapping(['contents' => 'write', 'pull-requests' => 'read'])
        ->and(workflowJob($workflow, 'reply')['permissions'])->toBe(['pull-requests' => 'write']);
});

test('the reusable workflows give tokens only to the steps that need them', function (string $file, array $expected) {
    $tokens = [];
    foreach (workflow($file)['jobs'] as $name => $job) {
        foreach ($job['steps'] as $step) {
            if (preg_match_all('/github\.token|secrets\.\w+/i', json_encode($step), $matches)) {
                $tokens[$name][workflowStepId($step)] = $matches[0];
            }
        }
        unset($job['steps']);
        expect(json_encode($job))->not->toMatch('/token|secrets/i');
    }

    expect($tokens)->toBe($expected);
})->with([
    ['optimize-images.yml', [
        'process' => [
            'Read the open optimization PR' => ['github.token'],
            'Check and optimize reported images' => ['secrets.GLIMPSE_TOKEN'],
        ],
        'publish' => [
            'Verify that the PR branch did not move' => ['github.token'],
            'peter-evans/create-pull-request' => ['secrets.GITHUB_TOKEN'],
        ],
        'link' => ['Dismiss approvals of other images' => ['github.token'], 'Link to Glimpse Compare' => ['github.token'], 'Comment the scores on the images' => ['github.token']],
    ]],
    ['skip-image.yml', [
        'check' => [
            'Check that the commenter can write' => ['github.token'],
            'Check the request and hash the original images' => ['github.token'],
        ],
        'skip' => ['Restore the images and commit their skip entries' => ['github.token']],
        'reply' => ['Reply to the comment' => ['github.token']],
    ]],
    ['check-images.yml', ['check' => ['Check images' => ['secrets.GLIMPSE_TOKEN']]]],
]);

test('the reusable workflows run their steps in a safe order and never past a failure', function (string $file, string $name, array $order, array $conditions = []) {
    $workflow = workflow($file);
    $job = workflowJob($workflow, $name);

    // The tests run every script from the workspace, so the job must too.
    expect(array_map(workflowStepId(...), $job['steps']))->toBe($order)
        ->and($workflow)->not->toHaveKey('defaults')
        ->and($job)->not->toHaveKey('defaults');

    foreach ($job['steps'] as $step) {
        // Values reach scripts through the environment, never as source code.
        expect($step['if'] ?? null)->toBe($conditions[workflowStepId($step)] ?? null)
            ->and($step)->not->toHaveKey('continue-on-error')
            ->and($step)->not->toHaveKey('working-directory')
            ->and(($step['run'] ?? '').($step['with']['script'] ?? ''))->not->toContain('${{');
        // Only with this shell does a script stop when a part of a pipe fails.
        if (isset($step['run'])) {
            expect($step['shell'])->toBe('bash');
        }
    }
})->with([
    ['optimize-images.yml', 'process', [
        'Check the name of the destination branch',
        'Read the open optimization PR',
        'shivammathur/setup-php',
        'actions/checkout',
        'Move the CLI out of the workspace',
        'actions/checkout',
        'Remember the original commit',
        'Check and optimize reported images',
        'Collect the changed files',
        'actions/upload-artifact',
    ], [
        'Check and optimize reported images' => "steps.original.outputs.covered != 'true'",
        'Collect the changed files' => "steps.original.outputs.covered != 'true'",
        'actions/upload-artifact' => "steps.handover.outputs.changed == 'true'",
    ]],
    ['optimize-images.yml', 'publish', [
        'actions/checkout',
        'Verify the original commit',
        'actions/download-artifact',
        'Verify and apply the images',
        'Verify and apply the baseline',
        'Describe the images',
        'Verify that the PR branch did not move',
        'peter-evans/create-pull-request',
    ], [
        'actions/download-artifact' => "needs.process.outputs.changed == 'true'",
        'Verify and apply the images' => "needs.process.outputs.changed == 'true'",
        'Verify and apply the baseline' => "needs.process.outputs.changed == 'true'",
    ]],
    ['optimize-images.yml', 'link', ['Dismiss approvals of other images', 'Link to Glimpse Compare', 'Comment the scores on the images'], ['Comment the scores on the images' => 'inputs.comments']],
    ['skip-image.yml', 'check', [
        'Check that the commenter can write',
        'shivammathur/setup-php',
        'Check the request and hash the original images',
    ], [
        'shivammathur/setup-php' => "steps.commenter.outputs.writer == 'yes'",
        'Check the request and hash the original images' => "steps.commenter.outputs.writer == 'yes'",
    ]],
    // No action in the jobs that can write.
    ['skip-image.yml', 'skip', ['Restore the images and commit their skip entries']],
    ['skip-image.yml', 'reply', ['Reply to the comment']],
    ['check-images.yml', 'check', [
        'Refuse pull_request_target',
        'shivammathur/setup-php',
        'actions/checkout',
        'Move the CLI out of the workspace',
        'actions/checkout',
        'Check images',
    ]],
]);

test('the reusable workflows set up PHP 8.5 without any tools', function (string $file) {
    expect(workflowStep(workflow($file), 'shivammathur/setup-php')['with'])
        ->toBeMapping(['php-version' => '8.5', 'tools' => 'none', 'coverage' => 'none']);
})->with(['optimize-images.yml', 'skip-image.yml', 'check-images.yml']);

test('the reusable workflows download no CLI and only mention cpx in the PR body', function (string $file) {
    // People still run this command from the PR body on their own machines.
    $yaml = str_replace('`cpx mathiasgrimm/glimpse-cli skip path/to/image.png', '', file_get_contents(base_path('.github/workflows/'.$file)), $count);

    expect($count)->toBe($file === 'optimize-images.yml' ? 1 : 0);
    // One at a time: a negated toContain() passes as soon as one is absent.
    foreach (['cpx', 'composer', '--quality=85'] as $text) {
        expect(strtolower($yaml))->not->toContain($text);
    }
})->with(['optimize-images.yml', 'skip-image.yml', 'check-images.yml']);

test('the reusable workflows fetch only the CLI, from their own commit and without keeping the token', function (string $file) {
    expect(workflowCheckouts($file)['cli'])->toBeMapping([
        'repository' => '${{ job.workflow_repository }}',
        'ref' => '${{ job.workflow_sha }}',
        'persist-credentials' => false,
        'path' => '.glimpse-workflow',
        'sparse-checkout' => 'builds/glimpse',
        'sparse-checkout-cone-mode' => false,
    ])->and(base_path('builds/glimpse'))->toBeFile();
})->with(['optimize-images.yml', 'check-images.yml']);

test('the reusable workflows move the CLI out of the workspace and fail without it', function (string $file, bool $present) {
    chdirWorkspace();
    $checkout = workspace().'/'.workflowCheckouts($file)['cli']['path'];
    mkdir($checkout.'/.git', 0755, true);
    file_put_contents($checkout.'/.git/config', '');
    if ($present) {
        mkdir($checkout.'/builds');
        file_put_contents($checkout.'/builds/glimpse', 'The PHAR');
    }
    $temp = $this->configHome.'/runner temp';
    mkdir($temp);

    $step = workflowStep(workflow($file), 'Move the CLI out of the workspace');
    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], workspace(), ['RUNNER_TEMP' => $temp]);
    $process->run();

    expect($step['shell'])->toBe('bash')
        ->and($process->getExitCode())->toBe($present ? 0 : 1, $process->getErrorOutput());
    if ($present) {
        expect(file_get_contents($temp.'/glimpse'))->toBe('The PHAR')
            ->and(array_diff(scandir(workspace()), ['.', '..']))->toBe([]);
    } else {
        expect($process->getOutput())->toContain('::error::The commit of this workflow has no builds/glimpse.')
            ->and(file_exists($temp.'/glimpse'))->toBeFalse();
    }
})->with(['optimize-images.yml', 'check-images.yml'])->with(['present' => true, 'missing' => false]);

test('the optimization workflow checks out the destination branch without keeping the token', function () {
    $checkout = [
        'ref' => 'refs/heads/${{ env.BASE }}',
        'persist-credentials' => false,
    ];

    expect(workflowCheckouts('optimize-images.yml')['caller'])->toBeMapping($checkout)
        ->and(workflowStep(workflow('optimize-images.yml'), 'actions/checkout', 'publish')['with'])
        ->toBeMapping($checkout + ['fetch-depth' => 100]);
});

test('the optimization workflow inputs and token are optional', function () {
    $call = workflow('optimize-images.yml')['on']['workflow_call'];

    expect(array_keys($call['inputs']))->toEqualCanonicalizing(['quality', 'threshold', 'comments']);
    foreach (['quality', 'threshold'] as $name) {
        expect($call['inputs'][$name])->toMatchArray(['type' => 'string', 'required' => false, 'default' => '']);
    }
    expect($call['inputs']['comments'])->toMatchArray(['type' => 'boolean', 'required' => false, 'default' => true]);
    expect($call['secrets']['GLIMPSE_TOKEN']['required'])->toBeFalse();
});

test('the optimization workflow publishes to its own branch against the destination branch', function () {
    expect(workflowStep(workflow('optimize-images.yml'), 'peter-evans/create-pull-request', 'publish')['with'])->toBeMapping([
        'token' => '${{ secrets.GITHUB_TOKEN }}',
        'base' => '${{ env.BASE }}',
        'branch' => 'automation/glimpse-${{ env.BASE }}',
        'title' => 'Optimize images',
        'commit-message' => 'Optimize images',
        'body-path' => '${{ runner.temp }}/body.md',
        'delete-branch' => true,
    ]);
});

test('the optimization workflow hands its files over in a short-lived artifact', function () {
    $workflow = workflow('optimize-images.yml');

    expect(workflowStep($workflow, 'actions/upload-artifact')['with'])->toBeMapping([
        'name' => 'glimpse-optimized-images',
        'path' => '${{ runner.temp }}/handover',
        'if-no-files-found' => 'error',
        'retention-days' => 1,
    ])->and(workflowStep($workflow, 'actions/download-artifact', 'publish')['with'])->toBeMapping([
        'name' => 'glimpse-optimized-images',
        'path' => '${{ runner.temp }}/received',
    ]);
});

test('the publish job needs a successful process job with something to publish or to close', function () {
    $job = workflowJob(workflow('optimize-images.yml'), 'publish');

    expect($job['needs'])->toBe('process')
        ->and($job['if'])->toBe("needs.process.outputs.changed == 'true' || (needs.process.outputs.changed == 'false' && needs.process.outputs.head != '')");
});

test('the optimization workflow runs check --fix and preserves its exit status', function (int $status, string $quality, string $threshold) {
    chdirWorkspace();
    $step = workflowStep(workflow('optimize-images.yml'), 'Check and optimize reported images');
    $env = array_map(fn (string $value): string => resolveExpressions($value, [
        'secrets.GLIMPSE_TOKEN' => 'personal-token',
        'inputs.quality' => $quality,
        'inputs.threshold' => $threshold,
    ]), $step['env']);

    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], workspace(), $env + runnerWithCli(base_path('tests/Fixtures/WorkflowGlimpse.php')) + [
        'WORKFLOW_CALLS' => $this->configHome.'/calls',
        'WORKFLOW_STATUS' => (string) $status,
    ]);
    $process->run();

    $expected = ['check', '.', '--fix', '--report='.$this->configHome.'/runner temp/scores.json'];
    if ($threshold !== '') {
        $expected[] = '--threshold='.$threshold;
    }
    if ($quality !== '') {
        $expected[] = '--quality='.$quality;
    }

    expect($step['shell'])->toBe('bash')
        ->and($process->getExitCode())->toBe($status, $process->getErrorOutput())
        ->and(json_decode(file_get_contents($this->configHome.'/calls'), true))
        // The checkout of the caller, which has no path of its own.
        ->toBe(['arguments' => $expected, 'token' => 'personal-token', 'directory' => realpath(workspace())])
        ->and(file_exists(workspace().'/unsafe'))->toBeFalse();
})->with([0, 1, 2])->with([['', ''], ['', '0'], ['85', '25.5'], ['85; touch unsafe', '10']]);

test('the reusable check workflow is one job that can only read', function () {
    $workflow = workflow('check-images.yml');

    expect(array_keys($workflow['on']))->toBe(['workflow_call'])
        ->and($workflow)->not->toHaveKey('concurrency')
        ->and($workflow)->not->toHaveKey('env')
        ->and($workflow['permissions'])->toBe([])
        ->and(array_keys($workflow['jobs']))->toBe(['check']);

    $job = workflowJob($workflow);
    unset($job['steps']);
    expect($job)->toBeMapping([
        'permissions' => ['contents' => 'read'],
        'runs-on' => 'ubuntu-latest',
        'timeout-minutes' => 30,
    ]);
});

test('the reusable check workflow checks out what GitHub chose for the event, without keeping the token', function () {
    // For a pull request that is the merge with its base, so there is no ref.
    expect(workflowCheckouts('check-images.yml')['caller'])->toBe(['persist-credentials' => false]);
});

test('the reusable check workflow refuses pull_request_target, which would not check the pull request', function (string $event, bool $refused) {
    $step = workflowStep(workflow('check-images.yml'), 'Refuse pull_request_target');
    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], null, ['GITHUB_EVENT_NAME' => $event]);
    $process->run();

    expect($step)->not->toHaveKey('env')
        ->and($process->getExitCode())->toBe($refused ? 1 : 0, $process->getErrorOutput())
        ->and($process->getOutput())->toBe($refused
            ? "::error::This workflow cannot check a pull request with pull_request_target, so call it with pull_request instead.\n"
            : '');
})->with([
    ['pull_request_target', true],
    ['pull_request', false],
    ['push', false],
    ['workflow_dispatch', false],
]);

test('the reusable check workflow describes its optional threshold and token like the optimization workflow', function () {
    $call = workflow('check-images.yml')['on']['workflow_call'];
    $optimize = workflow('optimize-images.yml')['on']['workflow_call'];

    expect($call['inputs'])->toBe(['threshold' => $optimize['inputs']['threshold']])
        ->and($call['secrets'])->toBe($optimize['secrets']);
});

test('the reusable check workflow runs check and preserves its exit status', function (int $status, string $threshold, string $token) {
    chdirWorkspace();
    $step = workflowStep(workflow('check-images.yml'), 'Check images');
    $env = array_map(fn (string $value): string => resolveExpressions($value, [
        'secrets.GLIMPSE_TOKEN' => $token,
        'inputs.threshold' => $threshold,
    ]), $step['env']);

    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], workspace(), $env + runnerWithCli(base_path('tests/Fixtures/WorkflowGlimpse.php')) + [
        'WORKFLOW_CALLS' => $this->configHome.'/calls',
        'WORKFLOW_STATUS' => (string) $status,
    ]);
    $process->run();

    expect($process->getExitCode())->toBe($status, $process->getErrorOutput())
        ->and(json_decode(file_get_contents($this->configHome.'/calls'), true))->toBe([
            'arguments' => ['check', '.', ...($threshold === '' ? [] : ['--threshold='.$threshold])],
            'token' => $token,
            // The checkout of the caller, which has no path of its own.
            'directory' => realpath(workspace()),
        ])
        ->and(array_diff(scandir(workspace()), ['.', '..']))->toBe([]);
})->with([0, 1, 2])->with([
    'no threshold' => '',
    'zero' => '0',
    'a number' => '25.5',
    'a command' => '10; touch unsafe',
    'a substitution' => '$(touch unsafe)`touch unsafe`',
    'quotes' => '"; touch unsafe; "',
    'more options' => '10 --fix *',
])->with(['with the secret' => 'personal-token', 'without the secret' => '']);

/**
 * A repository with an image that can be optimized, and one that the baseline
 * covers.
 */
function optimizeRun(): OptimizeRun
{
    $run = new OptimizeRun(test()->configHome);
    $run->commit(function (string $root) {
        mkdir($root.'/images');
        file_put_contents($root.'/images/photo.png', wasteful(Images::png()));
        file_put_contents($root.'/images/done.png', Images::png());
        file_put_contents($root.'/README.md', 'Read me');
        symlink('images/photo.png', $root.'/link.png');
        file_put_contents($root.'/.glimpse-baseline.json', baselineOf(['images/done.png' => [Images::png(), 'optimize']]));
    });
    $run->images = ['images/photo.png' => Images::png()];

    return $run;
}

test('the optimization workflow publishes only the optimized images and the baseline', function () {
    $run = optimizeRun();
    $main = $run->head('main');
    $run->run();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'])
        ->and($run->artifactFiles())->toEqualCanonicalizing([hash('sha256', 'images/photo.png'), 'baseline.json', 'scores.json'])
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png'])
        ->and($run->published['images/photo.png'])->toBe(['mode' => '100644', 'contents' => Images::png()])
        ->and(json_decode($run->published['.glimpse-baseline.json']['contents'], true)['files'])
        ->toBe(json_decode(baselineOf(['images/done.png' => [Images::png(), 'optimize'], 'images/photo.png' => [Images::png(), 'optimize']]), true)['files'])
        ->and($run->pulls[0]['body'])->toContain("<!-- glimpse-source: {$main} -->", "--from={$main}`")
        // Each job uses its own token, and the CLI sees none of GitHub.
        ->and($run->calls('gh'))->toBe([['gh', 'graphql', 'process-token'], ['gh', 'graphql', 'publish-token']])
        ->and($run->calls('cli'))->toBe([['cli', ['check', '.', '--fix', '--report='.$run->directory('process/temp').'/scores.json'], 'personal-token', false]]);
});

/**
 * Run the step that writes the text of the PR, for the given images: their
 * path, sizes, and what the report says about them.
 *
 * @param  list<array{path: string, size?: int, newSize?: int, score?: mixed, psnr?: mixed}>  $images
 * @return array{body: string, log: string, comments: list<array{path: string, file: string, text: string, marker: string}>, scores: list<array{string, string, float|int|null, float|int|null}>|null}
 */
function describeImages(array $images, ?Closure $change = null): array
{
    $temp = test()->configHome.'/temp '.uniqid();
    mkdir($temp.'/received', 0755, true);
    $applied = '';
    $report = [];
    foreach ($images as $i => $image) {
        $before = hash('sha256', "before {$i}");
        $after = hash('sha256', "after {$i}");
        $applied .= implode(' ', [$before, $after, sha1("before {$i}"), sha1("after {$i}"), $image['size'] ?? 2048, $image['newSize'] ?? 1024, $image['path']])."\0";
        $report[] = ['file' => $image['path'], 'before' => $before, 'after' => $after, 'ssimulacra2' => $image['score'] ?? null, 'psnr' => $image['psnr'] ?? null];
    }
    file_put_contents($temp.'/applied', $applied);
    file_put_contents($temp.'/received/scores.json', json_encode(['version' => 1, 'images' => $report]));
    $change && $change($temp.'/received/scores.json');

    $step = workflowStep(workflow('optimize-images.yml'), 'Describe the images', 'publish');
    $process = new Process(['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $step['run']], null, ['RUNNER_TEMP' => $temp, 'SHA' => str_repeat('d', 40), 'GITHUB_OUTPUT' => $temp.'/output']);
    $process->mustRun();
    $body = file_get_contents($temp.'/body.md');
    $block = preg_match('/^<!-- glimpse-scores: v1 ([A-Za-z0-9+\/=]+) -->$/m', $body, $match) ? $match[1] : null;

    return ['body' => $body, 'log' => $process->getOutput(), 'comments' => json_decode(substr(file_get_contents($temp.'/output'), strlen('comments=')), true), 'scores' => $block === null ? null : json_decode(gzdecode(base64_decode($block)), true)];
}

test('the PR shows the scores of its images and links to Glimpse Compare', function () {
    $run = optimizeRun();
    $main = $run->head('main');
    $run->scores = ['images/photo.png' => [91.236, 43.7]];
    $run->run();
    $size = strlen(wasteful(Images::png()));
    $newSize = strlen(Images::png());
    $saved = sprintf('%.1f%%', ($size - $newSize) / $size * 100);
    $blob = fn (string $contents): string => substr(sha1('blob '.strlen($contents)."\0".$contents), 0, 16);
    $body = $run->pulls[0]['body'];
    preg_match('/<!-- glimpse-scores: v1 (\S+) -->/', $body, $block);

    expect($body)->toBe(<<<MD
        Optimize images reported by Glimpse, keeping their formats and filenames.

        **1 image, 100 B smaller ({$saved}).** SSIMULACRA2 score: 91.24.

        | Image | SSIMULACRA2 | PSNR | Before | After | Saved |
        | --- | ---: | ---: | ---: | ---: | ---: |
        | <code>images/photo.png</code> | 91.24 | 43.70 dB | {$size} B | {$newSize} B | {$saved} |

        Lowest scores first. Both scores compare the new image with the original, and higher is closer. The highest SSIMULACRA2 score is 100.

        To keep an original image, add an inline comment on that file: `glimpse skip`.
        Users with write access can do this. The workflow restores the original and updates this PR.
        Future checks skip that image until its contents change.

        Or run from the repository root on this PR's branch:
        `cpx mathiasgrimm/glimpse-cli skip path/to/image.png --from={$main}`
        Then commit the image and `.glimpse-baseline.json` together.

        <!-- glimpse-source: {$main} -->

        <!-- glimpse-skip-lists: v1 -->

        {$block[0]}

        MD)
        // The blobs are those of the two commits that the page compares.
        ->and(json_decode(gzdecode(base64_decode($block[1])), true))
        ->toBe([[$blob(Images::png()), $blob(wasteful(Images::png())), 91.236, 43.7]]);

    $run->link();
    $link = '**[Compare, approve or reject the images in Glimpse Compare](https://glimpseimg.com/compare#owner/repo/pull/7)**';
    expect($run->results['link'])->toBe('success')
        ->and($run->pulls[0]['body'])->toBe($link."\n\n".rtrim($body))
        ->and(array_values(array_filter($run->calls('gh'), fn (array $call): bool => $call[1] === 'repos/owner/repo/pulls/7')))
        ->toBe([['gh', 'repos/owner/repo/pulls/7', 'link-token'], ['gh', 'repos/owner/repo/pulls/7', 'link-token']]);

    // Repeating the job adds nothing.
    $linked = $run->pulls[0]['body'];
    $calls = count($run->calls('gh'));
    $run->link();
    expect($run->pulls[0]['body'])->toBe($linked)
        // It only reads the approvals, the description and the comments.
        ->and($run->calls('gh'))->toHaveCount($calls + 3);

    // The next run still finds what it needs in this text.
    expect($run->run()->results)->toBe(['process' => 'success', 'publish' => 'skipped']);
});

test('a failed link leaves the PR as it is, and the job can be repeated', function (string $fails) {
    $run = optimizeRun()->run();
    $body = $run->pulls[0]['body'];
    $run->ghFails = $fails;
    $run->link();
    expect($run->results['link'])->toBe('failure')
        ->and($run->pulls[0]['body'])->toBe($body);

    $run->ghFails = '';
    $run->results = [];
    $run->link();
    expect($run->results['link'])->toBe('success')
        ->and($run->pulls[0]['body'])->toContain('](https://glimpseimg.com/compare#owner/repo/pull/7)');
})->with(['GET repos/owner/repo/pulls/7', 'PATCH repos/owner/repo/pulls/7']);

test('an image that Git changes on its way into a commit has no scores', function (?string $forged) {
    $run = optimizeRun();
    $run->scores = ['images/photo.png' => [91.2, 43.7]];
    $run->process();
    // The line ending in the first bytes of every PNG is not one.
    $run->commit(function (string $root) {
        // Only the attributes, or Git may already convert the original here.
        (new Process(['git', 'update-index', '--assume-unchanged', 'images/photo.png'], $root))->mustRun();
        file_put_contents($root.'/.gitattributes', "*.png text eol=lf\n");
    });
    if ($forged !== null) {
        // What the script notes for such an image instead of its hash.
        $report = json_decode(file_get_contents($run->received('scores.json')), true);
        $report['images'][0]['before'] = $forged;
        file_put_contents($run->received('scores.json'), json_encode($report));
    }
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and($run->pulls[0]['body'])->toContain('| <code>images/photo.png</code> | - | - |')
        ->and($run->pulls[0]['body'])->not->toContain('glimpse-scores');
})->with(['an honest report' => null, 'a forged report' => 'unscored']);

/** What Glimpse Compare puts into an approval of these images. */
function approvalOf(OptimizeRun $run, array $images): string
{
    rsort($images);
    $lines = array_map(fn (string $image): string => blobOf($run, PR_BRANCH.':'.$image).' '.$image."\n", $images);

    return "Approved 2 images in Glimpse Compare, and put 1 original back.\n\n<!-- glimpse-approved: v1 ".hash('sha256', implode('', $lines)).' -->';
}

test('an approval of other images is dismissed', function () {
    $run = optimizeRun();
    $odd = "images/ü \\\"(1)\n.png";
    $run->commit([$odd => wasteful(Images::png())]);
    $run->images[$odd] = Images::png();
    $run->run();
    $approval = approvalOf($run, ['images/photo.png', $odd]);
    $run->approvals = [
        10 => ['state' => 'APPROVED', 'body' => $approval],
        11 => ['state' => 'APPROVED', 'body' => null],
        12 => ['state' => 'APPROVED', 'body' => str_replace('v1 ', 'v1 0', $approval)],
        13 => ['state' => 'CHANGES_REQUESTED', 'body' => $approval],
        14 => ['state' => 'APPROVED', 'body' => $approval],
        15 => ['state' => 'APPROVED', 'body' => '> '.str_replace("\n", "\n> ", $approval)."\n\nStill true"],
        16 => ['state' => 'APPROVED', 'body' => $approval."\n\n".$approval],
    ];
    $states = fn (): array => array_column($run->approvals, 'state');
    $before = $states();
    $run->link();

    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and($states())->toBe($before);

    // The same images on another commit are still what people saw.
    $run->commit(['README.md' => 'Something else']);
    $run->run()->link();
    expect($states())->toBe($before);

    $run->commit(['README.md' => 'Something new']);
    $run->images[$odd] = Images::png()."\0";
    $run->run()->link();
    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and($states())->toBe(['DISMISSED', 'APPROVED', 'APPROVED', 'CHANGES_REQUESTED', 'DISMISSED', 'APPROVED', 'APPROVED']);
});

test('an approval is dismissed when GitHub does not list all files', function () {
    $run = optimizeRun();
    $run->run();
    $run->approvals = [10 => ['state' => 'APPROVED', 'body' => approvalOf($run, ['images/photo.png'])]];
    $run->link();
    expect($run->approvals[10]['state'])->toBe('APPROVED');

    $run->pulls[0]['changed_files'] = 3001;
    $run->link();
    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and($run->approvals[10]['state'])->toBe('DISMISSED');
});

test('the run fails when an outdated approval stays', function (string $fails) {
    $run = optimizeRun();
    $run->run();
    $run->approvals = [10 => ['state' => 'APPROVED', 'body' => "Approved 1 image.\n\n<!-- glimpse-approved: v1 ".str_repeat('a', 64).' -->']];
    $run->ghFails = $fails;
    $run->link();

    expect($run->results['link'])->toBe('failure')
        ->and($run->approvals[10]['state'])->toBe('APPROVED');
})->with(['pulls/7/reviews', 'pulls/7/files', 'GET repos/owner/repo/pulls/7 ', 'dismissals']);

test('each image gets one comment with its scores, all in one review', function () {
    $run = optimizeRun();
    $odd = "images/a (1) #2%\n'ü'.png";
    $other = strtoupper(str_repeat('waste', 20));
    $run->commit([$odd => Images::png().$other]);
    $run->images[$odd] = Images::png();
    $run->scores = ['images/photo.png' => [91.236, 43.7], $odd => [null, null]];
    $run->run()->link();
    $size = strlen(wasteful(Images::png()));
    $newSize = strlen(Images::png());
    $saved = sprintf('%.1f%%', ($size - $newSize) / $size * 100);
    $blob = fn (string $contents): string => substr(sha1('blob '.strlen($contents)."\0".$contents), 0, 16);
    $body = fn (string $scores, string $file, string $original): string => <<<MD
        **{$scores}** ({$size} B to {$newSize} B, {$saved} saved)

        [Compare, approve or reject](https://glimpseimg.com/compare#owner/repo/pull/7/{$file})

        To keep the original image, reply `glimpse skip`.

        <!-- glimpse-image: {$blob(Images::png())} {$blob($original)} -->
        MD;

    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and($run->reviews)->toBe([[
            'state' => 'COMMENTED',
            'commit' => $run->head('automation/glimpse-main'),
            'body' => "Quality scores from Glimpse, compared with the original images.\n\n<!-- glimpse-score-comments -->",
            'comments' => [
                ['path' => $odd, 'body' => $body('No SSIMULACRA2 score', 'images/a%20%281%29%20%232%25%0A%27%C3%BC%27.png', Images::png().$other)],
                ['path' => 'images/photo.png', 'body' => $body('SSIMULACRA2 91.24, PSNR 43.70 dB', 'images/photo.png', wasteful(Images::png()))],
            ],
        ]])
        ->and(rawurldecode('images/a%20%281%29%20%232%25%0A%27%C3%BC%27.png'))->toBe($odd);
});

test('a later run only comments on images that changed', function () {
    $run = optimizeRun()->run()->link();
    expect($run->reviews)->toHaveCount(1);

    // Another commit replaces the PR, with the same image and a new one.
    $run->commit(['images/new.png' => wasteful(Images::png())]);
    $run->images['images/new.png'] = Images::png();
    $run->run()->link();
    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and(array_map(fn (array $review): array => array_column($review['comments'], 'path'), $run->reviews))->toBe([['images/photo.png'], ['images/new.png']]);

    // The original changed, so the old comment is about something else.
    $run->commit(['images/photo.png' => Images::png().'more waste']);
    $run->run()->link();
    expect(array_column($run->reviews[2]['comments'], 'path'))->toBe(['images/photo.png']);

    $run->commit(['README.md' => 'Something else']);
    $run->run()->link();
    expect($run->reviews)->toHaveCount(3);
});

test('only a comment of the bot counts as already there', function () {
    $run = optimizeRun()->run()->link();
    $run->copied = $run->reviews;
    $run->reviews = [];
    $run->link();

    expect(array_column($run->reviews[0]['comments'], 'path'))->toBe(['images/photo.png']);
});

test('comments that failed halfway can be repeated', function (string $fails) {
    $run = optimizeRun();
    $run->commit(['images/new.png' => wasteful(Images::png())]);
    $run->images['images/new.png'] = Images::png();
    $run->ghFails = $fails;
    $run->run()->link();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success', 'link' => 'failure'])
        ->and(in_array('COMMENTED', array_column($run->reviews, 'state')))->toBe($fails === 'after submitPullRequestReview');

    $run->ghFails = '';
    $run->results = [];
    $run->link();
    expect($run->results['link'])->toBe('success', implode("\n", $run->logs))
        ->and($run->reviews)->toHaveCount(1)
        ->and($run->reviews[0]['state'])->toBe('COMMENTED')
        ->and(array_column($run->reviews[0]['comments'], 'path'))->toBe(['images/new.png', 'images/photo.png']);
})->with(['pulls/7/comments', 'reviews', 'addPullRequestReview ', 'addPullRequestReviewThread images/photo.png', 'submitPullRequestReview', 'after addPullRequestReview', 'after addPullRequestReviewThread', 'after submitPullRequestReview']);

test('the unfinished review of another workflow stays', function (string $body) {
    $run = optimizeRun()->run();
    $run->reviews = $others = [['state' => 'PENDING', 'commit' => 'x', 'body' => $body, 'comments' => [['path' => 'README.md', 'body' => 'Work in progress']]]];
    $run->link();
    expect($run->results['link'])->toBe('failure')
        ->and($run->reviews)->toBe($others);

    // It can be repeated after that workflow is done.
    $run->reviews[0]['state'] = 'COMMENTED';
    $run->results = [];
    $run->link();
    expect($run->results['link'])->toBe('success')
        ->and($run->reviews)->toHaveCount(2);
})->with([
    'Not from Glimpse',
    "> Quality scores from Glimpse, compared with the original images.\n\n<!-- glimpse-score-comments -->\n\nA quote",
]);

test('a late repetition does not comment on a PR that has moved on', function () {
    $run = optimizeRun()->run();
    $run->commit(['README.md' => 'Something else'], 'automation/glimpse-main');
    $run->link();

    expect($run->results['link'])->toBe('success')
        ->and($run->logs['Comment the scores on the images'])->toContain('::notice::The PR changed in the meantime')
        ->and($run->reviews)->toBe([]);
});

test('an image without a new version is not mentioned', function () {
    $run = optimizeRun()->process();
    file_put_contents($run->artifact('images/done.png'), Images::png());
    $run->publish()->link();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success', 'link' => 'success'], implode("\n", $run->logs))
        ->and($run->pulls[0]['body'])->toContain('**1 image, ')
        ->and($run->pulls[0]['body'])->not->toContain('done.png')
        ->and(array_column($run->reviews[0]['comments'], 'path'))->toBe(['images/photo.png']);
});

test('the comments can be turned off', function () {
    $run = optimizeRun();
    $run->inputs['comments'] = false;
    $run->run()->link();

    expect($run->results['link'])->toBe('success')
        ->and($run->pulls[0]['body'])->toContain('](https://glimpseimg.com/compare#owner/repo/pull/7)')
        ->and($run->reviews)->toBe([])
        ->and($run->logs)->not->toHaveKey('Comment the scores on the images');
});

test('at most 50 images get a comment, the lowest scores first', function (int $count, string $path, int $expected) {
    $described = describeImages(array_map(fn (int $i): array => ['path' => sprintf($path, $i), 'score' => 90 - $i / 100], range(1, $count)));

    expect(count($described['comments']))->toBe($expected)
        ->and($described['comments'][0]['path'])->toBe(sprintf($path, $count))
        ->and(strlen(json_encode($described['comments'])))->toBeLessThan(120000);
})->with([
    [60, 'images/%d.png', 50],
    [50, 'images/%d.png', 50],
    // They must also fit into an environment variable.
    [60, str_repeat('folder/', 300).'%d.png', 13],
]);

test('an image whose name is not valid UTF-8 gets no comment', function () {
    $described = describeImages([['path' => 'a.png']], fn (string $report) => file_put_contents(dirname($report, 2).'/applied', str_replace('a.png', "\xE9.png", file_get_contents(dirname($report, 2).'/applied'))));

    expect($described['comments'])->toBe([])
        ->and($described['body'])->toContain('**1 image, ');
});

test('a run that closes the PR or opens none has nothing to link', function () {
    $run = optimizeRun()->run();
    $run->commit(['images/photo.png' => Images::png(), '.glimpse-baseline.json' => baselineOf(['images/done.png' => [Images::png(), 'optimize'], 'images/photo.png' => [Images::png(), 'optimize']])]);
    $run->images = [];
    $run->run()->link();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success', 'link' => 'skipped'], implode("\n", $run->logs))
        ->and($run->pulls)->toBe([]);
});

test('a PR with only a new baseline has no table', function () {
    $run = optimizeRun();
    $run->images = ['images/photo.png' => wasteful(Images::png())];
    $run->run();

    expect(array_keys($run->published))->toBe(['.glimpse-baseline.json'])
        ->and($run->artifactFiles())->toBe(['baseline.json'])
        ->and($run->pulls[0]['body'])->toContain('<!-- glimpse-source: ')
        ->and($run->pulls[0]['body'])->not->toContain('SSIMULACRA2')
        ->and($run->pulls[0]['body'])->not->toContain('glimpse-scores');
});

test('the PR opens without scores when the report is unusable', function (Closure $change, bool $warns) {
    $run = optimizeRun();
    $run->scores = ['images/photo.png' => [91.2, 43.7]];
    $run->process();
    $change($run->received('scores.json'));
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'])
        ->and($run->pulls[0]['body'])->toContain('| <code>images/photo.png</code> | - | - |', '1 image has no SSIMULACRA2 score.')
        ->and($run->pulls[0]['body'])->not->toContain('glimpse-scores')
        ->and(str_contains($run->logs['Describe the images'], '::warning::'))->toBe($warns);
})->with([
    'missing' => [fn (string $file) => unlink($file), true],
    'not JSON' => [fn (string $file) => file_put_contents($file, '{'), true],
    'another version' => [fn (string $file) => file_put_contents($file, str_replace('"version":1', '"version":2', file_get_contents($file))), true],
    'another shape' => [fn (string $file) => file_put_contents($file, '{"images":{"a":1}}'), true],
    'an entry that is null' => [fn (string $file) => file_put_contents($file, '{"images":[null]}'), true],
    'a link' => [function (string $file) {
        rename($file, dirname($file, 2).'/real.json');
        symlink(dirname($file, 2).'/real.json', $file);
    }, true],
    'another original' => [fn (string $file) => file_put_contents($file, preg_replace('/"before":"./', '"before":"x', file_get_contents($file))), false],
    'another result' => [fn (string $file) => file_put_contents($file, preg_replace('/"after":"./', '"after":"x', file_get_contents($file))), false],
]);

test('the PR lists images without a score first, then the lowest', function () {
    $described = describeImages([
        // Shown as 90, but the page must not count it as 90 or more.
        ['path' => 'high.png', 'score' => 89.999, 'psnr' => 50],
        ['path' => 'unknown.gif'],
        ['path' => 'same.png', 'score' => 100],
        ['path' => 'low.png', 'score' => -3.456, 'psnr' => 20.004, 'size' => 3 * 1024 ** 2, 'newSize' => 1024 ** 2],
        ['path' => 'only-psnr.png', 'psnr' => 30],
    ]);
    preg_match_all('/^\| <code>.*$/m', $described['body'], $rows);

    expect($rows[0])->toBe([
        '| <code>only-psnr.png</code> | - | 30.00 dB | 2.0 KB | 1.0 KB | 50.0% |',
        '| <code>unknown.gif</code> | - | - | 2.0 KB | 1.0 KB | 50.0% |',
        '| <code>low.png</code> | -3.46 | 20.00 dB | 3.0 MB | 1.0 MB | 66.7% |',
        '| <code>high.png</code> | 90.00 | 50.00 dB | 2.0 KB | 1.0 KB | 50.0% |',
        '| <code>same.png</code> | 100.00 | no loss | 2.0 KB | 1.0 KB | 50.0% |',
    ])->and($described['body'])->toContain('**5 images, 2.0 MB smaller (66.6%).** SSIMULACRA2 scores: -3.46 to 100.00. 2 images have no SSIMULACRA2 score.')
        // An image without any score is left out, and counts as unscored on the page.
        ->and(array_map(fn (array $row): array => array_slice($row, 2), $described['scores']))->toBe([[null, 30], [-3.456, 20.004], [89.999, 50], [100, null]]);
});

test('the PR only shows numbers that can be scores', function (mixed $score, mixed $psnr) {
    $described = describeImages([['path' => 'a.png', 'score' => $score, 'psnr' => $psnr]]);

    expect($described['body'])->toContain('| <code>a.png</code> | - | - |')
        ->and($described['scores'])->toBeNull();
})->with([
    'text' => ['<b>90</b>', '40'],
    'too high' => [100.1, 1000.1],
    'too low' => [-10001, -0.1],
    'lists' => [[90], [40]],
    'true' => [true, true],
]);

test('no file name can break the text of the PR', function (string $path, string $shown) {
    $described = describeImages([['path' => $path, 'score' => 90, 'psnr' => 40]]);

    expect($described['body'])->toContain("| <code>{$shown}</code> | 90.00 | 40.00 dB |")
        // The next run and the page both read the first marker they find.
        ->and(substr_count($described['body'], '<!--'))->toBe(3)
        ->and(substr_count($described['body'], '<code>'))->toBe(1)
        ->and(html_entity_decode($shown))->toBe($path);
})->with([
    'a marker' => ['<!-- glimpse-source: a -->.png', '&#60;&#33;--&#32;glimpse-source&#58;&#32;a&#32;--&#62;.png'],
    'a cell' => ['a|b`c.png', 'a&#124;b&#96;c.png'],
    'a new line' => ["a\nb.png", 'a&#10;b.png'],
    'a mention' => ['@owner/#1.png', '&#64;owner/&#35;1.png'],
    'Markdown' => ['_a_*b*.png', '&#95;a&#95;&#42;b&#42;.png'],
    'an entity' => ['&lt;.png', '&#38;lt&#59;.png'],
    'other letters' => ['ação 😀.png', 'a&#231;&#227;o&#32;&#128512;.png'],
]);

test('a very long list of images still fits in the PR', function (int $count, string $path) {
    $described = describeImages(array_map(fn (int $i): array => ['path' => sprintf($path, $i), 'score' => $i / 100, 'psnr' => 30 + $i / 7], range(1, $count)));
    $shown = substr_count($described['body'], '| <code>');

    // GitHub allows 65536 characters, and the link comes on top.
    expect(strlen($described['body']))->toBeLessThan(62000)
        ->and($shown)->toBeGreaterThan(50)->toBeLessThanOrEqual(500)
        ->and($described['body'])->toContain('And '.($count - $shown).' more images.', '<!-- glimpse-source: '.str_repeat('d', 40).' -->', "**{$count} images, ")
        ->and(count($described['scores']))->toBeGreaterThan(500)
        ->and($described['scores'][0][2])->toBe(0.01);
})->with([
    [3000, 'images/%04d.png'],
    [3000, str_repeat('ü', 200).'/%04d.png'],
    [600, '%d.png'],
]);

test('the optimization workflow does the same for a push and for a merged pull request', function (string $event, string $branch) {
    $photo = wasteful(Images::png());
    $automation = 'automation/glimpse-'.$branch;
    $run = optimizeRun();
    $run->event = githubEvent($event, $branch);
    $source = $run->commit(['images/new.png' => $photo], $branch);
    // Only the destination branch has this commit and its image.
    if ($branch !== 'main') {
        $run->commit(['README.md' => 'Something else']);
    }
    $run->images['images/new.png'] = Images::png();
    $run->run();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/new.png', 'images/photo.png'])
        ->and($run->branches())->toEqualCanonicalizing(array_unique([$automation, $branch, 'main']))
        ->and($run->pulls)->toHaveCount(1)
        ->and($run->pulls[0]['base']['ref'])->toBe($branch)
        ->and($run->pulls[0]['head']['ref'])->toBe($automation)
        ->and($run->pulls[0]['body'])->toContain("<!-- glimpse-source: {$source} -->");

    // The next run finds that PR, and has nothing to add to it.
    $run->run();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'skipped'], implode("\n", $run->logs))
        ->and($run->calls('cli'))->toBe([]);

    // After another commit it keeps the skips of the PR and replaces it.
    $run->commit(['.glimpse-baseline.json' => baselineOf(['images/new.png' => [$photo, 'skip']])], $automation);
    $source = $run->commit(['images/other.png' => Images::png()], $branch);
    $run->run();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix', '--report='.$run->directory('process/temp').'/scores.json', '--skips-from='.$run->directory('process/temp').'/open-pr-baseline.json'])
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png'])
        ->and($run->pulls)->toHaveCount(1)
        ->and($run->pulls[0]['body'])->toContain("<!-- glimpse-source: {$source} -->");
})->with(['push', 'pull_request_target'])->with(['main', 'release/1.x']);

test('the optimization workflow refuses a branch name that the actions would trim', function (string $branch, ?string $shown) {
    $step = workflowStep(workflow('optimize-images.yml'), 'Check the name of the destination branch');
    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], env: ['BASE' => $branch]);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getOutput())->toBe($shown === null ? '' : "::error::The branch name {$shown} starts or ends with a space character. Rename the branch.\n")
        ->and($process->getExitCode())->toBe($shown === null ? 0 : 1);
})->with([
    ['main', null],
    ['release/1.x', null],
    ["it's-\"100%\"-ação", null],
    ["in\u{A0}side", null],
    ["main\u{A0}", '"main\u00a0"'],
    ["main\u{3000}", '"main\u3000"'],
    ["main\u{FEFF}", '"main\ufeff"'],
    ["\u{A0}main", '"\u00a0main"'],
    ["100%0A::warning::\u{A0}", '"100%250A::warning::\u00a0"'],
]);

test('the optimization workflow stops before anything else at such a branch name', function (string $event) {
    $run = optimizeRun();
    $run->event = githubEvent($event, "main\u{A0}");
    $run->run();

    expect($run->results)->toBe(['process' => 'failure', 'publish' => 'skipped'])
        ->and(array_keys($run->logs))->toBe(['Check the name of the destination branch'])
        ->and($run->branches())->toBe(['main']);
})->with(['push', 'pull_request_target']);

test('the optimization workflow does nothing for any other event', function (array $event) {
    $run = optimizeRun();
    // The branch exists, so that nothing but the condition stops the run.
    $run->commit(['README.md' => 'Something else'], 'automation/glimpse-main');
    $before = $run->head('automation/glimpse-main');
    $run->event = $event;
    $run->run();

    expect($run->results)->toBe(['process' => 'skipped', 'publish' => 'skipped'])
        ->and($run->calls('gh'))->toBe([])
        ->and($run->calls('cli'))->toBe([])
        ->and($run->branches())->toBe(['automation/glimpse-main', 'main'])
        ->and($run->head('automation/glimpse-main'))->toBe($before);
})->with([
    'a tag' => [githubEvent(changes: ['github.ref_type' => 'tag'])],
    // GitHub then gives the default branch as the ref.
    'a deleted branch' => [githubEvent(changes: ['github.event.deleted' => true])],
    'a push to its own PR' => [githubEvent(branch: 'automation/glimpse-main')],
    'a push to its own PR in other case' => [githubEvent(branch: 'Automation/Glimpse-main')],
    'a pull request closed without a merge' => [githubEvent('pull_request_target', changes: ['github.event.pull_request.merged' => false])],
    'a merged pull request with its own token' => [githubEvent('pull_request')],
    'a comment' => [githubEvent('pull_request_review_comment')],
    'a manual run' => [githubEvent('workflow_dispatch', changes: ['github.ref_name' => 'main', 'github.event.pull_request.merged' => null, 'github.event.pull_request.base.ref' => null])],
]);

test('the optimization workflow handles any file name and keeps file modes', function () {
    $names = [
        "images/new\nline.png", "images/tab\there.png", 'images/"double" and \'single\'.png', '-rf.png', '--.png', 'images/ação ü 写真 🏛️.png',
        'images/$(touch unsafe).png', 'images/star*.png', 'images/100% [a]?.png', 'images/UPPER.PNG', ' leading and trailing .png',
    ];
    $run = optimizeRun();
    $run->commit(function (string $root) use ($names) {
        foreach ($names as $name) {
            file_put_contents($root.'/'.$name, wasteful(Images::png()));
        }
        chmod($root.'/-rf.png', 0755);
    });
    $run->images = array_fill_keys($names, Images::png());
    $run->process();
    // Matches star*.png as a pattern, but is another file.
    $run->commit(['images/starfish.png' => Images::png()]);
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and(array_keys($run->published))->toEqualCanonicalizing(['.glimpse-baseline.json', ...$names])
        // Exactly as the CLI wrote it.
        ->and($run->published['.glimpse-baseline.json']['contents'])->toBe(file_get_contents($run->artifactBaseline()));
    foreach ($names as $name) {
        expect($run->published[$name])->toBe(['mode' => $name === '-rf.png' ? '100755' : '100644', 'contents' => Images::png()]);
    }
    foreach ($run->artifactFiles() as $file) {
        expect($file)->toMatch('/^([0-9a-f]{64}|baseline\.json|scores\.json)$/');
    }
});

test('the optimization workflow handles every image format', function () {
    $images = [
        'a.png' => Images::png(),
        'a.jpg' => Images::jpg(),
        'a.jpeg' => Images::jpg(),
        'a.gif' => Images::animatedGif(),
        'a.webp' => "RIFF\x24\0\0\0WEBPVP8 \x18\0\0\0".str_repeat("\0", 24),
        'a.avif' => file_get_contents(base_path('art/analyze.avif')),
    ];
    $run = optimizeRun();
    $run->commit(array_map(wasteful(...), $images));
    $run->images = $images;
    $run->run();

    expect($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and(array_map(fn (array $file): string => $file['contents'], array_diff_key($run->published, ['.glimpse-baseline.json' => ''])))
        ->toBeMapping($images);
});

test('the optimization workflow keeps the skips of the open PR as they were when it read its head', function () {
    $run = optimizeRun();
    $main = $run->head('main');
    $photo = wasteful(Images::png());
    $moved = $run->commit(['.glimpse-baseline.json' => baselineOf([])], 'automation/glimpse-main');
    $head = $run->commit(['.glimpse-baseline.json' => baselineOf(['images/photo.png' => [$photo, 'skip']])], 'automation/glimpse-main');
    $run->openPull($main);
    $run->commit(['images/new.png' => wasteful(Images::png())]);
    $run->images['images/new.png'] = Images::png();
    $run->branchMovesTo = $moved;
    $run->process();

    $file = $run->directory('process/temp').'/open-pr-baseline.json';
    expect($run->results['process'])->toBe('success', implode("\n", $run->logs))
        ->and($run->outputs['head'])->toBe($head)
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix', '--report='.$run->directory('process/temp').'/scores.json', '--skips-from='.$file])
        ->and(file_get_contents($file))->toBe(baselineOf(['images/photo.png' => [$photo, 'skip']]));

    // The branch moved, so this run must not replace it.
    $run->publish();
    expect($run->results['publish'])->toBe('failure')
        ->and($run->published)->toBeNull();

    $run->branchMovesTo = '';
    $run->commit(['.glimpse-baseline.json' => baselineOf(['images/photo.png' => [$photo, 'skip']])], 'automation/glimpse-main');
    $run->run();
    $entries = json_decode($run->published['.glimpse-baseline.json']['contents'], true)['files'];
    expect($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/new.png'])
        ->and(array_map(fn (array $entry): string => $entry['via'], $entries))
        ->toBe(['images/done.png' => 'optimize', 'images/new.png' => 'optimize', 'images/photo.png' => 'skip']);
});

test('the optimization workflow takes skips only from its own open PR', function (Closure $arrange) {
    $run = optimizeRun();
    $run->commit(['.glimpse-baseline.json' => baselineOf(['images/photo.png' => [wasteful(Images::png()), 'skip']])], 'automation/glimpse-main');
    $arrange($run);
    $run->run();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix', '--report='.$run->directory('process/temp').'/scores.json'])
        ->and($run->published)->toHaveKey('images/photo.png');
})->with([
    'no PR' => [fn (OptimizeRun $run) => null],
    'closed PR' => [fn (OptimizeRun $run) => $run->openPull($run->head('main'), ['state' => 'closed'])],
    'PR into another branch' => [fn (OptimizeRun $run) => $run->openPull($run->head('main'), ['base' => ['ref' => 'develop']])],
    'PR from a fork' => [fn (OptimizeRun $run) => $run->openPull($run->head('main'), ['head' => ['repo' => ['full_name' => 'other/repo']]])],
    'PR from a fork of the same owner' => [fn (OptimizeRun $run) => $run->openPull($run->head('main'), ['head' => ['repo' => ['full_name' => 'owner/fork']]])],
    'PR without a baseline' => [function (OptimizeRun $run) {
        $run->commit(['.glimpse-baseline.json' => null], 'automation/glimpse-main');
        $run->openPull(str_repeat('b', 40));
    }],
]);

test('the optimization workflow stops when it cannot read the open PR', function (string $call) {
    $run = optimizeRun();
    $run->commit(['.glimpse-baseline.json' => baselineOf([])], 'automation/glimpse-main');
    $run->openPull(str_repeat('b', 40));
    $run->ghFails = $call;
    $run->run();

    expect($run->results)->toBe(['process' => 'failure', 'publish' => 'skipped'])
        ->and($run->calls('cli'))->toBe([])
        ->and($run->head('automation/glimpse-main'))->not->toBe('');
})->with(['graphql', 'no repository', 'pulls', 'git/trees', 'git/blobs', 'truncated']);

test('the publish job stops when it cannot read the PR branch', function (string $call) {
    $run = optimizeRun();
    $run->process();
    $run->ghFails = $call;
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'failure'])
        ->and($run->published)->toBeNull();
})->with(['graphql', 'no repository']);

test('the optimization workflow stops before the CLI at a baseline that is a symlink', function () {
    $run = optimizeRun();
    $run->commit(function (string $root) {
        rename($root.'/.glimpse-baseline.json', $root.'/other.json');
        symlink('other.json', $root.'/.glimpse-baseline.json');
    });
    $run->run();

    expect($run->results)->toBe(['process' => 'failure', 'publish' => 'skipped'])
        ->and(end($run->logs))->toContain('::error::.glimpse-baseline.json is a symlink.')
        ->and($run->calls('cli'))->toBe([]);
});

test('the optimization workflow does nothing when the open PR covers the current commit', function () {
    $run = optimizeRun();
    $run->run();
    $head = $run->head('automation/glimpse-main');
    $run->run();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'skipped'])
        ->and($run->calls('cli'))->toBe([])
        ->and($run->artifactFiles())->toBe([])
        ->and($run->head('automation/glimpse-main'))->toBe($head);

    $run->commit(['README.md' => 'Something else']);
    $run->run();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'])
        ->and($run->calls('cli'))->toHaveCount(1)
        ->and($run->published)->toHaveKey('images/photo.png');
});

test('the optimization workflow starts a baseline for its images but adds no empty one', function (bool $optimizes) {
    $run = optimizeRun();
    $run->commit(['.glimpse-baseline.json' => null]);
    if (! $optimizes) {
        $run->images = [];
    }
    $run->run();

    if ($optimizes) {
        expect(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png'])
            ->and(json_decode($run->published['.glimpse-baseline.json']['contents'], true)['files'])
            ->toBe(json_decode(baselineOf(['images/photo.png' => [Images::png(), 'optimize']]), true)['files']);
    } else {
        expect($run->results)->toBe(['process' => 'success', 'publish' => 'skipped'])
            ->and($run->artifactFiles())->toBe([])
            ->and($run->outputs['changed'])->toBe('false');
    }
})->with(['with an image' => true, 'without one' => false]);

test('the optimization workflow fills a baseline that has no entries yet', function (string $baseline) {
    $run = optimizeRun();
    $run->commit(['.glimpse-baseline.json' => $baseline]);
    $run->run();

    expect($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png']);
})->with(['', '{"files":{}}', '{"files":[]}']);

test('the optimization workflow closes an outdated PR when there is nothing left to change', function () {
    $run = optimizeRun();
    $run->run();
    expect($run->pulls)->toHaveCount(1);

    $run->commit(['images/photo.png' => null]);
    $run->images = [];
    $run->run();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs))
        ->and($run->artifactFiles())->toBe([])
        ->and($run->published)->toBe([])
        ->and($run->pulls)->toBe([])
        ->and($run->head('automation/glimpse-main'))->toBe('');

    // Without a branch there is nothing to close either.
    $run->run();
    expect($run->results)->toBe(['process' => 'success', 'publish' => 'skipped']);
});

test('the optimization workflow publishes nothing after a failed check', function () {
    $run = optimizeRun();
    $run->run();
    $head = $run->head('automation/glimpse-main');
    $run->commit(['README.md' => 'Something else']);
    $run->cliStatus = 1;
    $run->run();

    expect($run->results)->toBe(['process' => 'failure', 'publish' => 'skipped'])
        ->and($run->head('automation/glimpse-main'))->toBe($head);
});

test('the publish job accepts an unrelated commit on the destination branch', function () {
    $run = optimizeRun();
    $source = $run->head('main');
    $run->process();
    $run->commit(['README.md' => 'Something else', 'images/new.png' => Images::png()]);
    $run->publish();

    expect($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png'])
        ->and($run->pulls[0]['body'])->toContain("<!-- glimpse-source: {$source} -->");
});

test('the publish job refuses what it cannot trust', function (Closure $tamper, string $message) {
    $run = optimizeRun();
    $run->process();
    $tamper($run);
    $head = $run->head('automation/glimpse-main');
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'failure'])
        ->and(end($run->logs))->toContain('::error::'.$message)
        ->and($run->published)->toBeNull()
        ->and($run->head('automation/glimpse-main'))->toBe($head);
})->with([
    'a branch name as commit' => [fn (OptimizeRun $run) => $run->outputs['sha'] = 'main', 'The original commit is not a commit ID.'],
    'no commit' => [fn (OptimizeRun $run) => $run->outputs['sha'] = '', 'The original commit is not a commit ID.'],
    'text around the commit' => [fn (OptimizeRun $run) => $run->outputs['sha'] .= "\n--> text", 'The original commit is not a commit ID.'],
    'a short commit' => [fn (OptimizeRun $run) => $run->outputs['sha'] = substr($run->outputs['sha'], 0, 39), 'The original commit is not a commit ID.'],
    'an unknown commit' => [fn (OptimizeRun $run) => $run->outputs['sha'] = str_repeat('b', 40), 'The original commit is not in the recent history of the destination branch.'],
    'a commit that left the branch' => [fn (OptimizeRun $run) => $run->rewriteMain(), 'The original commit is not in the recent history of the destination branch.'],
    'a baseline that changed meanwhile' => [fn (OptimizeRun $run) => $run->commit(['.glimpse-baseline.json' => baselineOf([])]), 'The baseline changed on the destination branch in the meantime.'],
    'an image that changed meanwhile' => [fn (OptimizeRun $run) => $run->commit(['images/photo.png' => wasteful(wasteful(Images::png()))]), 'images/photo.png changed on the destination branch in the meantime.'],
    'a new PR branch' => [fn (OptimizeRun $run) => $run->commit(['README.md' => 'Mine'], 'automation/glimpse-main'), 'The PR branch changed in the meantime.'],
    'an invented PR branch' => [fn (OptimizeRun $run) => $run->outputs['head'] = str_repeat('b', 40), 'The PR branch changed in the meantime.'],

    'a symlink' => [function (OptimizeRun $run) {
        unlink($run->artifact('images/photo.png'));
        symlink('/etc/hosts', $run->artifact('images/photo.png'));
    }, 'The new version of images/photo.png is not a file with content.'],
    'a symlink to an image' => [function (OptimizeRun $run) {
        file_put_contents(test()->configHome.'/outside.png', Images::png());
        unlink($run->artifact('images/photo.png'));
        symlink(test()->configHome.'/outside.png', $run->artifact('images/photo.png'));
    }, 'The new version of images/photo.png is not a file with content.'],
    'a broken symlink' => [function (OptimizeRun $run) {
        unlink($run->artifact('images/photo.png'));
        symlink('nowhere', $run->artifact('images/photo.png'));
    }, 'The new version of images/photo.png is not a file with content.'],
    'a directory' => [function (OptimizeRun $run) {
        unlink($run->artifact('images/photo.png'));
        mkdir($run->artifact('images/photo.png'));
    }, 'The new version of images/photo.png is not a file with content.'],
    'an empty image' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('images/photo.png'), ''), 'The new version of images/photo.png is not a file with content.'],
    'a larger image' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('images/photo.png'), wasteful(Images::png()).'!'), 'The new version of images/photo.png is larger than the original.'],
    'another image type' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('images/photo.png'), Images::animatedGif()), 'The new version of images/photo.png is image/gif, the original is image/png.'],
    'a script' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('images/photo.png'), "#!/bin/sh\necho\n"), 'The new version of images/photo.png is text/x-shellscript, the original is image/png.'],
    'text in place of text' => [function (OptimizeRun $run) {
        $run->commit(['images/text.png' => 'Some text']);
        $run->process();
        file_put_contents($run->artifact('images/text.png'), 'Text');
    }, 'The new version of images/text.png is text/plain, the original is text/plain.'],
    'a file for no path' => [fn (OptimizeRun $run) => file_put_contents(dirname($run->artifactBaseline()).'/images', 'x'), 'Received a file that belongs to no tracked image.'],
    'an untracked image' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('images/new.png'), Images::png()), 'Received a file that belongs to no tracked image.'],
    'a tracked file that is no image' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('README.md'), 'x'), 'Received a file that belongs to no tracked image.'],
    'a tracked symlink' => [fn (OptimizeRun $run) => file_put_contents($run->artifact('link.png'), Images::png()), 'Received a file that belongs to no tracked image.'],

    'a baseline that is a symlink' => [function (OptimizeRun $run) {
        rename($run->artifactBaseline(), test()->configHome.'/outside.json');
        symlink(test()->configHome.'/outside.json', $run->artifactBaseline());
    }, 'The baseline is not a regular file.'],
    'a baseline that is a directory' => [function (OptimizeRun $run) {
        unlink($run->artifactBaseline());
        mkdir($run->artifactBaseline());
    }, 'The baseline is not a regular file.'],
    'a baseline that is a symlink on the branch' => [function (OptimizeRun $run) {
        // To another tracked file, which the copy would overwrite.
        $run->outputs['sha'] = $run->commit(function (string $root) {
            rename($root.'/.glimpse-baseline.json', $root.'/other.json');
            symlink('other.json', $root.'/.glimpse-baseline.json');
        });
    }, 'The baseline is not a regular file.'],
    'an empty baseline' => [fn (OptimizeRun $run) => file_put_contents($run->artifactBaseline(), ''), 'The new baseline is not in the format of Glimpse.'],
    'a baseline of two documents' => [fn (OptimizeRun $run) => file_put_contents($run->artifactBaseline(), file_get_contents($run->artifactBaseline()).'{}'), 'The new baseline is not in the format of Glimpse.'],
    'a baseline without files' => [fn (OptimizeRun $run) => file_put_contents($run->artifactBaseline(), '{}'), 'The new baseline is not in the format of Glimpse.'],
    'a baseline with a list' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_values($files)), 'The new baseline is not in the format of Glimpse.'],
    'an entry that is no object' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => ['images/photo.png' => 'skip'] + $files), 'The new baseline is not in the format of Glimpse.'],
    'an entry with a size in text' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_replace_recursive($files, ['images/photo.png' => ['size' => '70']])), 'The new baseline is not in the format of Glimpse.'],
    'an entry without a hash' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_replace_recursive($files, ['images/photo.png' => ['xxh128' => null]])), 'The new baseline is not in the format of Glimpse.'],
    'an entry without an origin' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_replace_recursive($files, ['images/photo.png' => ['via' => null]])), 'The new baseline is not in the format of Glimpse.'],
    'a lost entry' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_diff_key($files, ['images/done.png' => ''])), 'The new baseline lost an entry.'],
    'an added entry with the size of the original' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_replace_recursive($files, ['images/photo.png' => ['size' => strlen(wasteful(Images::png()))]])), 'The new baseline has an entry that does not match a tracked image.'],
    'a changed entry with another size' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => array_replace_recursive($files, ['images/done.png' => ['size' => 1]])), 'The new baseline has an entry that does not match a tracked image.'],
    'an entry for an untracked image' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => $files + ['images/new.png' => $files['images/photo.png']]), 'The new baseline has an entry that does not match a tracked image.'],
    'an entry for a file that is no image' => [fn (OptimizeRun $run) => $run->editBaseline(fn (array $files): array => $files + ['README.md' => ['size' => 7] + $files['images/photo.png']]), 'The new baseline has an entry that does not match a tracked image.'],
]);

test('the publish job writes only what the CLI can read', function (string $search, string $replace) {
    $run = optimizeRun();
    $run->process();
    $honest = file_get_contents($run->artifactBaseline());
    file_put_contents($run->artifactBaseline(), str_replace($search, $replace, $honest, $count));
    $run->publish();

    expect($count)->toBeGreaterThan(0)
        ->and($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and($run->published['.glimpse-baseline.json']['contents'])->toBe($honest);
})->with([
    'an extra key at the top' => ['"files": {', '"extra": "text", "files": {'],
    'an extra key in an entry' => ['"size": 70,', '"size": 70, "extra": {"a": null},'],
    'another layout' => ['    ', ' '],
]);

test('the publish job accepts whole sizes of up to 18 digits, as long as their entry does not change', function (int $size) {
    $run = optimizeRun();
    $files = json_decode(baselineOf(['images/done.png' => [Images::png(), 'optimize']]), true)['files'];
    $files['images/old.png'] = ['size' => $size, 'xxh128' => 'a', 'via' => 'skip'];
    $run->commit(['.glimpse-baseline.json' => json_encode(['files' => $files])]);
    $run->process();
    // The real class of the CLI wrote this file.
    $honest = file_get_contents($run->artifactBaseline());
    $run->publish();

    expect($honest)->toContain('"size": '.$size.',')
        ->and($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and($run->published['.glimpse-baseline.json']['contents'])->toBe($honest);
})->with([0, -5, 999999999999999999, -999999999999999999]);

test('the publish job repairs broken text in the _readme', function (string $text) {
    $run = optimizeRun();
    $run->process();
    file_put_contents($run->artifactBaseline(), str_replace('Images already', $text, file_get_contents($run->artifactBaseline()), $count));
    $run->publish();

    expect($count)->toBe(1)
        ->and($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and($run->published['.glimpse-baseline.json']['contents'])->toContain('\ufffd')->not->toContain($text);
})->with(['a lone surrogate' => '\uDC00', 'invalid UTF-8' => "\xFF"]);

test('the publish job adds no _readme of its own', function () {
    $run = optimizeRun();
    $run->process();
    $baseline = json_decode(file_get_contents($run->artifactBaseline()), true);
    unset($baseline['_readme']);
    file_put_contents($run->artifactBaseline(), json_encode($baseline));
    $run->publish();

    expect($run->results['publish'])->toBe('success', implode("\n", $run->logs))
        ->and(json_decode($run->published['.glimpse-baseline.json']['contents'], true))->toBe($baseline);
});

test('the publish job refuses values that the CLI does not write', function (string $search, string $replace, string $message) {
    $run = optimizeRun();
    $run->process();
    file_put_contents($run->artifactBaseline(), preg_replace($search, $replace, file_get_contents($run->artifactBaseline()), 1, $count));
    $run->publish();

    expect($count)->toBe(1)
        ->and($run->results['publish'])->toBe('failure')
        ->and(end($run->logs))->toContain('::error::The new baseline '.$message)
        ->and($run->published)->toBeNull();
})->with([
    'size 70.5' => ['/"size": 70/', '"size": 70.5', 'is not in the format of Glimpse.'],
    'size 1.5' => ['/"size": 70/', '"size": 1.5', 'is not in the format of Glimpse.'],
    'size 70.0' => ['/"size": 70/', '"size": 70.0', 'is not in the format of Glimpse.'],
    'size 7e1' => ['/"size": 70/', '"size": 7e1', 'is not in the format of Glimpse.'],
    'size -0' => ['/"size": 70/', '"size": -0', 'is not in the format of Glimpse.'],
    'a size in text' => ['/"size": 70/', '"size": "1"', 'is not in the format of Glimpse.'],
    'a size of 19 digits' => ['/"size": 70/', '"size": 1000000000000000000', 'is not in the format of Glimpse.'],
    'a negative size of 19 digits' => ['/"size": 70/', '"size": -1000000000000000000', 'is not in the format of Glimpse.'],
    'a negative size in a changed entry' => ['/"size": 70/', '"size": -70', 'has an entry that does not match a tracked image.'],
    'a lone surrogate in a key' => ['/photo\.png/', '\\uDC00.png', 'has an entry that does not match a tracked image.'],
    'invalid UTF-8 in a key' => ['/photo\.png/', "\xFF.png", 'has an entry that does not match a tracked image.'],
    'a _readme of text' => ['/"_readme": \[[^]]*\]/', '"_readme": "text"', 'has an unknown _readme.'],
    'a _readme of null' => ['/"_readme": \[[^]]*\]/', '"_readme": null', 'has an unknown _readme.'],
    'a _readme with keys' => ['/"_readme": \[[^]]*\]/', '"_readme": {"a": "text"}', 'has an unknown _readme.'],
    'a _readme with a number' => ['/"_readme": \[[^]]*\]/', '"_readme": ["text", 1]', 'has an unknown _readme.'],
]);

test('the publish job stops at a baseline that is not JSON', function (string $contents) {
    $run = optimizeRun();
    $run->process();
    file_put_contents($run->artifactBaseline(), $contents);
    $run->publish();

    expect($run->results['publish'])->toBe('failure')
        ->and($run->published)->toBeNull();
})->with(['{"files":', '[]', '"files"', 'files: {}']);

test('the publish job refuses an open PR that changed while the images were processed', function (Closure $change) {
    $run = optimizeRun();
    $run->run();
    $run->commit(['README.md' => 'Something else']);
    $run->process();
    $change($run);
    $head = $run->head('automation/glimpse-main');
    $run->publish();

    expect($run->results)->toBe(['process' => 'success', 'publish' => 'failure'])
        ->and(end($run->logs))->toContain('::error::The PR branch changed in the meantime.')
        ->and($run->published)->toBeNull()
        ->and($run->head('automation/glimpse-main'))->toBe($head);
})->with([
    'a new commit' => [fn (OptimizeRun $run) => $run->commit(['README.md' => 'Mine'], 'automation/glimpse-main')],
    'a deleted branch' => [fn (OptimizeRun $run) => $run->deleteBranch('automation/glimpse-main')],
]);

test('the check-only workflow uses cpx and remains read-only', function () {
    $workflow = Yaml::parse(InitCommand::WORKFLOW_TEMPLATE);
    $job = workflowJob($workflow);

    expect($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and($job)->not->toHaveKey('permissions')
        ->and(array_map(workflowStepId(...), $job['steps']))
        ->toBe(['shivammathur/setup-php', 'actions/checkout', 'Check images'])
        ->and(InitCommand::WORKFLOW_TEMPLATE)->not->toContain('--fix')
        ->and(workflowStep($workflow, 'shivammathur/setup-php')['with'])
        ->toMatchArray(['php-version' => '8.5', 'tools' => 'cpx/cpx'])
        ->and(workflowStep($workflow, 'actions/checkout')['with'])->toBe(['persist-credentials' => false])
        ->and(workflowStep($workflow, 'Check images')['run'])->toBe('cpx --skip-local mathiasgrimm/glimpse-cli check .');
});

test('the check-only workflow gives the token to the check step alone', function () {
    $workflow = Yaml::parse(InitCommand::WORKFLOW_TEMPLATE);

    expect(workflowStep($workflow, 'Check images')['env'])->toBe(['GLIMPSE_TOKEN' => '${{ secrets.GLIMPSE_TOKEN }}'])
        ->and(substr_count(InitCommand::WORKFLOW_TEMPLATE, 'secrets.GLIMPSE_TOKEN'))->toBe(1);
});

/**
 * A repository with an open optimization PR: one commit on the PR branch with
 * the optimized images and a baseline with all of them.
 *
 * @param  list<string>  $images
 * @param  bool  $distinct  whether every image has other contents
 */
function skipRun(array $images = ['images/a.png', 'images/b.png'], bool $distinct = false): OptimizeRun
{
    $png = fn (string $image): string => Images::png().($distinct ? $image : '');
    $run = new OptimizeRun(test()->configHome);
    $source = $run->commit(function (string $root) use ($images, $png) {
        foreach ($images as $image) {
            is_dir(dirname($root.'/'.$image)) || mkdir(dirname($root.'/'.$image), 0755, true);
            file_put_contents($root.'/'.$image, wasteful($png($image)));
        }
        file_put_contents($root.'/README.md', 'Read me');
    });
    $run->commit([
        ...array_combine($images, array_map($png, $images)),
        '.glimpse-baseline.json' => baselineOf(array_combine($images, array_map(fn (string $image): array => [$png($image), 'optimize'], $images))),
    ], PR_BRANCH);
    $run->openPull($source);

    return $run;
}

const PR_BRANCH = 'automation/glimpse-main';

/** What the skip workflow answers after a success. */
const SKIPPED = 'Restored the original image and recorded `via: "skip"` in the baseline. Future checks skip it until its contents change.';

/** What it answers when a job stops without a known reason. */
const UNFINISHED = 'This did not finish. Comment again, and look at the log of the workflow run if it keeps failing.';

const CHANGED = 'Not skipped: the image changed after this comment, or its original did. Look at the current version and start a new comment on it, or use `glimpse skip` on your machine.';

/**
 * The entries of the baseline on the PR branch: what wrote each one, by path.
 *
 * @return array<string, string>
 */
function skipEntries(OptimizeRun $run): array
{
    return array_map(fn (array $entry): string => $entry['via'], json_decode($run->file(PR_BRANCH, '.glimpse-baseline.json')['contents'], true)['files']);
}

/** Every part of a refused skip: red, nothing written, and one reply that starts like this. */
function expectRefusal(OptimizeRun $run, string $job, string $head, string $reply): void
{
    $results = $job === 'check' ? ['check' => 'failure', 'skip' => 'skipped'] : ['check' => 'success', 'skip' => 'failure'];
    expect($run->results)->toBe($results + ['reply' => 'success'], implode("\n", $run->logs))
        ->and($run->head(PR_BRANCH))->toBe($head)
        ->and($run->replies)->toHaveCount(1)
        ->and($run->replies[0][0])->toBe('501')
        ->and($run->replies[0][1])->toStartWith($reply);
}

test('the skip workflow restores the image and commits it with its entry', function () {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png');
    $commit = $run->head(PR_BRANCH);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->describe($commit, '%P|%an|%ae|%cn|%ce|%s'))->toBe($head.'|github-actions[bot]|41898282+github-actions[bot]@users.noreply.github.com|github-actions[bot]|41898282+github-actions[bot]@users.noreply.github.com|Skip image optimization')
        ->and($run->changes($commit))->toBe(['.glimpse-baseline.json', 'images/a.png'])
        ->and($run->file($commit, 'images/a.png'))->toBe(['mode' => '100644', 'contents' => wasteful(Images::png())])
        ->and(skipEntries($run))->toBe(['images/a.png' => 'skip', 'images/b.png' => 'optimize'])
        ->and($run->branches())->toBe([PR_BRANCH, 'main'])
        ->and($run->replies)->toBe([['501', SKIPPED]])
        ->and($run->calls('gh'))->toBe([
            ['gh', 'repos/owner/repo/collaborators/writer/permission', 'check-token'],
            ['gh', 'repos/owner/repo/pulls/7', 'check-token'],
            ['gh', 'repos/owner/repo/pulls/7', 'skip-token'],
            ['gh', 'repos/owner/repo/pulls/7/comments/501/replies', 'reply-token'],
        ])
        ->and($run->calls('cli'))->toBe([])
        // The answer of GitHub has text of users, which must not reach the log.
        ->and($run->logs['Reply to the comment'])->toBe('');
});

test('the skip workflow keeps the token out of its files', function () {
    $run = skipRun();
    $run->skip('images/a.png');

    foreach (['check', 'skip'] as $job) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($run->directory($job), FilesystemIterator::SKIP_DOTS));
        $config = file_get_contents($run->directory($job).'/workspace/.git/config');
        expect($config)->toContain('helper = !gh auth git-credential');
        foreach ($files as $file) {
            expect(str_contains(file_get_contents($file->getPathname()), $job.'-token'))->toBeFalse($file->getPathname());
        }
    }
});

test('the skip workflow fetches no image that it does not need', function () {
    $run = skipRun();
    $run->commit(['images/large.png' => 'A large image'], PR_BRANCH);
    $run->skip('images/a.png');
    $large = hash('sha1', "blob 13\0A large image");

    expect($run->results['skip'])->toBe('success');
    foreach (['check', 'skip'] as $job) {
        $objects = (new Process(['git', 'cat-file', '--batch-all-objects', '--batch-check=%(objectname)'], $run->directory($job.'/workspace')))->mustRun()->getOutput();
        expect($objects)->not->toContain($large);
    }
});

test('the skip workflow commits to the branch of the PR and looks at its own destination branch', function () {
    $run = skipRun();
    // The usual branches exist too, but have nothing to do with this PR.
    $usual = $run->head(PR_BRANCH);
    $main = $run->head('main');
    $source = $run->commit(['README.md' => 'Trunk'], 'trunk');
    $run->move('add-glimpse', $source);
    $head = $run->commit(['images/a.png' => Images::png()], 'add-glimpse');
    $run->pulls = [];
    $run->openPull($source, ['head' => ['ref' => 'add-glimpse'], 'base' => ['ref' => 'trunk']]);
    $run->skip('images/a.png', [
        'github.event.comment.original_commit_id' => $head,
        'github.event.pull_request.base.ref' => 'trunk',
    ]);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->describe('add-glimpse', '%P'))->toBe($head)
        ->and($run->changes('add-glimpse'))->toBe(['.glimpse-baseline.json', 'images/a.png'])
        ->and($run->file('add-glimpse', 'images/a.png')['contents'])->toBe(wasteful(Images::png()))
        ->and([$run->head(PR_BRANCH), $run->head('main'), $run->head('trunk')])->toBe([$usual, $main, $source]);
});

test('the skip workflow accepts the command in capitals', function () {
    $run = skipRun();
    $run->skip('images/a.png', ['github.event.comment.body' => 'GLIMPSE SKIP']);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success']);
});

test('the skip workflow ignores every other comment', function (array $event) {
    $run = skipRun();
    $run->skip('images/a.png', $event);

    expect($run->results)->toBe(['check' => 'skipped', 'skip' => 'skipped', 'reply' => 'skipped'])
        ->and($run->calls('gh'))->toBe([]);
})->with([
    'another command' => [['github.event.comment.body' => 'glimpse hello']],
    'more than the command' => [['github.event.comment.body' => 'glimpse skip all']],
    'text around the command' => [['github.event.comment.body' => 'Please glimpse skip']],
    'a list without the command' => [['github.event.comment.body' => 'glimpse skipped <!-- glimpse-skip: v1 a -->']],
    'a list after other text' => [['github.event.comment.body' => 'Please glimpse skip <!-- glimpse-skip: v1 a -->']],
    'another event' => [['github.event_name' => 'issue_comment']],
]);

test('the skip workflow ends quietly for everybody who cannot write', function (?string $permission, string $fails) {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $run->permissions = array_filter(['stranger' => $permission, 'writer' => 'admin']);
    $run->ghFails = $fails;
    // Not even a request that would be refused gets an answer.
    $run->pulls[0]['state'] = 'closed';
    $run->skip('images/a.png', ['github.event.comment.user.login' => 'stranger']);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'skipped', 'reply' => 'skipped'])
        ->and($run->outputs)->toBe(['writer' => 'no', 'result' => '', 'count' => '', 'images' => ''])
        ->and(implode('', $run->logs))->not->toContain('::')
        ->and($run->replies)->toBe([])
        ->and($run->head(PR_BRANCH))->toBe($head);
})->with([
    'read' => ['read', ''],
    'triage' => ['triage', ''],
    'none' => ['none', ''],
    'an unknown user' => [null, ''],
    'a request that fails' => ['write', 'permission'],
]);

test('the skip workflow works for everybody who can write', function (string $permission) {
    $run = skipRun();
    $run->permissions = ['writer' => $permission];
    $run->skip('images/a.png');

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success']);
})->with(['write', 'maintain', 'admin']);

test('the check job refuses a request that cannot work', function (Closure $change, string $reply, string $path = 'images/a.png') {
    $run = skipRun();
    $change($run);
    $head = $run->head(PR_BRANCH);
    $run->skip($path);

    expectRefusal($run, 'check', $head, $reply);
    expect($run->outputs['images'])->toBe('');
})->with(function () {
    $pull = 'Not skipped: this only works on an open pull request with a branch in this repository.';
    yield 'a closed PR' => [fn (OptimizeRun $run) => $run->pulls[0]['state'] = 'closed', $pull];
    yield 'a fork' => [fn (OptimizeRun $run) => $run->pulls[0]['head']['repo']['full_name'] = 'fork/repo', $pull];
    yield 'a deleted fork' => [fn (OptimizeRun $run) => $run->pulls[0]['head']['repo'] = null, $pull];

    foreach (['no body' => null, 'no marker' => 'Some text', 'a short commit' => '<!-- glimpse-source: '.str_repeat('a', 39).' -->', 'a branch' => '<!-- glimpse-source: main -->'] as $name => $body) {
        yield $name => [fn (OptimizeRun $run) => $run->pulls[0]['body'] = $body, 'Not skipped: the description of this pull request does not name the commit'];
    }

    $noImage = 'Not skipped: the original commit has no supported image at this path.';
    $commit = function (array|Closure $change): Closure {
        return fn (OptimizeRun $run) => $run->pulls[0]['body'] = '<!-- glimpse-source: '.$run->commit($change).' -->';
    };
    yield 'no original' => [$commit(['images/a.png' => null]), $noImage];
    yield 'a symlink as original' => [$commit(function (string $root) {
        unlink($root.'/images/a.png');
        // What Git stores for this link looks like an image.
        symlink('GIF89a', $root.'/images/a.png');
    }), $noImage];
    yield 'an original behind a symlink' => [$commit(function (string $root) {
        rename($root.'/images', $root.'/real');
        symlink('real', $root.'/images');
    }), $noImage];
    yield 'a directory as original' => [$commit(function (string $root) {
        unlink($root.'/images/a.png');
        mkdir($root.'/images/a.png');
        file_put_contents($root.'/images/a.png/b.png', Images::png());
    }), $noImage];
    yield 'text as original' => [$commit(['images/a.png' => 'Some text']), $noImage];
    yield 'an SVG as original' => [$commit(['images/a.png' => '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"/>']), $noImage];
    yield 'an empty original' => [$commit(['images/a.png' => '']), $noImage];

    foreach (['', '/images/a.png', 'images//a.png', 'images/a.png/', './images/a.png', 'images/../images/a.png', '../a.png', '.git/a.png', 'images/.git/a.png', 'images/.GIT/a.png', 'README.md', '.github/workflows/test.yml', 'images/a.png.txt', "images/a.png\n", 'images/a.svg', '.glimpse-baseline.json'] as $path) {
        yield 'path '.json_encode($path) => [fn () => null, 'Not skipped: this comment is not on an AVIF, WebP, PNG, JPEG or GIF file.', $path];
    }
});

test('the skip job refuses what is wrong when its turn comes', function (Closure $meanwhile, string $reply) {
    $run = skipRun();
    $head = '';
    $run->skip('images/a.png', meanwhile: function (OptimizeRun $run) use ($meanwhile, &$head) {
        $meanwhile($run);
        $head = $run->head(PR_BRANCH);
    });

    expectRefusal($run, 'skip', $head, $reply);
})->with(function () {
    $pull = 'Not skipped: this only works on an open pull request with a branch in this repository.';
    yield 'a closed PR' => [fn (OptimizeRun $run) => $run->pulls[0]['state'] = 'closed', $pull];
    yield 'a fork' => [fn (OptimizeRun $run) => $run->pulls[0]['head']['repo']['full_name'] = 'fork/repo', $pull];
    yield 'no marker' => [fn (OptimizeRun $run) => $run->pulls[0]['body'] = '', 'Not skipped: the description of this pull request does not name the commit'];

    // The same original image in a commit that only one of the branches has.
    $history = 'Not skipped: the original commit of this pull request is not in the history of both branches.';
    $marker = fn (OptimizeRun $run, string $commit) => $run->pulls[0]['body'] = "<!-- glimpse-source: {$commit} -->";
    yield 'a marker that only the destination branch has' => [fn (OptimizeRun $run) => $marker($run, $run->commit(['README.md' => 'New'])), $history];
    yield 'a marker that only the PR branch has' => [function (OptimizeRun $run) use ($marker) {
        $original = $run->commit(['images/a.png' => wasteful(Images::png())], PR_BRANCH);
        $run->commit(['images/a.png' => Images::png()], PR_BRANCH);
        $marker($run, $original);
    }, $history];
    yield 'a marker that nothing has' => [fn (OptimizeRun $run) => $marker($run, str_repeat('b', 40)), $history];

    yield 'another original' => [function (OptimizeRun $run) use ($marker) {
        $source = $run->commit(['images/a.png' => wasteful(wasteful(Images::png()))]);
        $run->move(PR_BRANCH, $source);
        $run->commit(['images/a.png' => Images::png()], PR_BRANCH);
        $marker($run, $source);
    }, CHANGED];
    yield 'a changed image' => [fn (OptimizeRun $run) => $run->commit(['images/a.png' => Images::animatedGif()], PR_BRANCH), CHANGED];
    // Without its entry, so the skip is not done yet, but nobody looked at this image.
    yield 'an image that somebody else restored' => [fn (OptimizeRun $run) => $run->commit(['images/a.png' => wasteful(Images::png())], PR_BRANCH), CHANGED];

    $file = 'Not skipped: the pull request branch has no regular file at this path, or a directory of the path is a symlink.';
    yield 'a deleted image' => [fn (OptimizeRun $run) => $run->commit(['images/a.png' => null], PR_BRANCH), $file];
    yield 'a symlink' => [fn (OptimizeRun $run) => $run->commit(function (string $root) {
        unlink($root.'/images/a.png');
        symlink('b.png', $root.'/images/a.png');
    }, PR_BRANCH), $file];
    yield 'a symlink as directory' => [fn (OptimizeRun $run) => $run->commit(function (string $root) {
        rename($root.'/images', $root.'/real');
        symlink('real', $root.'/images');
    }, PR_BRANCH), $file];

    $baseline = 'Not skipped: `.glimpse-baseline.json` on the pull request branch is a symlink or not in the format of Glimpse.';
    yield 'a symlink as baseline' => [fn (OptimizeRun $run) => $run->commit(function (string $root) {
        rename($root.'/.glimpse-baseline.json', $root.'/other.json');
        symlink('other.json', $root.'/.glimpse-baseline.json');
    }, PR_BRANCH), $baseline];
    yield 'a directory as baseline' => [fn (OptimizeRun $run) => $run->commit(function (string $root) {
        unlink($root.'/.glimpse-baseline.json');
        mkdir($root.'/.glimpse-baseline.json');
        file_put_contents($root.'/.glimpse-baseline.json/file', '');
    }, PR_BRANCH), $baseline];
});

/** Baselines that the CLI does not accept. */
dataset('malformed baselines', [
    'not JSON' => ['{"files":'],
    'text' => ['"files"'],
    'a list' => ['[]'],
    'null' => ['null'],
    'without files' => ['{}'],
    'two documents' => ['{"files":{}}{"files":{}}'],
    'a list of entries' => ['{"files":[{"size":1,"xxh128":"a","via":"skip"}]}'],
    'a path that is a number' => ['{"files":{"12":{"size":1,"xxh128":"a","via":"skip"}}}'],
    'text as entry' => ['{"files":{"a.png":"skip"}}'],
    'size in text' => ['{"files":{"a.png":{"size":"1","xxh128":"a","via":"skip"}}}'],
    'size 1.5' => ['{"files":{"a.png":{"size":1.5,"xxh128":"a","via":"skip"}}}'],
    'size 1.0' => ['{"files":{"a.png":{"size":1.0,"xxh128":"a","via":"skip"}}}'],
    'a size too large for an integer' => ['{"files":{"a.png":{"size":10000000000000000000,"xxh128":"a","via":"skip"}}}'],
    'no hash' => ['{"files":{"a.png":{"size":1,"via":"skip"}}}'],
    'no origin' => ['{"files":{"a.png":{"size":1,"xxh128":"a"}}}'],
    'invalid UTF-8' => ["{\"files\":{\"\xFF.png\":{\"size\":1,\"xxh128\":\"a\",\"via\":\"skip\"}}}"],
]);

test('the skip job refuses a baseline that the CLI does not accept either', function (string $contents) {
    $run = skipRun();
    $run->commit(['.glimpse-baseline.json' => $contents], PR_BRANCH);
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png');

    expectRefusal($run, 'skip', $head, 'Not skipped: `.glimpse-baseline.json` on the pull request branch is a symlink or not in the format of Glimpse.');
    file_put_contents($this->configHome.'/baseline.json', $contents);
    expect(fn () => BaselineFile::read($this->configHome.'/baseline.json'))->toThrow(ApiException::class);
})->with('malformed baselines');

test('the skip job writes the same baseline and the same image as the CLI', function (?string $contents) {
    $run = skipRun();
    $run->commit(['.glimpse-baseline.json' => $contents], PR_BRANCH);
    $head = $run->head(PR_BRANCH);
    $expected = $run->skipWithCli($head, 'images/a.png', $run->head('main'));
    $run->skip('images/a.png');
    $commit = $run->head(PR_BRANCH);

    expect($run->results['skip'])->toBe('success', implode("\n", $run->logs))
        ->and($commit)->not->toBe($head)
        ->and($run->file($commit, 'images/a.png'))->toBe($expected['image'])
        ->and($run->file($commit, '.glimpse-baseline.json'))->toBe(['mode' => '100644', 'contents' => $expected['baseline']]);
})->with([
    'no baseline' => [null],
    'an empty file' => [''],
    'only a line break' => ["\n"],
    'no entries' => ['{"files":{}}'],
    'an empty list' => ['{"files":[]}'],
    'an old _readme' => ['{"_readme":["Old text"],"files":{"images/a.png":{"size":1,"xxh128":"a","via":"optimize"}}}'],
    'extra keys' => ['{"a":1,"files":{"z.png":{"via":"skip","b":[],"xxh128":"a","size":0}}}'],
    'a negative size' => ['{"files":{"z.png":{"size":-5,"xxh128":"a","via":"skip"}}}'],
    'the largest and the smallest size' => ['{"files":{"y.png":{"size":-999999999999999999,"xxh128":"a","via":"skip"},"z.png":{"size":999999999999999999,"xxh128":"a","via":"skip"}}}'],
    // jq and PHP must agree on the order and on how to write each character.
    'odd names' => [json_encode(['files' => array_fill_keys(
        ['z.png', 'Z.png', 'images/a-b.png', 'images/a/b.png', 'images/a.jpg', 'é.png', 'ﬀ.png', '😀.png', "\u{E000}.png", '10.png', '9.png', 'a"b.png', 'a\\b.png', "a\nb\t\x01.png", '</a>&\'.png', '-a.png'],
        ['size' => 12345678, 'xxh128' => str_repeat('a', 32), 'via' => 'analyze'],
    )])],
    'many entries' => [json_encode(['files' => array_combine(
        array_map(fn (int $number): string => "images/{$number}.png", range(300, 1)),
        array_fill(0, 300, ['size' => 1, 'xxh128' => str_repeat('a', 32), 'via' => 'optimize']),
    )])],
]);

test('the skip workflow handles every file name', function (string $name) {
    $run = skipRun([$name, 'images/b.png']);
    $head = $run->head(PR_BRANCH);
    $expected = $run->skipWithCli($head, './'.$name, $run->head('main'));
    $run->skip($name);
    $commit = $run->head(PR_BRANCH);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->changes($commit))->toEqualCanonicalizing(['.glimpse-baseline.json', $name])
        ->and($run->file($commit, $name))->toBe($expected['image'])
        ->and($run->file($commit, '.glimpse-baseline.json')['contents'])->toBe($expected['baseline'])
        ->and($run->replies)->toBe([['501', SKIPPED]])
        ->and(file_exists($run->directory('skip/workspace/unsafe')))->toBeFalse();
})->with([
    'a backslash' => 'images\\a.png',
    'a space' => 'images/a space.png',
    'a line break' => "images/a\nb.png",
    'quotes' => 'images/"a\' b.png',
    'a leading dash' => '-a.png',
    'pathspec magic' => ':(glob)*.png',
    'a glob' => 'images/[ab]*.png',
    'a command' => 'images/$(touch unsafe)`touch unsafe`.png',
    'non-ASCII letters' => 'images/фото é 😀.png',
    'commas' => 'images/a,b,c.png',
    'dots' => 'images/..a...png',
    'an upper case extension' => 'images/a.PNG',
]);

test('the skip workflow keeps the mode of the image', function () {
    $run = skipRun();
    $run->commit(fn (string $root) => chmod($root.'/images/a.png', 0755), PR_BRANCH);
    $run->skip('images/a.png');

    expect($run->results['skip'])->toBe('success')
        ->and($run->file(PR_BRANCH, 'images/a.png'))->toBe(['mode' => '100755', 'contents' => wasteful(Images::png())]);
});

test('two skips from the same review both work', function (string $first, string $second) {
    $run = skipRun();
    $review = ['github.event.comment.original_commit_id' => $run->head(PR_BRANCH)];
    // Both are checked before the first one is carried out.
    $run->skip($second, $review, function (OptimizeRun $run) use ($first, $review) {
        $run->skip($first, $review);
        expect($run->results['skip'])->toBe('success');
    });

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->file(PR_BRANCH, 'images/a.png')['contents'])->toBe(wasteful(Images::png()))
        ->and($run->file(PR_BRANCH, 'images/b.png')['contents'])->toBe(wasteful(Images::png()))
        ->and(skipEntries($run))->toBe(['images/a.png' => 'skip', 'images/b.png' => 'skip'])
        ->and($run->replies)->toBe([['501', SKIPPED], ['501', SKIPPED]]);
})->with([['images/a.png', 'images/b.png'], ['images/b.png', 'images/a.png']]);

test('a skip works after the optimization workflow replaced the branch, unless the image changed', function (bool $changed) {
    $run = optimizeRun();
    $run->run();
    $before = $run->head(PR_BRANCH);
    $run->skip('images/photo.png', meanwhile: function (OptimizeRun $run) use ($changed) {
        $run->commit(['README.md' => 'Something else']);
        if ($changed) {
            $run->images['images/photo.png'] = Images::png()."\0";
        }
        $run->run();
        expect($run->results)->toBe(['process' => 'success', 'publish' => 'success'], implode("\n", $run->logs));
    });
    $after = $run->head(PR_BRANCH);

    // The commit of the review is on no branch any more.
    expect($run->branchesWith($before))->toBe([]);
    if ($changed) {
        expectRefusal($run, 'skip', $after, CHANGED);
    } else {
        expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
            ->and($run->file(PR_BRANCH, 'images/photo.png')['contents'])->toBe(wasteful(Images::png()))
            ->and(skipEntries($run))->toBe(['images/done.png' => 'optimize', 'images/photo.png' => 'skip']);
    }
})->with(['the same image' => false, 'another image' => true]);

test('a commit of the review that GitHub does not have any more counts as another image', function () {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png', ['github.event.comment.original_commit_id' => str_repeat('b', 40)]);

    expectRefusal($run, 'skip', $head, CHANGED);
});

test('a skip that is already there succeeds without a commit', function () {
    $run = skipRun();
    $review = ['github.event.comment.original_commit_id' => $run->head(PR_BRANCH)];
    $run->skip('images/a.png', $review);
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png', $review);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->head(PR_BRANCH))->toBe($head)
        ->and($run->replies)->toBe([['501', SKIPPED], ['501', SKIPPED]]);
});

test('a skip restores an image that was optimized again after its skip', function () {
    $run = skipRun();
    $run->skip('images/a.png');
    $baseline = $run->file(PR_BRANCH, '.glimpse-baseline.json');
    $run->commit(['images/a.png' => Images::png()], PR_BRANCH);
    $run->skip('images/a.png');
    $commit = $run->head(PR_BRANCH);

    expect($run->results['skip'])->toBe('success', implode("\n", $run->logs))
        ->and($run->changes($commit))->toBe(['images/a.png'])
        ->and($run->file($commit, 'images/a.png')['contents'])->toBe(wasteful(Images::png()))
        ->and($run->file($commit, '.glimpse-baseline.json'))->toBe($baseline);
});

test('the attributes of the repository do not change what the skip job writes', function (string $attributes) {
    $run = skipRun();
    $run->commit(function (string $root) use ($attributes) {
        // Not for the commit of this test itself.
        file_put_contents($root.'/.git/info/attributes', "* !text !eol !working-tree-encoding\n");
        file_put_contents($root.'/.gitattributes', "*.json {$attributes}\n*.png {$attributes}\n");
    }, PR_BRANCH);
    $run->skip('images/a.png');

    expect($run->results['skip'])->toBe('success', implode("\n", $run->logs))
        ->and($run->file(PR_BRANCH, 'images/a.png')['contents'])->toBe(wasteful(Images::png()))
        ->and(skipEntries($run))->toBe(['images/a.png' => 'skip', 'images/b.png' => 'optimize']);
})->with(['text eol=crlf', 'working-tree-encoding=UTF-16LE']);

test('a skip of an unchanged original only adds the entry', function () {
    $run = skipRun();
    $run->commit(['images/a.png' => wasteful(Images::png()), '.glimpse-baseline.json' => baselineOf(['images/a.png' => [wasteful(Images::png()), 'analyze']])], PR_BRANCH);
    $run->skip('images/a.png');

    expect($run->results['skip'])->toBe('success')
        ->and($run->changes($run->head(PR_BRANCH)))->toBe(['.glimpse-baseline.json'])
        ->and(skipEntries($run))->toBe(['images/a.png' => 'skip']);
});

test('the skip job reads everything again when somebody pushes at the same time', function () {
    $run = skipRun();
    $theirs = $run->prepare(['README.md' => 'Mine', 'images/b.png' => wasteful(Images::png())], PR_BRANCH);
    $run->beforePush = ['update-ref refs/heads/'.PR_BRANCH." {$theirs}"];
    $run->skip('images/a.png');
    $commit = $run->head(PR_BRANCH);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->describe($commit, '%P'))->toBe($theirs)
        ->and($run->changes($commit))->toBe(['.glimpse-baseline.json', 'images/a.png'])
        ->and($run->file($commit, 'README.md')['contents'])->toBe('Mine')
        ->and($run->replies)->toBe([['501', SKIPPED]]);
});

test('the second attempt of the skip job refuses an image that changed', function () {
    $run = skipRun();
    $theirs = $run->prepare(['images/a.png' => Images::animatedGif()], PR_BRANCH);
    $run->beforePush = ['update-ref refs/heads/'.PR_BRANCH." {$theirs}"];
    $run->skip('images/a.png');

    expectRefusal($run, 'skip', $theirs, CHANGED);
});

test('the skip job stops after two attempts', function () {
    $run = skipRun();
    $first = $run->prepare(['README.md' => 'One'], PR_BRANCH);
    $second = $run->prepare(['README.md' => 'Two'], PR_BRANCH);
    $third = $run->prepare(['README.md' => 'Three'], PR_BRANCH);
    $run->beforePush = array_map(fn (string $commit): string => 'update-ref refs/heads/'.PR_BRANCH." {$commit}", [$first, $second, $third]);
    $run->skip('images/a.png');

    expectRefusal($run, 'skip', $second, 'Not skipped: the pull request branch did not accept the commit');
    expect($run->beforePush)->toHaveCount(1);
});

test('the skip job does not bring back a branch that somebody deletes at the same time', function () {
    $run = skipRun();
    $run->beforePush = ['update-ref -d refs/heads/'.PR_BRANCH];
    $run->skip('images/a.png');

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'failure', 'reply' => 'success'])
        ->and($run->branches())->toBe(['main'])
        ->and($run->replies)->toBe([['501', UNFINISHED]]);
});

test('the skip job takes no other blob and no broken hash from the check job', function (string $output, string $value, string $reply) {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $blob = fn (string $file): string => blobOf($run, $file);
    $image = [
        'path' => 'images/a.png',
        'blob' => $blob('main:images/a.png'),
        'reviewed' => $blob(PR_BRANCH.':images/a.png'),
        'size' => strlen(wasteful(Images::png())),
        'xxh128' => hash('xxh128', wasteful(Images::png())),
    ];
    $images = [[$output => str_replace('README', $blob('main:README.md'), $value)] + $image];
    $run->skip('images/a.png', handover: ['images' => $output === 'images' ? $value : base64_encode(gzencode(json_encode($images)))]);

    expectRefusal($run, 'skip', $head, $reply);
})->with([
    'another blob' => ['blob', 'README', CHANGED],
    'no blob' => ['blob', '', UNFINISHED],
    'a path as blob' => ['blob', 'main:README.md', UNFINISHED],
    'no hash' => ['xxh128', '', UNFINISHED],
    'a short hash' => ['xxh128', str_repeat('a', 31), UNFINISHED],
    'text as hash' => ['xxh128', str_repeat('a', 32)."\n\",", UNFINISHED],
    'a hash in capitals' => ['xxh128', str_repeat('A', 32), UNFINISHED],
    'nothing' => ['images', '', UNFINISHED],
    'no images' => ['images', base64_encode(gzencode('[]')), UNFINISHED],
]);

/** The id that Git has for a file, such as main:README.md. */
function blobOf(OptimizeRun $run, string $file): string
{
    return trim((new Process(['git', 'rev-parse', $file], test()->configHome.'/remote.git'))->mustRun()->getOutput());
}

/**
 * The comment of Glimpse Compare on these images, as they are on the PR branch.
 *
 * @param  list<string>  $images
 * @return array<string, string>
 */
function skipList(OptimizeRun $run, array $images, ?Closure $change = null): array
{
    $rows = array_map(fn (string $image): array => [$image, blobOf($run, 'main:'.$image), blobOf($run, PR_BRANCH.':'.$image)], $images);

    return ['github.event.comment.body' => 'glimpse skip '.count($rows)." images\n\n<!-- glimpse-skip: v1 ".base64_encode(gzencode(json_encode($change ? $change($rows) : $rows))).' -->'];
}

/** Ways to write a path that need care in a shell, in Git or in JSON. */
const ODD_IMAGES = ['images/a.png', "images/new\nline.png", 'images/ü "b" \'c\' $(x) \\.png', '-c.png', ':(glob)*.png'];

test('a list of images becomes one commit', function () {
    $run = skipRun([...ODD_IMAGES, 'images/keep.png'], distinct: true);
    $head = $run->head(PR_BRANCH);
    // The comment itself is on another image, and its commit does not matter.
    $run->skip('images/keep.png', skipList($run, ODD_IMAGES) + ['github.event.comment.original_commit_id' => str_repeat('b', 40)]);
    $commit = $run->head(PR_BRANCH);

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and($run->describe($commit, '%P'))->toBe($head)
        ->and(skipEntries($run))->toEqualCanonicalizing([...array_fill_keys(ODD_IMAGES, 'skip'), 'images/keep.png' => 'optimize'])
        ->and($run->file($commit, 'images/keep.png')['contents'])->toBe(Images::png().'images/keep.png')
        ->and($run->replies)->toBe([['501', "As of {$commit}, this pull request has the original of 5 images. Future checks skip an image until its contents change.\n\n<!-- glimpse-skipped: {$commit} -->"]]);
    foreach (ODD_IMAGES as $image) {
        $original = wasteful(Images::png().$image);
        expect($run->file($commit, $image))->toBe(['mode' => '100644', 'contents' => $original])
            ->and(json_decode($run->file($commit, '.glimpse-baseline.json')['contents'], true)['files'][$image])->toBe(['size' => strlen($original), 'xxh128' => hash('xxh128', $original), 'via' => 'skip']);
    }
});

test('a list writes the same as one comment per image', function () {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $comment = skipList($run, ['images/b.png', 'images/a.png']);
    $written = fn (): array => array_map(fn (string $file): array => $run->file(PR_BRANCH, $file), ['.glimpse-baseline.json', 'images/a.png', 'images/b.png']);
    $run->skip('images/a.png');
    $run->skip('images/b.png');
    $single = $written();
    $run->move(PR_BRANCH, $head);
    $run->skip('images/a.png', $comment);

    expect($written())->toBe($single)
        ->and($run->describe(PR_BRANCH, '%P'))->toBe($head);
});

test('the longest list works', function () {
    $images = array_map(fn (int $i): string => 'images/'.hash('sha256', (string) $i).'.png', range(1, 500));
    $run = skipRun($images, distinct: true);
    $run->skip($images[0], skipList($run, $images));

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'], implode("\n", $run->logs))
        ->and(array_unique(skipEntries($run)))->toBe([$images[array_search(min($images), $images)] => 'skip'])
        ->and(array_diff(skipEntries($run), ['skip']))->toBe([])
        ->and(skipEntries($run))->toHaveCount(500)
        ->and(strlen($run->outputs['images']))->toBeLessThan(120_000);
});

test('a list that is done already names the commit without a new one', function () {
    $run = skipRun();
    $comment = skipList($run, ['images/a.png']);
    $run->skip('images/a.png', $comment);
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png', $comment);

    expect($run->head(PR_BRANCH))->toBe($head)
        ->and($run->replies[1])->toBe($run->replies[0])
        ->and($run->replies[1][1])->toStartWith("As of {$head}, this pull request has the original of 1 image.");
});

test('the rest of a list is still restored when some of it is done', function () {
    $run = skipRun();
    $comment = skipList($run, ['images/a.png', 'images/b.png']);
    $run->skip('images/a.png');
    $run->skip('images/a.png', $comment);
    $commit = $run->head(PR_BRANCH);

    expect($run->results['skip'])->toBe('success', implode("\n", $run->logs))
        ->and($run->changes($commit))->toBe(['.glimpse-baseline.json', 'images/b.png'])
        ->and(skipEntries($run))->toBe(['images/a.png' => 'skip', 'images/b.png' => 'skip']);
});

test('a list changes nothing when one of its images cannot be restored', function (string $job, ?Closure $change, ?Closure $meanwhile, string $reply) {
    $run = skipRun();
    $head = '';
    $run->skip('images/a.png', skipList($run, ['images/a.png', 'images/b.png'], $change), function (OptimizeRun $run) use ($meanwhile, &$head) {
        $meanwhile && $meanwhile($run);
        $head = $run->head(PR_BRANCH);
    });

    expectRefusal($run, $job, $head, $reply);
    expect($run->replies[0][1])->toEndWith("\n\nNone of the 2 images of this comment was changed.");
})->with([
    'another original' => ['check', fn (array $rows) => [$rows[0], [$rows[1][0], str_repeat('a', 40), $rows[1][2]]], null, CHANGED],
    'another optimized image' => ['skip', fn (array $rows) => [$rows[0], [$rows[1][0], $rows[1][1], str_repeat('a', 40)]], null, CHANGED],
    'an image that changed since' => ['skip', null, fn (OptimizeRun $run) => $run->commit(['images/b.png' => Images::animatedGif()], PR_BRANCH), CHANGED],
    'an image that is gone' => ['skip', null, fn (OptimizeRun $run) => $run->commit(['images/b.png' => null], PR_BRANCH), 'Not skipped: the pull request branch has no regular file at this path'],
    'no original' => ['check', fn (array $rows) => [$rows[0], ['images/c.png', ...array_slice($rows[1], 1)]], null, 'Not skipped: the original commit has no supported image'],
    'no image' => ['check', fn (array $rows) => [$rows[0], ['README.md', ...array_slice($rows[1], 1)]], null, 'Not skipped: this comment is not on an AVIF'],
    'a path outside' => ['check', fn (array $rows) => [$rows[0], ['../b.png', ...array_slice($rows[1], 1)]], null, 'Not skipped: this comment is not on an AVIF'],
    'a line break at the end' => ['check', fn (array $rows) => [$rows[0], ["images/b.png\n", ...array_slice($rows[1], 1)]], null, 'Not skipped: this comment is not on an AVIF'],
]);

test('the check job refuses what is not a list of images', function (?string $text, ?Closure $change = null) {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $comment = $change ? skipList($run, ['images/a.png'], $change) : ['github.event.comment.body' => "glimpse skip 1 image <!-- glimpse-skip: v1 {$text} -->"];
    $run->skip('images/a.png', $comment);

    expectRefusal($run, 'check', $head, 'Not skipped: the list of images in this comment is not valid');
})->with([
    'no Base64' => ['a'],
    'not compressed' => [base64_encode('[]')],
    'no JSON' => [base64_encode(gzencode('['))],
    'two lists' => [base64_encode(gzencode('[["a.png"]] [["a.png"]]'))],
    'an empty list' => [null, fn () => []],
    'an object' => [null, fn (array $rows) => ['a' => $rows[0]]],
    'too short a row' => [null, fn (array $rows) => [array_slice($rows[0], 0, 2)]],
    'no text as path' => [null, fn (array $rows) => [[1, ...array_slice($rows[0], 1)]]],
    'a zero byte in a path' => [null, fn (array $rows) => [["images/a.png\0.png", ...array_slice($rows[0], 1)]]],
    'a short id' => [null, fn (array $rows) => [[$rows[0][0], 'abc', $rows[0][2]]]],
    'an id with a line break' => [null, fn (array $rows) => [[$rows[0][0], $rows[0][1], $rows[0][2]."\n"]]],
    'the same path twice' => [null, fn (array $rows) => [$rows[0], $rows[0]]],
    'more than 500 images' => [null, fn (array $rows) => array_map(fn (int $i): array => ["images/{$i}.png", ...array_slice($rows[0], 1)], range(1, 501))],
    'far too much text' => [null, fn (array $rows) => [[str_repeat('a', 2_000_000).'.png', ...array_slice($rows[0], 1)]]],
]);

test('a list that cannot be read is refused, not taken as one image', function (string $body) {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $run->skip('images/a.png', ['github.event.comment.body' => $body]);

    expectRefusal($run, 'check', $head, 'Not skipped: the list of images in this comment is not valid');
})->with([
    'another version' => 'glimpse skip 2 images <!-- glimpse-skip: v2 abcd -->',
    'other letters' => 'glimpse skip 2 images <!-- GLIMPSE-SKIP: v1 abcd -->',
]);

test('two valid lists in one comment are refused', function () {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    $lists = array_map(fn (string $image): string => skipList($run, [$image])['github.event.comment.body'], ['images/a.png', 'images/b.png']);
    $run->skip('images/a.png', ['github.event.comment.body' => implode("\n", $lists)]);

    expectRefusal($run, 'check', $head, 'Not skipped: the list of images in this comment is not valid');
});

test('a list that is too long for the next job is refused', function () {
    // Names that hardly compress, just short enough for the comment itself.
    $images = array_map(fn (int $i): string => substr(strtr(base64_encode(hash('sha512', "a{$i}", true).hash('sha512', "b{$i}", true)), '+/=', '-_-'), 0, 150).'.png', range(1, 500));
    $run = skipRun($images, distinct: true);
    $head = $run->head(PR_BRANCH);
    $comment = skipList($run, $images);
    $run->skip('images/a.png', $comment);

    expect(strlen($comment['github.event.comment.body']))->toBeLessThan(120_000);
    expectRefusal($run, 'check', $head, 'Not skipped: the list of images in this comment is not valid, or too long.');
    expect($run->logs['Check the request and hash the original images'])->toContain('The list of images is too long to hand over.');
});

test('writers also get an answer when a job breaks', function (string $fails, array $results) {
    $run = skipRun();
    $head = $run->head(PR_BRANCH);
    if ($fails === 'timeout') {
        $run->skip('images/a.png', timeout: true);
    } else {
        $run->skip('images/a.png', meanwhile: function (OptimizeRun $run) {
            $run->ghFails = 'pulls/7';
        });
    }

    expect($run->results)->toBe($results)
        ->and($run->head(PR_BRANCH))->toBe($head)
        ->and($run->replies)->toBe($fails === 'timeout' ? [['501', UNFINISHED]] : []);
})->with([
    'a timeout' => ['timeout', ['check' => 'success', 'skip' => 'cancelled', 'reply' => 'success']],
    // The reply fails here as well, which is only a warning.
    'GitHub is down' => ['gh', ['check' => 'success', 'skip' => 'failure', 'reply' => 'success']],
]);

test('a check that breaks is answered too', function () {
    $run = skipRun();
    $run->ghFails = 'pulls/7';
    $run->skip('images/a.png');
    expect($run->results)->toBe(['check' => 'failure', 'skip' => 'skipped', 'reply' => 'success'])
        ->and($run->logs['Reply to the comment'])->toContain('::warning::Could not reply to the comment.');

    // A commit that GitHub does not have.
    $run->ghFails = '';
    $run->pulls[0]['body'] = '<!-- glimpse-source: '.str_repeat('b', 40).' -->';
    $run->skip('images/a.png');
    expectRefusal($run, 'check', $run->head(PR_BRANCH), UNFINISHED);
});

test('a reply that fails does not change the result', function () {
    $run = skipRun();
    $run->ghFails = 'replies';
    $run->skip('images/a.png');

    expect($run->results)->toBe(['check' => 'success', 'skip' => 'success', 'reply' => 'success'])
        ->and($run->replies)->toBe([])
        ->and($run->logs['Reply to the comment'])->toContain('::warning::Could not reply to the comment.');
});

test('the skip workflow answers a reply in the thread it belongs to', function () {
    $run = skipRun();
    $run->skip('images/a.png', ['github.event.comment.in_reply_to_id' => '42']);

    expect($run->results['skip'])->toBe('success')
        ->and($run->replies)->toBe([['42', SKIPPED]]);
});

test('every result of the skip workflow has its own answer', function () {
    $workflow = workflow('skip-image.yml');
    $scripts = fn (string $job): string => implode("\n", array_column(workflowJob($workflow, $job)['steps'], 'run'));
    preg_match_all('/^ *refuse (\w+) \'|result=(\w+)\'/m', $scripts('check').$scripts('skip'), $results, PREG_SET_ORDER);
    preg_match_all('/^ *(\w+)\) body=\'(.+)\' ;;$/m', $scripts('reply'), $answers);

    expect(array_values(array_unique(array_map(fn (array $match): string => end($match), $results))))
        ->toEqualCanonicalizing($answers[1])
        ->and(array_unique($answers[2]))->toHaveCount(count($answers[1]));
});

test('the init template starts on a push to the listed branches and on a comment', function () {
    $workflow = Yaml::parse(InitCommand::OPTIMIZE_TEMPLATE);

    expect($workflow['on'])->toBe([
        'push' => ['branches' => ['main']],
        'pull_request_review_comment' => ['types' => ['created']],
    ])
        ->and(array_map(fn (array $job): string => $job['if'], $workflow['jobs']))->toBe([
            'optimize-images' => "github.event_name == 'push'",
            // The reusable workflow decides which command it is.
            'skip-image' => "github.event_name == 'pull_request_review_comment' && startsWith(github.event.comment.body, 'glimpse ')",
        ])
        ->and(InitCommand::OPTIMIZE_TEMPLATE)->toContain("# List every branch whose images should be optimized.\n    branches: [main]\n");
});

test('the init template can only read, except in the two jobs that need more', function () {
    $workflow = Yaml::parse(InitCommand::OPTIMIZE_TEMPLATE);
    $write = ['contents' => 'write', 'pull-requests' => 'write'];

    expect($workflow['permissions'])->toBe(['contents' => 'read'])
        ->and(array_map(fn (array $job): ?array => $job['permissions'] ?? null, $workflow['jobs']))->toBe([
            'optimize-images' => $write,
            'skip-image' => $write,
        ]);
});

// GitHub does not start a run when a nested job asks for more than its caller grants.
test('each job of the init template grants exactly what the jobs of its reusable workflow ask for', function (string $name) {
    $levels = ['none' => 0, 'read' => 1, 'write' => 2];
    $caller = Yaml::parse(InitCommand::OPTIMIZE_TEMPLATE);
    $job = $caller['jobs'][$name];

    expect(preg_match('~^mathiasgrimm/glimpse-cli/\.github/workflows/([^@]+)@~', $job['uses'], $match))->toBe(1);
    $called = workflow($match[1]);

    $highest = [];
    foreach ($called['jobs'] as $nested) {
        // Without permissions of its own, a job has those of its workflow.
        foreach ($nested['permissions'] ?? $called['permissions'] as $scope => $level) {
            if ($levels[$level] > $levels[$highest[$scope] ?? 'none']) {
                $highest[$scope] = $level;
            }
        }
    }

    expect($highest)->not->toBeEmpty()
        ->and($job['permissions'] ?? $caller['permissions'])->toBeMapping($highest);
})->with(array_keys(Yaml::parse(InitCommand::OPTIMIZE_TEMPLATE)['jobs']));

test('this repository uses the workflow that init writes, but at the major tag', function () {
    $workflow = str_replace('@2f4fe6897a8db3769338f5dbd8a5fe13f8505d73 # v1.11.0', '@v1', InitCommand::OPTIMIZE_TEMPLATE, $pins);

    expect($pins)->toBe(2)
        ->and(file_get_contents(base_path(InitCommand::WORKFLOW_PATH)))->toBe($workflow."\n");
});

test('the init template calls the reusable workflows at the commit of a release without embedding their steps', function () {
    preg_match_all('~uses: mathiasgrimm/glimpse-cli/(\.github/workflows/[^@]+)@(.+)~', InitCommand::OPTIMIZE_TEMPLATE, $matches, PREG_SET_ORDER);
    expect($matches)->toHaveCount(2);
    foreach ($matches as $match) {
        expect(file_get_contents(base_path($match[1])))->toContain('workflow_call:')
            ->and($match[2])->toBe('2f4fe6897a8db3769338f5dbd8a5fe13f8505d73 # v1.11.0');
    }
    expect(InitCommand::OPTIMIZE_TEMPLATE)->not->toContain('runs-on:', 'steps:', 'script:', 'run:');
});
