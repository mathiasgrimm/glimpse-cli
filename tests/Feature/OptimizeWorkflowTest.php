<?php

use MathiasGrimm\GlimpseCli\Commands\InitCommand;
use MathiasGrimm\GlimpseCli\Support\BaselineFile;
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
 * A job of a workflow, the first one by default. Only the optimization
 * workflow has a second job. Any other job would escape the assertions
 * below, so it fails here.
 *
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function workflowJob(array $workflow, ?string $name = null): array
{
    $names = array_keys($workflow['jobs']);
    expect($names)->toBe($names[0] === 'process' ? ['process', 'publish'] : [$names[0]]);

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
 * The inputs of the two checkouts of a reusable workflow: first the CLI,
 * then the repository of the caller.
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
 * Runs the optimization workflow as GitHub does: the real scripts, expressions
 * and conditions, with a bare repository as GitHub, a fake gh in front of it, a
 * fake CLI, and a few lines in place of each action.
 */
final class OptimizeRun
{
    /** @var array<string, string> What the CLI finds to optimize, by path. */
    public array $images = [];

    public int $cliStatus = 0;

    /** The gh call that fails, by a part of its arguments. */
    public string $ghFails = '';

    /** Where the PR branch moves right after a run has read its head. */
    public string $branchMovesTo = '';

    /** @var list<array<string, mixed>> The PRs of the repository, as in the API. */
    public array $pulls = [];

    /** @var array<string, string> success, failure or skipped, by job. */
    public array $results = [];

    /** @var array<string, string> The outputs of the process job. */
    public array $outputs = [];

    /** @var array<string, string> The log of each script that ran. */
    public array $logs = [];

    /** @var array<string, array{mode: string, contents: string}>|null What the PR step commits. */
    public ?array $published = null;

    /** @var array<string, mixed> The event that starts the workflow. */
    public array $event;

    private int $run = 0;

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
            '--method' => $method = $argv[++$i],
            default => $words[] = $argv[$i],
        };
    }
    $call = $words[0];
    file_put_contents($run['calls'], json_encode(['gh', $call, getenv('GH_TOKEN')])."\n", FILE_APPEND);
    if (count($words) !== 1 || ($run['ghFails'] !== '' && str_contains($call, $run['ghFails']))) {
        fwrite(STDERR, "gh: Server Error (HTTP 500)\n");
        exit(1);
    }
    if ($call === 'graphql') {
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
    } else {
        fwrite(STDERR, "gh: Not Found (HTTP 404)\n");
        exit(1);
    }
    PHP;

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
    foreach ($images as $path => $contents) {
        if (BaselineFile::load($root)->skips($path, $root.'/'.$path)) {
            continue;
        }
        file_put_contents($root.'/'.$path, $contents);
        if (is_file($root.'/'.BaselineFile::FILENAME)) {
            $baseline = BaselineFile::load($root, forUpdate: true);
            $baseline->record($path, $root.'/'.$path, 'optimize');
            $baseline->save($root);
        }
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
        $this->git(['init', '--quiet', '--bare', '--initial-branch=main', $root.'/remote.git'], $root);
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

    public function process(): self
    {
        $this->run++;
        $this->results = $this->outputs = $this->logs = [];
        $this->published = null;
        mkdir($this->directory(''), 0755, true);

        return $this->job('process', []);
    }

    public function publish(): self
    {
        $needs = [];
        if ((workflowJob(workflow('optimize-images.yml'), 'publish')['needs'] ?? null) === 'process') {
            foreach (array_keys(workflowJob(workflow('optimize-images.yml'))['outputs']) as $name) {
                $needs["needs.process.outputs.{$name}"] = $this->outputs[$name] ?? '';
            }
        }

        return $this->job('publish', $needs);
    }

    /** @param array<string, string> $context */
    private function job(string $name, array $context): self
    {
        $job = workflowJob(workflow('optimize-images.yml'), $name);
        $temp = $this->directory($name.'/temp');
        $workspace = $this->directory($name.'/workspace');
        mkdir($temp, 0755, true);
        mkdir($workspace);
        $context += $this->event + [
            'github.token' => $name.'-token',
            'secrets.GITHUB_TOKEN' => $name.'-token',
            'secrets.GLIMPSE_TOKEN' => 'personal-token',
            'inputs.quality' => '',
            'inputs.threshold' => '',
            'job.workflow_repository' => 'mathiasgrimm/glimpse-cli',
            'job.workflow_sha' => str_repeat('c', 40),
            'runner.temp' => $temp,
        ];
        $env = array_map(fn (string $value): string => resolveExpressions($value, $context), workflow('optimize-images.yml')['env'] ?? []);
        foreach ($env as $variable => $value) {
            $context["env.{$variable}"] = $value;
        }

        if (! $this->holds($job['if'] ?? 'success()', $context, ! in_array('failure', $this->results, true))) {
            $this->results[$name] = 'skipped';

            return $this;
        }
        $success = true;
        foreach ($job['steps'] as $step) {
            // Without a value, as on GitHub, when the step was skipped.
            preg_match_all('/steps\.(\w+)\.outputs\.\w+/', json_encode($step), $outputs, PREG_SET_ORDER);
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
                $this->action($id, $resolve($step['with'] ?? []), $workspace);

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
            ], JSON_THROW_ON_ERROR));
            $process = new Process(['bash', '--noprofile', '--norc', '-eo', 'pipefail', $temp.'/script.sh'], $workspace, $resolve($step['env'] ?? []) + $env + [
                'PATH' => $this->root.'/bin:'.getenv('PATH'),
                'RUNNER_TEMP' => $temp,
                'GITHUB_OUTPUT' => $temp.'/output',
                'GITHUB_REPOSITORY' => 'owner/repo',
                'GITHUB_REPOSITORY_OWNER' => 'owner',
                'FAKE_RUN' => $temp.'/fake.json',
                'GH_TOKEN' => false,
                'GLIMPSE_TOKEN' => false,
                'GIT_CONFIG_GLOBAL' => '/dev/null',
            ]);
            $success = $process->run() === 0 && $success;
            $this->logs[$id] = $process->getOutput().$process->getErrorOutput();
            foreach (file($temp.'/output', FILE_IGNORE_NEW_LINES) as $line) {
                [$output, $value] = explode('=', $line, 2);
                $context["steps.{$step['id']}.outputs.{$output}"] = $value;
            }
        }
        $this->results[$name] = $success ? 'success' : 'failure';
        foreach ($job['outputs'] ?? [] as $output => $value) {
            preg_match('/steps\S+/', $value, $match);
            $this->outputs[$output] = $context[$match[0]] ?? '';
        }

        return $this;
    }

    /**
     * Evaluate a condition. After its names have a value, an expression of
     * GitHub is also one of PHP.
     *
     * @param  array<string, mixed>  $context
     */
    private function holds(string $condition, array $context, bool $success): bool
    {
        $context += ['always()' => true, 'success()' => $success, 'failure()' => ! $success, 'cancelled()' => false];
        // Without a status function, GitHub adds success().
        if (! preg_match('/\b(always|success|failure|cancelled)\(\)/', $condition)) {
            $condition = "success() && ({$condition})";
        }
        $code = preg_replace_callback("/'[^']*'|\w+\(\)|[a-z_]+(\.\w+)+/", function (array $match) use ($context): string {
            if ($match[0][0] === "'") {
                return $match[0];
            }
            expect(array_keys($context))->toContain($match[0]);

            return var_export($context[$match[0]], true);
        }, $condition);

        return (bool) eval("return {$code};");
    }

    /** @param array<string, mixed> $with */
    private function action(string $id, array $with, string $workspace): void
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
        } else {
            expect($id)->toBe('shivammathur/setup-php');
        }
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
        $this->openPull('', ['body' => $with['body'], 'head' => ['ref' => $with['branch']], 'base' => ['ref' => $with['base']]]);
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

test('external actions are pinned to a commit with a version comment', function (string $yaml) {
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
            expect($line)->toMatch('/^[^@\s]+@[0-9a-f]{40} # v?\d+(\.\d+)*$/');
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
    ['skip-image.yml', "github.event_name == 'pull_request_review_comment' && github.event.comment.body == 'glimpse skip'", []],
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

test('the skip workflow runs one at a time per destination branch', function () {
    $workflow = workflow('skip-image.yml');

    expect($workflow['permissions'])->toBeMapping(['contents' => 'write', 'pull-requests' => 'write'])
        ->and(workflowJob($workflow))->not->toHaveKey('permissions')
        ->and(workflowJob($workflow)['concurrency'])->toBeMapping([
            'group' => 'glimpse-optimize-${{ github.event.pull_request.base.ref }}',
            'cancel-in-progress' => false,
        ]);
});

test('both workflows use the same group for a destination branch with every event', function (string $branch) {
    $optimize = workflow('optimize-images.yml')['concurrency']['group'];
    $skip = workflowJob(workflow('skip-image.yml'))['concurrency']['group'];

    expect(resolveExpressions($optimize, githubEvent('push', $branch)))->toBe('glimpse-optimize-'.$branch)
        ->and(resolveExpressions($optimize, githubEvent('pull_request_target', $branch)))->toBe('glimpse-optimize-'.$branch)
        ->and(resolveExpressions($skip, githubEvent('pull_request_review_comment', $branch)))->toBe('glimpse-optimize-'.$branch);
})->with(['main', 'release/1.x']);

test('only the publish job of the optimization workflow can write', function () {
    $workflow = workflow('optimize-images.yml');

    expect($workflow['permissions'])->toBe([])
        ->and(workflowJob($workflow, 'process')['permissions'])->toBeMapping(['contents' => 'read', 'pull-requests' => 'read'])
        ->and(workflowJob($workflow, 'publish')['permissions'])->toBeMapping(['contents' => 'write', 'pull-requests' => 'write']);
});

test('the optimization workflow gives tokens only to the steps that need them', function () {
    $tokens = [];
    foreach (workflow('optimize-images.yml')['jobs'] as $name => $job) {
        foreach ($job['steps'] as $step) {
            if (preg_match_all('/github\.token|secrets\.\w+/i', json_encode($step), $matches)) {
                $tokens[$name][workflowStepId($step)] = $matches[0];
            }
        }
        unset($job['steps']);
        expect(json_encode($job))->not->toMatch('/token|secrets/i');
    }

    expect($tokens)->toBe([
        'process' => [
            'Read the open optimization PR' => ['github.token'],
            'Check and optimize reported images' => ['secrets.GLIMPSE_TOKEN'],
        ],
        'publish' => [
            'Verify that the PR branch did not move' => ['github.token'],
            'peter-evans/create-pull-request' => ['secrets.GITHUB_TOKEN'],
        ],
    ]);
});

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
        'Verify that the PR branch did not move',
        'peter-evans/create-pull-request',
    ], [
        'actions/download-artifact' => "needs.process.outputs.changed == 'true'",
        'Verify and apply the images' => "needs.process.outputs.changed == 'true'",
        'Verify and apply the baseline' => "needs.process.outputs.changed == 'true'",
    ]],
    ['skip-image.yml', 'skip-image', [
        'actions/github-script',
        'actions/checkout',
        'Move the CLI out of the workspace',
        'actions/checkout',
        'shivammathur/setup-php',
        'Restore the image and commit its skip entry',
        'actions/github-script',
    ]],
]);

test('the reusable workflows set up PHP 8.5 without any tools', function (string $file) {
    expect(workflowStep(workflow($file), 'shivammathur/setup-php')['with'])
        ->toBeMapping(['php-version' => '8.5', 'tools' => 'none', 'coverage' => 'none']);
})->with(['optimize-images.yml', 'skip-image.yml']);

test('the reusable workflows download no CLI and only mention cpx in the PR body', function (string $file) {
    // People still run this command from the PR body on their own machines.
    $yaml = str_replace('`cpx mathiasgrimm/glimpse-cli skip path/to/image.png', '', file_get_contents(base_path('.github/workflows/'.$file)), $count);

    expect($count)->toBe($file === 'optimize-images.yml' ? 1 : 0);
    // One at a time: a negated toContain() passes as soon as one is absent.
    foreach (['cpx', 'composer', '--quality=85'] as $text) {
        expect(strtolower($yaml))->not->toContain($text);
    }
})->with(['optimize-images.yml', 'skip-image.yml']);

test('the reusable workflows fetch only the CLI, from their own commit and without keeping the token', function (string $file) {
    expect(workflowCheckouts($file)['cli'])->toBeMapping([
        'repository' => '${{ job.workflow_repository }}',
        'ref' => '${{ job.workflow_sha }}',
        'persist-credentials' => false,
        'path' => '.glimpse-workflow',
        'sparse-checkout' => 'builds/glimpse',
        'sparse-checkout-cone-mode' => false,
    ])->and(base_path('builds/glimpse'))->toBeFile();
})->with(['optimize-images.yml', 'skip-image.yml']);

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
})->with(['optimize-images.yml', 'skip-image.yml'])->with(['present' => true, 'missing' => false]);

test('the optimization workflow checks out the destination branch without keeping the token', function () {
    $checkout = [
        'ref' => 'refs/heads/${{ env.BASE }}',
        'persist-credentials' => false,
    ];

    expect(workflowCheckouts('optimize-images.yml')['caller'])->toBeMapping($checkout)
        ->and(workflowStep(workflow('optimize-images.yml'), 'actions/checkout', 'publish')['with'])
        ->toBeMapping($checkout + ['fetch-depth' => 100]);
});

test('the skip workflow checks out the validated commit with its history', function () {
    // The restore step pushes, so this checkout keeps its credentials.
    expect(workflowStep(workflow('skip-image.yml'), 'actions/github-script')['id'])->toBe('request')
        ->and(workflowCheckouts('skip-image.yml')['caller'])->toBeMapping([
            'ref' => '${{ steps.request.outputs.head }}',
            'fetch-depth' => 0,
        ]);
});

test('the optimization workflow inputs and token are optional', function () {
    $call = workflow('optimize-images.yml')['on']['workflow_call'];

    expect(array_keys($call['inputs']))->toEqualCanonicalizing(['quality', 'threshold']);
    foreach ($call['inputs'] as $input) {
        expect($input)->toMatchArray(['type' => 'string', 'required' => false, 'default' => '']);
    }
    expect($call['secrets']['GLIMPSE_TOKEN']['required'])->toBeFalse();
});

test('the optimization workflow publishes to its own branch against the destination branch', function () {
    expect(workflowStep(workflow('optimize-images.yml'), 'peter-evans/create-pull-request', 'publish')['with'])->toBeMapping([
        'token' => '${{ secrets.GITHUB_TOKEN }}',
        'base' => '${{ env.BASE }}',
        'branch' => 'automation/glimpse-${{ env.BASE }}',
        'title' => 'Optimize images',
        'commit-message' => 'Optimize images',
        'body' => <<<'MD'
            Optimize images reported by Glimpse, keeping their formats and filenames.

            To keep an original image, add an inline comment on that file: `glimpse skip`.
            Users with write access can do this. The workflow restores the original and updates this PR.
            Future checks skip that image until its contents change.

            Or run from the repository root on this PR's branch:
            `cpx mathiasgrimm/glimpse-cli skip path/to/image.png --from=${{ steps.original.outputs.sha }}`
            Then commit the image and `.glimpse-baseline.json` together.

            <!-- glimpse-source: ${{ steps.original.outputs.sha }} -->

            MD,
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

    $expected = ['check', '.', '--fix'];
    if ($threshold !== '') {
        $expected[] = '--threshold='.$threshold;
    }
    if ($quality !== '') {
        $expected[] = '--quality='.$quality;
    }

    expect($step['shell'])->toBe('bash')
        ->and($process->getExitCode())->toBe($status, $process->getErrorOutput())
        ->and(json_decode(file_get_contents($this->configHome.'/calls'), true))
        ->toBe(['arguments' => $expected, 'token' => 'personal-token'])
        ->and(file_exists(workspace().'/unsafe'))->toBeFalse();
})->with([0, 1, 2])->with([['', ''], ['', '0'], ['85', '25.5'], ['85; touch unsafe', '10']]);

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
        ->and($run->artifactFiles())->toEqualCanonicalizing([hash('sha256', 'images/photo.png'), 'baseline.json'])
        ->and(array_keys($run->published))->toBe(['.glimpse-baseline.json', 'images/photo.png'])
        ->and($run->published['images/photo.png'])->toBe(['mode' => '100644', 'contents' => Images::png()])
        ->and(json_decode($run->published['.glimpse-baseline.json']['contents'], true)['files'])
        ->toBe(json_decode(baselineOf(['images/done.png' => [Images::png(), 'optimize'], 'images/photo.png' => [Images::png(), 'optimize']]), true)['files'])
        ->and($run->pulls[0]['body'])->toContain("<!-- glimpse-source: {$main} -->", "--from={$main}`")
        // Each job uses its own token, and the CLI sees none of GitHub.
        ->and($run->calls('gh'))->toBe([['gh', 'graphql', 'process-token'], ['gh', 'graphql', 'publish-token']])
        ->and($run->calls('cli'))->toBe([['cli', ['check', '.', '--fix'], 'personal-token', false]]);
});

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
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix', '--skips-from='.$run->directory('process/temp').'/open-pr-baseline.json'])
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
        expect($file)->toMatch('/^([0-9a-f]{64}|baseline\.json)$/');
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
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix', '--skips-from='.$file])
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
        ->and($run->calls('cli')[0][1])->toBe(['check', '.', '--fix'])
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
    'size 70.0' => ['"size": 70,', '"size": 70.0,'],
    'size 7e1' => ['"size": 70,', '"size": 7e1,'],
    'an extra key at the top' => ['"files": {', '"extra": "text", "files": {'],
    'an extra key in an entry' => ['"size": 70,', '"size": 70, "extra": {"a": null},'],
    'another layout' => ['    ', ' '],
]);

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
    'a negative size' => ['/"size": 70/', '"size": -70', 'is not in the format of Glimpse.'],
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

test('the comment handler validates the writer PR source and image before checkout', function (string $scenario, ?string $error) {
    $script = workflowStep(workflow('skip-image.yml'), 'actions/github-script')['with']['script'];
    // The body the other workflow writes, so the two cannot drift apart.
    $body = resolveExpressions(
        workflowStep(workflow('optimize-images.yml'), 'peter-evans/create-pull-request', 'publish')['with']['body'],
        ['steps.original.outputs.sha' => str_repeat('b', 40)],
    );
    $harness = <<<'JS'
import assert from 'node:assert/strict';
const [, scenario, body] = process.argv;
const sha = 'a'.repeat(40);
const pr = { state: 'open', user: { login: 'github-actions[bot]' }, head: { sha, ref: 'automation/glimpse-main', repo: { full_name: 'owner/repo' } }, base: { ref: 'main' }, body };
const comment = { user: { login: 'writer' }, commit_id: sha, path: 'images/a space.png' };
let permission = 'write';
if (scenario === 'reader') permission = 'read';
if (scenario === 'closed') pr.state = 'closed';
if (scenario === 'fork') pr.head.repo.full_name = 'fork/repo';
if (scenario.startsWith('manual')) { pr.user.login = 'writer'; pr.head.ref = 'add-glimpse'; }
if (scenario === 'manual-reader') permission = 'read';
if (scenario === 'manual-source') pr.body = '';
if (scenario === 'manual-fork') pr.head.repo.full_name = 'fork/repo';
if (scenario === 'manual-stale') comment.commit_id = 'c'.repeat(40);
if (scenario === 'branch') pr.head.ref = 'feature';
if (scenario === 'stale') comment.commit_id = 'c'.repeat(40);
if (scenario === 'source') pr.body = '';
if (scenario === 'traversal') comment.path = '../photo.png';
if (scenario === 'absolute') comment.path = '/photo.png';
if (scenario === 'code') comment.path = '.github/workflows/test.yml';
if (scenario === 'newline') comment.path = 'images/a\n$(echo unsafe).png';
const context = { repo: { owner: 'owner', repo: 'repo' }, issue: { number: 7 }, payload: { comment } };
const respond = (expected, data) => async (actual) => {
    assert.deepEqual(actual, expected);
    return { data };
};
const github = { rest: {
    pulls: { get: respond({ owner: 'owner', repo: 'repo', pull_number: 7 }, pr) },
    repos: { getCollaboratorPermissionLevel: respond({ owner: 'owner', repo: 'repo', username: 'writer' }, { permission }) },
} };
const outputs = {};
const variables = {};
const core = { setOutput: (key, value) => outputs[key] = value, exportVariable: (key, value) => variables[key] = value };
JS;
    $process = new Process(['node', '--input-type=module', '-e', $harness."\nawait (async () => {\n".$script."\n})();\nprocess.stdout.write(JSON.stringify({ outputs, variables }));", $scenario, $body]);
    $process->run();

    expect($process->isSuccessful())->toBe($error === null, $process->getErrorOutput());
    if ($error === null) {
        $result = json_decode($process->getOutput(), true);
        expect($result['outputs'])->toBe(['head' => str_repeat('a', 40)])
            ->and($result['variables'])->toBeMapping([
                'GLIMPSE_SKIP_HEAD' => str_repeat('a', 40),
                'GLIMPSE_SKIP_BRANCH' => match ($scenario) {
                    'manual' => 'add-glimpse',
                    'branch' => 'feature',
                    default => 'automation/glimpse-main',
                },
                'GLIMPSE_SKIP_SOURCE' => str_repeat('b', 40),
                'GLIMPSE_SKIP_PATH' => $scenario === 'newline' ? "images/a\n$(echo unsafe).png" : 'images/a space.png',
            ]);
    } else {
        expect($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('Error: '.$error);
    }
})->with([
    ['valid', null],
    ['newline', null],
    ['manual', null],
    ['branch', null],
    ['reader', 'Only users with repository write access'],
    ['manual-reader', 'Only users with repository write access'],
    ['closed', 'This command only works on open PRs in this repository.'],
    ['fork', 'This command only works on open PRs in this repository.'],
    ['manual-fork', 'This command only works on open PRs in this repository.'],
    ['stale', 'The PR changed since this comment.'],
    ['manual-stale', 'The PR changed since this comment.'],
    ['source', 'This PR has no recorded original commit.'],
    ['manual-source', 'This PR has no recorded original commit.'],
    ['traversal', 'The comment must refer to an image inside the repository.'],
    ['absolute', 'The comment must refer to an image inside the repository.'],
    ['code', 'The comment must refer to an image inside the repository.'],
]);

test('the restore step commits only the selected image and baseline and refuses a changed remote head', function (bool $stale, string $branch) {
    chdirWorkspace();
    $git = function (array $arguments): string {
        $process = new Process(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', ...$arguments], workspace());
        $process->mustRun();

        return trim($process->getOutput());
    };
    $remote = $this->configHome.'/remote.git';
    $git(['init', '--bare', $remote]);
    $git(['init', '-b', $branch]);
    $name = "images/a space\n\$(echo unsafe).png";
    mkdir(workspace().'/images');
    file_put_contents(workspace().'/'.$name, Images::png());
    $git(['add', '--', $name]);
    $git(['commit', '-qm', 'Original']);
    $source = $git(['rev-parse', 'HEAD']);
    file_put_contents(workspace().'/'.$name, Images::jpg());
    $git(['add', '--', $name]);
    $git(['commit', '-qm', 'Optimized']);
    $head = $git(['rev-parse', 'HEAD']);
    $git(['remote', 'add', 'origin', $remote]);
    $git(['push', '-u', 'origin', 'HEAD']);
    if ($stale) {
        file_put_contents(workspace().'/new.txt', 'A newer edit');
        $git(['add', 'new.txt']);
        $git(['commit', '-qm', 'Newer edit']);
        $git(['push', 'origin', 'HEAD']);
    }
    $remoteHead = $git(['--git-dir='.$remote, 'rev-parse', 'refs/heads/'.$branch]);
    $git(['checkout', '--detach', $head]);
    file_put_contents(workspace().'/unrelated.txt', 'Do not commit');

    $step = workflowStep(workflow('skip-image.yml'), 'Restore the image and commit its skip entry');
    $process = new Process(['bash', '-eo', 'pipefail', '-c', $step['run']], workspace(), runnerWithCli(base_path('glimpse')) + [
        'GLIMPSE_SKIP_SOURCE' => $source,
        'GLIMPSE_SKIP_HEAD' => $head,
        'GLIMPSE_SKIP_BRANCH' => $branch,
        'GLIMPSE_SKIP_PATH' => $name,
    ]);
    $process->run();

    expect($step['shell'])->toBe('bash')
        ->and($process->isSuccessful())->toBe(! $stale, $process->getErrorOutput())
        ->and(file_get_contents(workspace().'/'.$name))->toBe(Images::png())
        ->and($git(['diff-tree', '--no-commit-id', '--name-only', '-r', '-z', 'HEAD']))
        ->toBe('.glimpse-baseline.json'."\0".$name)
        ->and(file_exists(workspace().'/unsafe'))->toBeFalse();
    $updatedHead = $git(['--git-dir='.$remote, 'rev-parse', 'refs/heads/'.$branch]);
    expect($updatedHead)->toBe($stale ? $remoteHead : $git(['rev-parse', 'HEAD']));
})->with([[false, 'automation/glimpse-main'], [false, 'add-glimpse'], [true, 'add-glimpse']]);

test('the skip workflow replies to the comment that asked for it', function () {
    $steps = workflowJob(workflow('skip-image.yml'))['steps'];
    $script = end($steps)['with']['script'];
    $harness = <<<'JS'
const context = { repo: { owner: 'owner', repo: 'repo' }, issue: { number: 7 }, payload: { comment: { id: 42 } } };
const github = { rest: { pulls: { createReplyForReviewComment: async (reply) => process.stdout.write(JSON.stringify(reply)) } } };
JS;
    $process = new Process(['node', '--input-type=module', '-e', $harness."\nawait (async () => {\n".$script."\n})();"]);
    $process->mustRun();

    expect(json_decode($process->getOutput(), true))
        ->toMatchArray(['owner' => 'owner', 'repo' => 'repo', 'pull_number' => 7, 'comment_id' => 42]);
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

test('this repository uses the workflow that init writes', function () {
    expect(rtrim(file_get_contents(base_path(InitCommand::WORKFLOW_PATH))))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
});

test('the init template calls the published reusable workflows without embedding their steps', function () {
    preg_match_all('~uses: mathiasgrimm/glimpse-cli/(\.github/workflows/[^@]+)@([^\s]+)~', InitCommand::OPTIMIZE_TEMPLATE, $matches, PREG_SET_ORDER);
    expect($matches)->toHaveCount(2);
    foreach ($matches as $match) {
        expect(file_get_contents(base_path($match[1])))->toContain('workflow_call:')
            ->and($match[2])->toBe('v1');
    }
    expect(InitCommand::OPTIMIZE_TEMPLATE)->not->toContain('runs-on:', 'steps:', 'script:', 'run:');
});
