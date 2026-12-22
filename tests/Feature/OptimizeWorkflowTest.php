<?php

use MathiasGrimm\GlimpseCli\Commands\InitCommand;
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
 * The only job of a workflow. A second job would escape the assertions
 * below, so it fails here.
 *
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function workflowJob(array $workflow): array
{
    expect($workflow['jobs'])->toHaveCount(1);

    return array_values($workflow['jobs'])[0];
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
function workflowSteps(array $workflow, string $id): array
{
    $steps = array_filter(workflowJob($workflow)['steps'], fn (array $step): bool => workflowStepId($step) === $id);

    return array_values($steps) ?: throw new RuntimeException("The workflow has no step [{$id}].");
}

/**
 * The first step of a workflow's job with the given action or name.
 *
 * @param  array<string, mixed>  $workflow
 * @return array<string, mixed>
 */
function workflowStep(array $workflow, string $id): array
{
    return workflowSteps($workflow, $id)[0];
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
 * step runs. An expression the test does not know is an error.
 *
 * @param  array<string, string>  $context
 */
function resolveExpressions(string $value, array $context): string
{
    return (string) preg_replace_callback(
        '/\$\{\{ *(.+?) *\}\}/',
        fn (array $match): string => $context[$match[1]] ?? throw new RuntimeException("Unexpected expression [{$match[1]}]."),
        $value,
    );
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

test('the reusable workflows only run for their event, one at a time per destination branch', function (string $file, string $condition) {
    $workflow = workflow($file);
    $job = workflowJob($workflow);

    expect(array_keys($workflow['on']))->toBe(['workflow_call'])
        ->and($workflow['permissions'])->toBeMapping(['contents' => 'write', 'pull-requests' => 'write'])
        ->and($job)->not->toHaveKey('permissions')
        ->and($job)->not->toHaveKey('env')
        ->and($job['if'])->toBe($condition)
        ->and($job['concurrency'])->toBeMapping([
            'group' => 'glimpse-optimize-${{ github.event.pull_request.base.ref }}',
            'cancel-in-progress' => false,
        ]);
})->with([
    ['optimize-images.yml', "github.event_name == 'pull_request_target' && github.event.pull_request.merged == true"],
    ['skip-image.yml', "github.event_name == 'pull_request_review_comment' && github.event.comment.body == 'glimpse skip'"],
]);

test('the reusable workflows run their steps in a safe order and never past a failure', function (string $file, array $order) {
    $workflow = workflow($file);
    $job = workflowJob($workflow);
    $steps = $job['steps'];

    // The tests run every script from the workspace, so the job must too.
    expect(array_map(workflowStepId(...), $steps))->toBe($order)
        ->and($workflow)->not->toHaveKey('defaults')
        ->and($job)->not->toHaveKey('defaults');

    foreach ($steps as $step) {
        // Values reach scripts through the environment, never as source code.
        expect($step)->not->toHaveKey('if')
            ->and($step)->not->toHaveKey('continue-on-error')
            ->and($step)->not->toHaveKey('working-directory')
            ->and(($step['run'] ?? '').($step['with']['script'] ?? ''))->not->toContain('${{');
    }
})->with([
    ['optimize-images.yml', [
        'shivammathur/setup-php',
        'actions/checkout',
        'Move the CLI out of the workspace',
        'actions/checkout',
        'Remember the original commit',
        'Check and optimize reported images',
        'peter-evans/create-pull-request',
    ]],
    ['skip-image.yml', [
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
    foreach (['cpx', 'composer', 'jq ', '--quality=85'] as $text) {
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
    expect(workflowCheckouts('optimize-images.yml')['caller'])->toBeMapping([
        'ref' => 'refs/heads/${{ github.event.pull_request.base.ref }}',
        'persist-credentials' => false,
    ]);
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

test('the optimization workflow records the commit it started from', function () {
    chdirWorkspace();
    $step = workflowStep(workflow('optimize-images.yml'), 'Remember the original commit');
    (new Process(['git', 'init', '-q'], workspace()))->mustRun();
    (new Process(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-q', '--allow-empty', '-m', 'Original'], workspace()))->mustRun();
    $head = (new Process(['git', 'rev-parse', 'HEAD'], workspace()))->mustRun()->getOutput();

    (new Process(['bash', '-e', '-c', $step['run']], workspace(), ['GITHUB_OUTPUT' => $this->configHome.'/output']))->mustRun();

    // Without a shell of its own, the step runs in bash on the Linux runner.
    expect($step)->not->toHaveKey('shell')
        ->and($step['id'])->toBe('original')
        ->and(file_get_contents($this->configHome.'/output'))->toBe('sha='.$head);
});

test('the optimization workflow publishes to its own branch against the destination branch', function () {
    expect(workflowStep(workflow('optimize-images.yml'), 'peter-evans/create-pull-request')['with'])->toMatchArray([
        'token' => '${{ secrets.GITHUB_TOKEN }}',
        'base' => '${{ github.event.pull_request.base.ref }}',
        'branch' => 'automation/glimpse-${{ github.event.pull_request.base.ref }}',
        'delete-branch' => true,
    ]);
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
        workflowStep(workflow('optimize-images.yml'), 'peter-evans/create-pull-request')['with']['body'],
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

test('the init template calls the published reusable workflows without embedding their steps', function () {
    preg_match_all('~uses: mathiasgrimm/glimpse-cli/(\.github/workflows/[^@]+)@([^\s]+)~', InitCommand::OPTIMIZE_TEMPLATE, $matches, PREG_SET_ORDER);
    expect($matches)->toHaveCount(2);
    foreach ($matches as $match) {
        expect(file_get_contents(base_path($match[1])))->toContain('workflow_call:')
            ->and($match[2])->toBe('v1');
    }
    expect(InitCommand::OPTIMIZE_TEMPLATE)->not->toContain('runs-on:', 'steps:', 'script:', 'run:');
});
