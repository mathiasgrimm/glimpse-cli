<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use MathiasGrimm\GlimpseCli\Commands\InitCommand;
use MathiasGrimm\GlimpseCli\Support\BaselineFile;
use MathiasGrimm\GlimpseCli\Support\IgnoreFile;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

// Raw Artisan::call('init') runs must pass --no-interaction. Interactivity
// follows the suite's stdin, so on a TTY the seed and workflow confirms
// would block waiting for an answer, with the prompt invisible inside the
// captured output. Tests that answer a prompt use $this->artisan() with
// expectsConfirmation() instead.

const INIT_SEED_QUESTION = 'Accept current images unchanged? Check and automatic optimization will skip them until they change (runs analyze . --update-baseline).';

const INIT_WORKFLOW_QUESTION = 'Which GitHub Actions workflow would you like?';

const INIT_WORKFLOW_CHOICES = ['Check and optimize', 'Check only', 'No workflow'];

const INIT_DEPENDABOT_QUESTION = 'Create .github/dependabot.yml?';

const INIT_EMPTY_BASELINE_WARNING = 'The baseline is empty. After the next push to main, automatic optimization will process all images reported by check and open a PR.';

function ignorePath(): string
{
    return workspace().'/'.IgnoreFile::FILENAME;
}

const INIT_ASSUMED_BRANCH = 'Git has no record of the default branch of origin, so the workflow lists main. Change it there if yours has another name.';

const INIT_GIT_NOT_STARTED = 'Git could not be started, so the default branch could not be determined. The workflow lists main. Change it there if yours has another name.';

const INIT_REFUSED_BRANCH = 'The name of the default branch starts or ends with a space character. The workflow will refuse it. Rename the branch.';

function workflowPath(): string
{
    return workspace().'/'.InitCommand::WORKFLOW_PATH;
}

function dependabotPath(): string
{
    return workspace().'/'.InitCommand::DEPENDABOT_PATH;
}

/**
 * Plant an existing workflow file with recognizable non-template content
 * in the directory (the test workspace by default).
 */
function writeWorkflow(string $content = "custom: workflow\n", ?string $directory = null): string
{
    $path = ($directory ?? workspace()).'/'.InitCommand::WORKFLOW_PATH;

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, $content);

    return $content;
}

/**
 * Make the test workspace a clone of a repository with this default branch.
 */
function cloneWorkspace(string $defaultBranch): void
{
    $origin = test()->configHome.'/origin';
    $git = ['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com'];
    foreach ([
        ['init', '--quiet', '--initial-branch='.$defaultBranch, $origin],
        ['-C', $origin, 'commit', '--quiet', '--allow-empty', '--message=A commit'],
        ['clone', '--quiet', $origin, workspace()],
    ] as $arguments) {
        (new Process([...$git, ...$arguments], test()->configHome, ['GIT_CONFIG_GLOBAL' => '/dev/null']))->mustRun();
    }
}

test('scaffolds the starter ignore file and an empty baseline with zero prerequisites', function () {
    chdirWorkspace();
    Http::fake();

    expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('Created '.IgnoreFile::FILENAME.'.')
        ->and($output)->toContain('Created '.BaselineFile::FILENAME.' (empty).');

    $ignore = (string) file_get_contents(ignorePath());

    expect($ignore)->toContain('vendor/')
        ->and($ignore)->toContain('node_modules/')
        ->and($ignore)->toContain('storage/')
        ->and($ignore)->toContain('apple-touch-icon*.png');

    $baseline = json_decode((string) file_get_contents(baselinePath()), true);

    expect($baseline['_readme'])->toBe(BaselineFile::README)
        ->and($baseline['files'])->toBe([]);

    Http::assertNothingSent();
});

test('confirming the prompt seeds the baseline through analyze', function () {
    chdirWorkspace();
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    $this->artisan('init')
        ->expectsConfirmation(INIT_SEED_QUESTION, 'yes')
        ->assertExitCode(0);

    expect(baselineFiles())->toBe(['photo.png' => baselineEntry(workspace().'/photo.png')]);

    Http::assertSentCount(1);
});

test('declining the prompt writes an empty baseline without touching the API', function () {
    chdirWorkspace();
    createImage('photo.png');
    Http::fake();

    $this->artisan('init')
        ->expectsConfirmation(INIT_SEED_QUESTION)
        ->assertExitCode(0);

    expect(baselineFiles())->toBe([]);

    Http::assertNothingSent();
});

test('--update-baseline seeds without prompting', function () {
    chdirWorkspace();
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    expect(Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]))->toBe(0)
        ->and(baselineFiles())->toBe(['photo.png' => baselineEntry(workspace().'/photo.png')]);
});

test('the ignore file is written before the seed scan, so the template already applies', function () {
    chdirWorkspace();
    createImage('vendor/lib/pic.png');
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    expect(Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]))->toBe(0)
        ->and(baselineFiles())->toBe(['photo.png' => baselineEntry(workspace().'/photo.png')]);

    Http::assertSentCount(1);
});

test('re-running on a configured project keeps both files and exits 0', function () {
    chdirWorkspace();
    Http::fake();
    Artisan::call('init', ['--no-interaction' => true]);

    $ignoreBefore = (string) file_get_contents(ignorePath());
    $baselineBefore = (string) file_get_contents(baselinePath());

    $this->artisan('init')
        ->expectsOutputToContain(IgnoreFile::FILENAME.' already exists, kept (use --force to recreate it from the starter template).')
        ->expectsOutputToContain(BaselineFile::FILENAME.' already exists, kept.')
        ->assertExitCode(0);

    expect((string) file_get_contents(ignorePath()))->toBe($ignoreBefore)
        ->and((string) file_get_contents(baselinePath()))->toBe($baselineBefore);

    Http::assertNothingSent();
});

test('creates only the missing file when the other already exists', function () {
    chdirWorkspace();
    Http::fake();
    file_put_contents(ignorePath(), "custom-pattern/\n");

    expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
        ->and((string) file_get_contents(ignorePath()))->toBe("custom-pattern/\n")
        ->and(baselineFiles())->toBe([]);

    Http::assertNothingSent();
});

test('--force recreates the ignore file from the template and leaves a populated baseline untouched', function () {
    chdirWorkspace();
    Http::fake();
    file_put_contents(ignorePath(), "hand-edited/\n");
    $entry = baselineEntry(createImage('photo.png'));
    writeBaseline(['photo.png' => $entry]);

    expect(Artisan::call('init', ['--force' => true, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('Recreated '.IgnoreFile::FILENAME.' from the starter template.');

    $ignore = (string) file_get_contents(ignorePath());

    expect($ignore)->toContain('vendor/')
        ->and($ignore)->not->toContain('hand-edited/')
        ->and(baselineFiles())->toBe(['photo.png' => $entry]);

    Http::assertNothingSent();
});

test('--update-baseline refreshes an existing baseline through analyze without prompting', function () {
    chdirWorkspace();
    $path = createImage('photo.png');
    $stale = baselineEntry($path);
    $stale['xxh128'] = 'stale';
    writeBaseline(['photo.png' => $stale, 'gone.png' => ['size' => 1, 'xxh128' => 'x', 'via' => 'analyze']]);
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    $this->artisan('init', ['--update-baseline' => true])
        ->assertExitCode(0);

    expect(baselineFiles())->toBe(['photo.png' => baselineEntry($path)]);
});

test('a failed seed still scaffolds an empty baseline and exits 1 with a retry hint', function () {
    chdirWorkspace();
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);

    expect(Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]))->toBe(1);

    $output = Artisan::output();

    expect($output)->toContain('The scan failed; wrote an empty '.BaselineFile::FILENAME.' instead. After fixing the problem, run: glimpse analyze . --update-baseline')
        ->and(is_file(ignorePath()))->toBeTrue()
        ->and(baselineFiles())->toBe([]);
});

test('a partially failed seed passes analyze exit 0 through and drops the seed hint', function () {
    chdirWorkspace();
    createImage('photo.png');
    createImage('broken.png', 'not an image');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    expect(Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]))->toBe(0);

    $output = Artisan::output();

    expect($output)->toContain('skipped: Unrecognized image format.')
        ->and($output)->not->toContain('To accept current images unchanged and skip them until they change')
        ->and(baselineFiles())->toBe(['photo.png' => baselineEntry(workspace().'/photo.png')]);
});

test('the seed-hint state does not leak between runs in the same process', function () {
    chdirWorkspace();
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]);
    Artisan::output();

    chdirWorkspace(workspace().'/fresh');

    expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('To accept current images unchanged and skip them until they change');
});

test('next steps include the seed hint on a scaffold-only run', function () {
    chdirWorkspace();
    Http::fake();

    Artisan::call('init', ['--no-interaction' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Next steps:')
        ->and($output)->toContain('To accept current images unchanged and skip them until they change: glimpse analyze . --update-baseline')
        ->and($output)->toContain('Commit '.IgnoreFile::FILENAME.' and '.BaselineFile::FILENAME.'.')
        ->and($output)->toContain('glimpse check .');
});

test('next steps drop the seed hint when the baseline was seeded', function () {
    chdirWorkspace();
    createImage('photo.png');
    putenv('GLIMPSE_TOKEN=test-token');
    Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

    Artisan::call('init', ['--update-baseline' => true, '--no-interaction' => true]);
    $output = Artisan::output();

    expect($output)->toContain('Next steps:')
        ->and($output)->not->toContain('To accept current images unchanged and skip them until they change');
});

describe('workflow scaffolding', function () {
    test('a git repository is offered the workflow, and confirming scaffolds it', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        Http::fake();

        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'Check and optimize', INIT_WORKFLOW_CHOICES)
            ->expectsConfirmation(INIT_DEPENDABOT_QUESTION)
            ->expectsOutputToContain('Created '.InitCommand::WORKFLOW_PATH.'.')
            ->assertExitCode(0);

        expect((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);

        Http::assertNothingSent();
    });

    test('declining the workflow prompt writes nothing and keeps the generic CI hint', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        Http::fake();

        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'No workflow', INIT_WORKFLOW_CHOICES)
            ->expectsOutputToContain('Gate new images in CI: glimpse check .')
            ->assertExitCode(0);

        expect(is_file(workflowPath()))->toBeFalse();
    });

    test('outside a git repository there is no workflow prompt and no file', function () {
        chdirWorkspace();
        Http::fake();

        // Only the seed confirmation is expected; an unexpected workflow
        // confirm would fail this interactive run.
        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->assertExitCode(0);

        expect(is_file(workflowPath()))->toBeFalse();
    });

    test('a worktree-style .git file also triggers the offer', function () {
        chdirWorkspace();
        file_put_contents(workspace().'/.git', "gitdir: ../elsewhere\n");
        Http::fake();

        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'Check and optimize', INIT_WORKFLOW_CHOICES)
            ->expectsConfirmation(INIT_DEPENDABOT_QUESTION)
            ->assertExitCode(0);

        expect((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    });

    test('non-interactive runs fall through to the default and never write the workflow', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        Http::fake();

        expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
            ->and(is_file(workflowPath()))->toBeFalse()
            ->and(Artisan::output())->toContain('Gate new images in CI: glimpse check .');
    });

    test('--workflow scaffolds without prompting and without a git repository', function () {
        chdirWorkspace();
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0);

        $output = Artisan::output();

        expect($output)->toContain('Created '.InitCommand::WORKFLOW_PATH.'.')
            ->and($output)->toContain('Optional: set the GLIMPSE_TOKEN secret for higher rate limits: gh secret set GLIMPSE_TOKEN')
            ->and($output)->toContain('Commit '.IgnoreFile::FILENAME.', '.BaselineFile::FILENAME.', and '.InitCommand::WORKFLOW_PATH.'.')
            ->and($output)->not->toContain('Gate new images in CI')
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    });

    test('an existing workflow is kept byte for byte, without a prompt', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        $content = writeWorkflow();
        Http::fake();

        // No workflow confirmation is registered: the existing file must
        // short-circuit the prompt even in a git repository.
        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsOutputToContain(InitCommand::WORKFLOW_PATH.' already exists, kept (use --workflow-mode=check or --workflow-mode=optimize with --force to replace it).')
            ->expectsOutputToContain('Review '.InitCommand::WORKFLOW_PATH.'; GLIMPSE_TOKEN is optional in both workflow modes.')
            ->assertExitCode(0);

        expect((string) file_get_contents(workflowPath()))->toBe($content);
    });

    test('--workflow keeps an existing file unless --force is added', function () {
        chdirWorkspace();
        $content = writeWorkflow();
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('already exists, kept (use --workflow-mode=check or --workflow-mode=optimize with --force to replace it).')
            ->and((string) file_get_contents(workflowPath()))->toBe($content);
    });

    test('--workflow --force recreates an existing workflow from the template', function () {
        chdirWorkspace();
        writeWorkflow();
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--force' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('Recreated '.InitCommand::WORKFLOW_PATH.' from the starter template.')
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    });

    test('--force alone never touches an existing workflow', function () {
        chdirWorkspace();
        $content = writeWorkflow();
        Http::fake();

        expect(Artisan::call('init', ['--force' => true, '--no-interaction' => true]))->toBe(0)
            ->and((string) file_get_contents(workflowPath()))->toBe($content);
    });

    test('a failed baseline seed still scaffolds the workflow and exits 1', function () {
        chdirWorkspace();
        createImage('photo.png');
        putenv('GLIMPSE_TOKEN=test-token');
        Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        expect(Artisan::call('init', ['--update-baseline' => true, '--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    });

    test('a .github regular file fails the run cleanly', function () {
        chdirWorkspace();
        file_put_contents(workspace().'/.github', 'not a directory');
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('Could not create the directory')
            ->and(is_file(workflowPath()))->toBeFalse();
    });

    test('a symlinked workflow is refused and its target preserved', function () {
        chdirWorkspace();
        mkdir(dirname(workflowPath()), 0755, true);
        file_put_contents(workspace().'/target.yml', "original\n");
        symlink(workspace().'/target.yml', workflowPath());
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--force' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('is a symbolic link')
            ->and((string) file_get_contents(workspace().'/target.yml'))->toBe("original\n");
    });

    test('the workflow state does not leak between runs in the same process', function () {
        chdirWorkspace();
        Http::fake();

        Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]);
        Artisan::output();

        // The written state must not leak into a project whose workflow
        // already exists, and the kept state set here must not leak out.
        $kept = workspace().'/kept';
        writeWorkflow(directory: $kept);
        chdirWorkspace($kept);

        Artisan::call('init', ['--no-interaction' => true]);
        $output = Artisan::output();

        expect($output)->toContain('Review '.InitCommand::WORKFLOW_PATH)
            ->and($output)->not->toContain('set the GLIMPSE_TOKEN secret for higher rate limits');

        chdirWorkspace(workspace().'/fresh');

        Artisan::call('init', ['--no-interaction' => true]);
        $output = Artisan::output();

        expect($output)->toContain('Gate new images in CI')
            ->and($output)->not->toContain('gh secret set');
    });

    test('--workflow suppresses only the workflow prompt, the seed prompt still appears', function () {
        chdirWorkspace();
        createImage('photo.png');
        putenv('GLIMPSE_TOKEN=test-token');
        Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

        $this->artisan('init', ['--workflow' => true])
            ->expectsConfirmation(INIT_SEED_QUESTION, 'yes')
            ->expectsConfirmation(INIT_DEPENDABOT_QUESTION)
            ->assertExitCode(0);

        expect((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE)
            ->and(baselineFiles())->toBe(['photo.png' => baselineEntry(workspace().'/photo.png')]);
    });

    test('--force alone still only offers a missing workflow, it does not select it', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        Http::fake();

        $this->artisan('init', ['--force' => true])
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'No workflow', INIT_WORKFLOW_CHOICES)
            ->assertExitCode(0);

        expect(is_file(workflowPath()))->toBeFalse();
    });

    test('a .github/workflows regular file fails the run cleanly', function () {
        chdirWorkspace();
        mkdir(workspace().'/.github');
        file_put_contents(workspace().'/.github/workflows', 'not a directory');
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('Could not create the directory')
            ->and((string) file_get_contents(workspace().'/.github/workflows'))->toBe('not a directory');
    });

    test('a symlinked workflows directory is refused, nothing lands at its target', function () {
        chdirWorkspace();
        mkdir(workspace().'/.github');
        mkdir(workspace().'/elsewhere');
        symlink(workspace().'/elsewhere', workspace().'/.github/workflows');
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('is a symbolic link')
            ->and(glob(workspace().'/elsewhere/*'))->toBe([]);
    });

    test('piped answers reach the prompts in order', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');

        // A real subprocess with real stdin: "no" answers the seed
        // question (so no API call is attempted), "0" chooses automatic optimization.
        $process = new Process([PHP_BINARY, base_path('glimpse'), 'init'], workspace());
        $process->setInput("no\n0\n");
        $process->run();

        expect($process->getExitCode())->toBe(0)
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE)
            ->and(baselineFiles())->toBe([]);
    });

});

describe('the branch of the optimize workflow', function () {
    beforeEach(function () {
        mkdir($this->configHome);
        Http::fake();
    });

    test('is the default branch of origin', function (string $branch, string $list, ?string $pattern = null) {
        cloneWorkspace($branch);
        chdirWorkspace();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0);

        $output = Artisan::output();
        $workflow = (string) file_get_contents(workflowPath());

        expect($workflow)->toBe(str_replace('[main]', $list, InitCommand::OPTIMIZE_TEMPLATE))
            ->and(Yaml::parse($workflow)['on']['push'])->toBe(['branches' => [$pattern ?? $branch]])
            ->and($output)->toContain("After the next push to {$branch}, automatic optimization")
            ->and($output)->toContain("The workflow runs on pushes to {$branch}. To optimize other branches too, add them to branches in ".InitCommand::WORKFLOW_PATH.'. Each listed branch needs this file.')
            ->and($output)->not->toContain(INIT_ASSUMED_BRANCH);
        Http::assertNothingSent();
    })->with([
        ['main', '[main]'],
        ['trunk', '[trunk]'],
        ['release/v1.x_y-z', '[release/v1.x_y-z]'],
        // Not text in YAML without quotes.
        ['2026', "['2026']"],
        ['1.0', "['1.0']"],
        ['1e3', "['1e3']"],
        ['true', "['true']"],
        ['false', "['false']"],
        ['yes', "['yes']"],
        ['no', "['no']"],
        ['off', "['off']"],
        ['y', "['y']"],
        ['N', "['N']"],
        ['Null', "['Null']"],
        ['on', "['on']"],
        // Not one item, or not an item at all, without quotes.
        ['a,b', "['a,b']"],
        ['a]b', "['a]b']"],
        ['{a}', "['{a}']"],
        ['a{b}', "['a{b}']"],
        ['#1', "['#1']"],
        ['&a', "['&a']"],
        ['%a', "['%a']"],
        ['@a', "['@a']"],
        ['"a"', "['\"a\"']"],
        ["it's", "['it''s']"],
        ['ação', "['ação']"],
        // Not console formatting either.
        ['release<info>v2</info>', "['release<info>v2</info>']"],
        // GitHub reads these characters as patterns without a backslash.
        ['c++', "['c\\+\\+']", 'c\\+\\+'],
        ['!a', "['\\!a']", '\\!a'],
        ['a!b', "['a\\!b']", 'a\\!b'],
    ]);

    test('is also used when --force replaces an older workflow', function () {
        cloneWorkspace('trunk');
        chdirWorkspace();
        writeWorkflow();

        expect(Artisan::call('init', ['--workflow' => true, '--force' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('The workflow runs on pushes to trunk.')
            ->and((string) file_get_contents(workflowPath()))->toBe(str_replace('[main]', '[trunk]', InitCommand::OPTIMIZE_TEMPLATE));
    });

    test('is main when Git does not know the default branch of origin', function (Closure $arrange) {
        cloneWorkspace('trunk');
        chdirWorkspace();
        $arrange(fn (string ...$arguments) => (new Process(['git', ...$arguments], workspace()))->mustRun());

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and($output = Artisan::output())->toContain('The workflow runs on pushes to main.', INIT_ASSUMED_BRANCH)
            ->and($output)->not->toContain(INIT_GIT_NOT_STARTED)
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    })->with([
        'no record of it' => [fn (Closure $git) => $git('remote', 'set-head', 'origin', '--delete')],
        'no origin' => [fn (Closure $git) => $git('remote', 'remove', 'origin')],
        'another remote' => [fn (Closure $git) => $git('remote', 'rename', 'origin', 'upstream')],
    ]);

    test('is main when Git cannot run', function (array $options, array $env) {
        cloneWorkspace('trunk');
        // With a fixed version, as in the PHAR: the source asks Git for it.
        $script = <<<'PHP'
        [, $root] = $argv;
        require $root.'/vendor/autoload.php';
        $app = require $root.'/bootstrap/app.php';
        $app->afterBootstrapping(LaravelZero\Framework\Bootstrap\CoreBindings::class, fn () => $app->bind('git.version', fn () => 'test'));
        exit($app->make(Illuminate\Contracts\Console\Kernel::class)->handle(
            new Symfony\Component\Console\Input\ArgvInput(['glimpse', 'init', '--workflow', '--no-interaction']),
            new Symfony\Component\Console\Output\ConsoleOutput,
        ));
        PHP;
        $process = new Process([PHP_BINARY, ...$options, '-r', $script, base_path()], workspace(), $env);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
            ->and($process->getOutput())->toContain('The workflow runs on pushes to main.', INIT_GIT_NOT_STARTED)
            ->and($process->getOutput())->not->toContain(INIT_ASSUMED_BRANCH)
            ->and($process->getErrorOutput())->toBe('')
            ->and((string) file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
    })->with([
        'not installed' => [[], ['PATH' => '/nowhere']],
        'PHP may not start it' => [['-d', 'disable_functions=proc_open'], []],
    ]);

    test('is announced as refused exactly when the workflow refuses it', function (string $branch) {
        cloneWorkspace($branch);
        chdirWorkspace();

        // The comparison that optimize-images.yml makes.
        $node = new Process(['node', '-e', 'process.exit(process.env.BASE === process.env.BASE.trim() ? 0 : 1)'], env: ['BASE' => $branch]);
        $refused = $node->run() !== 0;

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and(str_contains(Artisan::output(), INIT_REFUSED_BRANCH))->toBe($refused);
    })->with(function () {
        // Space characters for JavaScript, and three that only look like it.
        foreach ([0xA0, 0x1680, ...range(0x2000, 0x200A), 0x2028, 0x2029, 0x202F, 0x205F, 0x3000, 0xFEFF, 0x85, 0x180E, 0x200B] as $code) {
            yield sprintf('U+%04X at the end', $code) => ['trunk'.mb_chr($code)];
        }
        yield 'at the start' => ["\u{A0}trunk"];
        yield 'in the middle' => ["tr\u{A0}unk"];
        yield 'none' => ['trunk'];
    });

    test('is not called refused by the check-only workflow', function () {
        cloneWorkspace("trunk\u{A0}");
        chdirWorkspace();

        expect(Artisan::call('init', ['--workflow-mode' => 'check', '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->not->toContain(INIT_REFUSED_BRANCH);
    });

    test('is named in the prompt, and the check-only workflow stays as it is', function (string $branch) {
        cloneWorkspace($branch);
        chdirWorkspace();

        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsOutputToContain("Check and optimize: after a push to {$branch}, open an optimization PR.")
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'Check only', INIT_WORKFLOW_CHOICES)
            ->expectsConfirmation(INIT_DEPENDABOT_QUESTION)
            ->doesntExpectOutputToContain('The workflow runs on pushes to')
            ->assertExitCode(0);

        expect((string) file_get_contents(workflowPath()))->toBe(InitCommand::WORKFLOW_TEMPLATE);
    })->with(['trunk', 'release<info>v2</info>']);
});

describe('dependabot', function () {
    beforeEach(function () {
        Http::fake();
    });

    // Exactly the documented file, so that both pins move in one PR.
    $template = <<<'YAML'
        version: 2
        updates:
          - package-ecosystem: github-actions
            directory: /
            schedule:
              interval: weekly
            groups:
              # One PR for all Glimpse workflows.
              glimpse:
                patterns:
                  - 'mathiasgrimm/glimpse-cli*'

        YAML;

    $pinned = [
        'optimize' => 'The workflow is pinned to a fixed version of Glimpse.',
        'check' => 'The actions in the workflow are pinned to fixed versions.',
    ];

    test('the question creates the file by default, in both workflow modes', function (string $mode) use ($template, $pinned) {
        chdirWorkspace();

        $process = new Process([PHP_BINARY, base_path('glimpse'), 'init', '--no-ansi', '--workflow-mode='.$mode], workspace());
        $process->setInput("no\n\n");
        $process->mustRun();

        expect($process->getOutput())->toContain(
            'Dependabot can keep the workflow up to date. It opens a PR for new versions.',
            INIT_DEPENDABOT_QUESTION.' (yes/no) [yes]',
            'Created .github/dependabot.yml.',
            $pinned[$mode].' Dependabot opens a PR for new versions.',
            'Commit .glimpseignore, .glimpse-baseline.json, .github/workflows/glimpse.yml, and .github/dependabot.yml.',
        )
            ->and($process->getOutput())->not->toContain('--dependabot')
            ->and(file_get_contents(dependabotPath()))->toBe($template);
    })->with(['optimize', 'check']);

    test('without a yes nothing is created and the next steps name the option', function (string $input, bool $asks, string ...$options) use ($pinned) {
        chdirWorkspace();

        $process = new Process([PHP_BINARY, base_path('glimpse'), 'init', '--no-ansi', '--workflow', ...$options], workspace());
        $process->setInput($input);
        $process->mustRun();

        expect($process->getOutput())->toContain(
            $pinned['optimize'].' To get a PR for new versions, create .github/dependabot.yml: glimpse init --dependabot',
            'Commit .glimpseignore, .glimpse-baseline.json, and .github/workflows/glimpse.yml.',
        )
            ->and(str_contains($process->getOutput(), INIT_DEPENDABOT_QUESTION))->toBe($asks)
            ->and(file_exists(workflowPath()))->toBeTrue()
            ->and(file_exists(dependabotPath()))->toBeFalse();
    })->with([
        'no' => ["no\nno\n", true],
        'end of input' => ["no\n", true],
        'end of input at the first question' => ['', false],
        'non-interactive' => ['', false, '--no-interaction'],
    ]);

    test('--dependabot creates the file without a question', function (array $options) use ($template) {
        chdirWorkspace();

        $this->artisan('init', ['--dependabot' => true] + $options)
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsOutputToContain('Created .github/dependabot.yml.')
            ->assertExitCode(0);

        expect(file_get_contents(dependabotPath()))->toBe($template);
    })->with([
        'with a workflow' => [['--workflow' => true]],
        'without a workflow' => [[]],
    ]);

    test('--dependabot promises no Glimpse versions next to a workflow that is kept', function () use ($template) {
        chdirWorkspace();
        $workflow = writeWorkflow("jobs:\n  a:\n    uses: mathiasgrimm/glimpse-cli/.github/workflows/optimize-images.yml@v1\n");

        expect(Artisan::call('init', ['--dependabot' => true, '--no-interaction' => true]))->toBe(0)
            ->and($output = Artisan::output())->toContain(
                '. Dependabot checks your workflows once a week and opens PRs for actions that have an update.',
                'Commit .glimpseignore, .glimpse-baseline.json, and .github/dependabot.yml.',
            )
            ->and($output)->not->toContain('pinned')
            ->and($output)->not->toContain('new versions')
            ->and(file_get_contents(workflowPath()))->toBe($workflow)
            ->and(file_get_contents(dependabotPath()))->toBe($template);
    });

    test('without a new workflow and without the option there is no question and no hint', function () {
        chdirWorkspace();
        writeWorkflow();

        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->doesntExpectOutputToContain('ependabot')
            ->assertExitCode(0);

        expect(file_exists(dependabotPath()))->toBeFalse();
    });

    test('an existing path is kept without reading it', function (string $name, Closure $arrange, string ...$options) {
        chdirWorkspace();
        writeWorkflow();
        $path = workspace().'/.github/'.$name;
        $arrange($path);
        $state = fn (): array => [
            filetype($path),
            is_link($path) ? readlink($path) : null,
            filetype($path) === 'file' ? file_get_contents($path) : null,
            glob(workspace().'/.github/*'),
        ];
        $before = $state();

        // Reading the pipe would block until this timeout.
        $process = new Process([PHP_BINARY, base_path('glimpse'), 'init', '--no-ansi', '--workflow', '--force', ...$options], workspace());
        $process->setInput("no\nyes\n");
        $process->setTimeout(10);
        $process->mustRun();

        $step = <<<'TEXT'
            . The workflow is pinned to a fixed version of Glimpse. To get PRs for new versions, .github/NAME needs an entry for github-actions. If it has none, add these lines under updates:
              - package-ecosystem: github-actions
                directory: /
                schedule:
                  interval: weekly
                groups:
                  # One PR for all Glimpse workflows.
                  glimpse:
                    patterns:
                      - 'mathiasgrimm/glimpse-cli*'

            TEXT;

        expect($state())->toBe($before)
            ->and($process->getOutput())->toContain(
                ".github/{$name} already exists, kept.",
                str_replace('NAME', $name, $step),
                'Commit .glimpseignore, .glimpse-baseline.json, and .github/workflows/glimpse.yml.',
            )
            ->and($process->getOutput())->not->toContain(INIT_DEPENDABOT_QUESTION)
            ->and($process->getOutput())->not->toContain('Dependabot opens');
    })->with(['dependabot.yml', 'dependabot.yaml'])->with([
        'Composer only, with a comment' => [fn (string $path) => file_put_contents($path, "version: 2\nupdates:\n  # github-actions later\n  - package-ecosystem: composer\n")],
        'version updates switched off' => [fn (string $path) => file_put_contents($path, "version: 2\nupdates:\n  - package-ecosystem: github-actions\n    open-pull-requests-limit: 0\n")],
        'directory' => [fn (string $path) => mkdir($path)],
        'link without a target' => [fn (string $path) => symlink('nowhere.yml', $path)],
        'link to a named pipe' => [function (string $path) {
            (new Process(['mkfifo', workspace().'/pipe']))->mustRun();
            symlink(workspace().'/pipe', $path);
        }],
    ])->with([
        '--force' => [],
        '--force and --dependabot' => ['--dependabot'],
    ]);

    test('an existing file is kept next to a workflow that is kept', function () {
        chdirWorkspace();
        writeWorkflow();
        file_put_contents(dependabotPath(), "version: 2\n");

        expect(Artisan::call('init', ['--dependabot' => true, '--no-interaction' => true]))->toBe(0)
            ->and($output = Artisan::output())->toContain('. To get PRs for new versions, .github/dependabot.yml needs an entry for github-actions. If it has none, add these lines under updates:')
            ->and($output)->not->toContain('pinned')
            ->and(file_get_contents(dependabotPath()))->toBe("version: 2\n");
    });

    test('a .github that links out of the project is refused', function () {
        chdirWorkspace();
        $outside = $this->configHome.'/outside';
        mkdir($outside, 0755, true);
        symlink($outside, workspace().'/.github');

        expect(Artisan::call('init', ['--dependabot' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain('/.github is a symbolic link')
            ->and(scandir($outside))->toBe(['.', '..']);
    });

    test('the state does not leak between runs in the same process', function () {
        chdirWorkspace();
        Artisan::call('init', ['--dependabot' => true, '--no-interaction' => true]);
        Artisan::output();

        chdirWorkspace(workspace().'/fresh');
        Artisan::call('init', ['--no-interaction' => true]);

        expect(Artisan::output())->not->toContain('ependabot');
    });
});

describe('empty baseline warning', function () {
    test('a scripted init --workflow that leaves the baseline empty warns loudly', function () {
        chdirWorkspace();
        createImage('photo.png');
        Http::fake();

        // Artisan::call cannot answer the seed confirm, so it falls through
        // to No: the exact shape of every scripted `init --workflow` run.
        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain(INIT_EMPTY_BASELINE_WARNING);

        Http::assertNothingSent();
    });

    test('a kept existing workflow receives mode-neutral guidance', function () {
        chdirWorkspace();
        writeWorkflow();
        Http::fake();

        expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain('GLIMPSE_TOKEN is optional in both workflow modes.')
            ->and(Artisan::output())->not->toContain(INIT_EMPTY_BASELINE_WARNING);
    });

    test('no warning when the baseline is seeded in the same run', function () {
        chdirWorkspace();
        createImage('photo.png');
        putenv('GLIMPSE_TOKEN=test-token');
        Http::fake(['*/v1/analyze' => Http::response(fakeAnalyzeResponse())]);

        expect(Artisan::call('init', ['--workflow' => true, '--update-baseline' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->not->toContain('The baseline is empty.');
    });

    test('no warning when no workflow is involved', function () {
        chdirWorkspace();
        createImage('photo.png');
        Http::fake();

        expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->not->toContain('The baseline is empty.');
    });

    test('a baseline kept from an earlier run that is still empty also warns', function () {
        chdirWorkspace();
        createImage('photo.png');
        Http::fake();

        // First scripted run scaffolds the empty baseline, the second adds
        // the workflow: the trap state is reached across two runs, so the
        // warning must key on the file content, not on what this run did.
        expect(Artisan::call('init', ['--no-interaction' => true]))->toBe(0)
            ->and(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->toContain(INIT_EMPTY_BASELINE_WARNING);
    });

    test('no warning when a kept baseline is populated', function () {
        chdirWorkspace();
        $entry = baselineEntry(createImage('photo.png'));
        writeBaseline(['photo.png' => $entry]);
        Http::fake();

        expect(Artisan::call('init', ['--workflow' => true, '--no-interaction' => true]))->toBe(0)
            ->and(Artisan::output())->not->toContain('The baseline is empty.');
    });

    test('a failed seed with a workflow still warns and keeps the failure exit code', function () {
        chdirWorkspace();
        createImage('photo.png');
        putenv('GLIMPSE_TOKEN=test-token');
        Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        expect(Artisan::call('init', ['--update-baseline' => true, '--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->toContain(INIT_EMPTY_BASELINE_WARNING);
    });

    test('a failed refresh of a populated baseline does not claim it is empty', function () {
        chdirWorkspace();
        $entry = baselineEntry(createImage('photo.png'));
        writeBaseline(['photo.png' => $entry]);
        // A new image forces a real API call during the refresh; the
        // unchanged photo.png alone would be reused from its hash and the
        // scan would succeed without ever hitting the fake.
        createImage('new.png');
        putenv('GLIMPSE_TOKEN=test-token');
        Http::fake(['*/v1/analyze' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        // The refresh fails but the populated baseline on disk is intact,
        // so CI behaves exactly as before the run: no warning.
        expect(Artisan::call('init', ['--update-baseline' => true, '--workflow' => true, '--no-interaction' => true]))->toBe(1)
            ->and(Artisan::output())->not->toContain('The baseline is empty');
    });
});

describe('workflow modes', function () {
    test('explicit modes select the template and override the workflow default', function (string $mode, bool $workflow, bool $force) {
        chdirWorkspace();
        Http::fake();
        if ($force) {
            writeWorkflow();
        }

        expect(Artisan::call('init', [
            '--workflow-mode' => $mode,
            '--workflow' => $workflow,
            '--force' => $force,
            '--no-interaction' => true,
        ]))->toBe(0)
            ->and(file_get_contents(workflowPath()))->toBe($mode === 'check' ? InitCommand::WORKFLOW_TEMPLATE : InitCommand::OPTIMIZE_TEMPLATE);

        $output = Artisan::output();
        expect($output)->toContain('Optional: set the GLIMPSE_TOKEN');
        Http::assertNothingSent();
    })->with(['check', 'optimize'])->with([false, true])->with([false, true]);

    test('invalid modes fail before writes or baseline API calls', function (string $mode) {
        chdirWorkspace();
        file_put_contents(ignorePath(), "keep-me\n");
        Http::fake();

        expect(Artisan::call('init', [
            '--workflow-mode' => $mode,
            '--force' => true,
            '--update-baseline' => true,
            '--no-interaction' => true,
        ]))->toBe(1)
            ->and(Artisan::output())->toContain('--workflow-mode must be check or optimize.')
            ->and(file_get_contents(ignorePath()))->toBe("keep-me\n")
            ->and(file_exists(baselinePath()))->toBeFalse()
            ->and(file_exists(workflowPath()))->toBeFalse();
        Http::assertNothingSent();
    })->with(['', 'unknown', 'CHECK']);

    test('an explicit mode without force preserves a custom workflow', function (string $mode) {
        chdirWorkspace();
        $original = writeWorkflow();
        expect(Artisan::call('init', ['--workflow-mode' => $mode, '--no-interaction' => true]))->toBe(0)
            ->and(file_get_contents(workflowPath()))->toBe($original)
            ->and(Artisan::output())->not->toContain('Required: set a private');
    })->with(['check', 'optimize']);

    test('check only can be selected interactively', function () {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        $this->artisan('init')
            ->expectsConfirmation(INIT_SEED_QUESTION)
            ->expectsChoice(INIT_WORKFLOW_QUESTION, 'Check only', INIT_WORKFLOW_CHOICES)
            ->expectsConfirmation(INIT_DEPENDABOT_QUESTION)
            ->expectsOutputToContain('The baseline is empty. The check-only workflow will fail on images above the threshold.')
            ->assertExitCode(0);
        expect(file_get_contents(workflowPath()))->toBe(InitCommand::WORKFLOW_TEMPLATE);
    });

    test('Enter selects optimize but EOF does not opt into a workflow', function (string $input, bool $writes) {
        chdirWorkspace();
        mkdir(workspace().'/.git');
        $process = new Process([PHP_BINARY, base_path('glimpse'), 'init'], workspace());
        $process->setInput($input);
        $process->setTimeout(10);
        $process->run();

        expect($process->getExitCode())->toBe(0)
            ->and(is_file(workflowPath()))->toBe($writes);
        if ($writes) {
            expect(file_get_contents(workflowPath()))->toBe(InitCommand::OPTIMIZE_TEMPLATE);
        }
    })->with([
        'Enter' => ["no\n\n", true],
        'EOF at seed' => ['', false],
        'EOF at workflow' => ["no\n", false],
    ]);
});

test('a workflow mode flag without a value fails before overwriting files', function () {
    chdirWorkspace();
    file_put_contents(ignorePath(), "keep-me\n");
    $process = new Process([PHP_BINARY, base_path('glimpse'), 'init', '--workflow-mode', '--force', '--no-interaction'], workspace());
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('--workflow-mode must be check or optimize.')
        ->and(file_get_contents(ignorePath()))->toBe("keep-me\n")
        ->and(file_exists(baselinePath()))->toBeFalse()
        ->and(file_exists(workflowPath()))->toBeFalse();
});
