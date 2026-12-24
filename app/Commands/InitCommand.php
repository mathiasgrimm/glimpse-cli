<?php

namespace MathiasGrimm\GlimpseCli\Commands;

use LaravelZero\Framework\Commands\Command;
use MathiasGrimm\GlimpseCli\Commands\Concerns\GuardsApiErrors;
use MathiasGrimm\GlimpseCli\Support\BaselineFile;
use MathiasGrimm\GlimpseCli\Support\IgnoreFile;
use MathiasGrimm\GlimpseCli\Support\Paths;
use MathiasGrimm\GlimpseCli\Support\ScaffoldFile;
use MathiasGrimm\GlimpsePhp\ApiException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

class InitCommand extends Command
{
    use GuardsApiErrors;

    protected $signature = 'init
        {--update-baseline : Seed the baseline by scanning the current directory (runs analyze . --update-baseline)}
        {--workflow : Add the check and optimize GitHub Actions workflow without prompting}
        {--workflow-mode= : Workflow to add without prompting: check or optimize (default)}
        {--dependabot : Create .github/dependabot.yml without prompting, for PRs that update your GitHub Actions}
        {--force : Recreate .glimpseignore from its template even when it exists; select a workflow with --workflow or --workflow-mode to also recreate it}';

    protected $description = 'Set up the current directory for glimpse: a starter .glimpseignore, the baseline, and optionally a CI workflow';

    /**
     * Where the scaffolded GitHub Actions workflow lives, relative to
     * the project root.
     */
    public const WORKFLOW_PATH = '.github/workflows/glimpse.yml';

    /**
     * Where the Dependabot configuration lives. GitHub reads both names, so
     * a file with either one is kept.
     */
    public const DEPENDABOT_PATH = '.github/dependabot.yml';

    private const DEPENDABOT_PATHS = [self::DEPENDABOT_PATH, '.github/dependabot.yaml'];

    /**
     * The starter .glimpseignore. One static template, no project-type
     * detection: the patterns are harmless on projects where they match
     * nothing.
     */
    private const IGNORE_TEMPLATE = <<<'GITIGNORE'
        # Created by glimpse init. Paths listed here are excluded from glimpse
        # scans (check, analyze), using gitignore syntax relative to this file.

        # Dependencies you do not control
        vendor/
        node_modules/

        # Generated and built assets
        public/build/
        dist/

        # Runtime state and user uploads (Laravel)
        storage/

        # Favicons and touch icons: tiny and format-constrained, not worth optimizing
        favicon.ico
        favicon*.png
        apple-touch-icon*.png

        GITIGNORE;

    /**
     * The scaffolded GitHub Actions workflow. A nowdoc, because the
     * YAML carries ${{ ... }} expressions a heredoc would interpolate.
     * The continuous-integration page of the docs (glimpseimg.com/docs)
     * shows this template as the copy-by-hand alternative; update it
     * when the template changes. The glimpseimg.com repo runs a
     * docs-drift workflow that compares the two and fails on mismatch.
     *
     * cpx installs the CLI through Composer and reuses its isolated copy.
     * PHP and cpx are installed by setup-php in both workflow modes.
     *
     * The GLIMPSE_TOKEN secret is optional. When the env var is empty
     * (fork pull requests do not receive repository secrets by default,
     * and a fresh repository may not have set it yet), the CLI falls back to its
     * built-in public token, which supports image commands with shared
     * rate limits. A repository's own secret
     * gives higher limits.
     *
     * cpx installs the newest CLI, so a pin here would pin nothing. The
     * reusable check-images.yml solves that, but init can only pin a release
     * that has the file: call it from here one release later.
     */
    public const WORKFLOW_TEMPLATE = <<<'YAML'
        name: Glimpse

        on:
          push:
            branches: [main]
          pull_request:

        permissions:
          contents: read

        jobs:
          check-images:
            runs-on: ubuntu-latest
            steps:
              - name: Set up PHP and cpx
                uses: shivammathur/setup-php@f3e473d116dcccaddc5834248c87452386958240 # 2.37.2
                with:
                  php-version: '8.5'
                  tools: cpx/cpx
                  coverage: none
              - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1
                with:
                  persist-credentials: false
              - name: Check images
                env:
                  # Optional. Without it (for example on fork pull requests, which
                  # do not receive secrets by default) the CLI uses its built-in
                  # public token, which supports image commands with shared limits.
                  GLIMPSE_TOKEN: ${{ secrets.GLIMPSE_TOKEN }}
                run: cpx --skip-local mathiasgrimm/glimpse-cli check .

        YAML;

    /**
     * Complete optimization workflow, also published in the automatic
     * optimization docs. init replaces main with the default branch.
     *
     * Both workflows are pinned to the commit of a published release. A build
     * cannot contain its own commit, so this is always an earlier release.
     * The release guard and the docs-drift workflow read the pins as text.
     */
    public const OPTIMIZE_TEMPLATE = <<<'YAML'
        name: Automatic image optimization by Glimpse

        on:
          push:
            # List every branch whose images should be optimized.
            branches: [main]
          pull_request_review_comment:
            types: [created]

        permissions:
          contents: read

        # In Settings → Actions → General → Workflow permissions, enable
        # "Allow GitHub Actions to create and approve pull requests".
        jobs:
          optimize-images:
            if: github.event_name == 'push'
            permissions:
              contents: write
              pull-requests: write
            uses: mathiasgrimm/glimpse-cli/.github/workflows/optimize-images.yml@c37824217bc720cf48f491261090ca89184ee63a # v1.12.0
            secrets:
              GLIMPSE_TOKEN: ${{ secrets.GLIMPSE_TOKEN }} # Optional

          skip-image:
            if: github.event_name == 'pull_request_review_comment' && startsWith(github.event.comment.body, 'glimpse ')
            permissions:
              contents: write
              pull-requests: write
            uses: mathiasgrimm/glimpse-cli/.github/workflows/skip-image.yml@c37824217bc720cf48f491261090ca89184ee63a # v1.12.0
        YAML;

    /** The entry for a file that already has a list of updates. */
    private const DEPENDABOT_ENTRY = <<<'YAML'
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

    public const DEPENDABOT_TEMPLATE = "version: 2\nupdates:\n".self::DEPENDABOT_ENTRY."\n";

    /**
     * Whether this run wrote the workflow file (created or recreated),
     * and whether it found and kept an existing one. Together with
     * "neither" they pick the next-steps variant.
     */
    private ?string $workflowWritten = null;

    private bool $workflowKept = false;

    /** The branch that the written optimize workflow lists. */
    private string $workflowBranch = 'main';

    /** Whether Git could be started to read the default branch. */
    private bool $gitStarted = true;

    private bool $dependabotWritten = false;

    /** What the next steps say about updates of the workflow. */
    private ?string $updateStep = null;

    public function handle(): int
    {
        return $this->runGuarded(function () {
            // The console application reuses the resolved command instance,
            // so the flags must not carry over from an earlier in-process run.
            $this->workflowWritten = null;
            $this->workflowKept = false;
            $this->dependabotWritten = false;
            $this->updateStep = null;

            $mode = $this->requestedWorkflowMode();
            $root = Paths::root();

            // Order is load-bearing: the ignore file must exist before any
            // seed scan, because ImageFinder honors it; otherwise vendor/
            // images get recorded into the seeded baseline.
            $this->writeIgnoreFile($root);

            $exitCode = $this->setUpBaseline($root);

            $this->setUpWorkflow($root, $mode);

            $this->setUpDependabot($root);

            // The empty-baseline warning and the seed hint key on what is
            // actually on disk after the run, not on what this run did: a
            // baseline kept from an earlier run may itself be empty, and a
            // failed refresh leaves a populated baseline intact.
            $this->printNextSteps(baselineEmpty: BaselineFile::load($root)->count() === 0);

            return $exitCode;
        });
    }

    private function writeIgnoreFile(string $root): void
    {
        $path = $root.'/'.IgnoreFile::FILENAME;
        $exists = is_file($path);

        if ($exists && ! $this->option('force')) {
            $this->line(IgnoreFile::FILENAME.' already exists, kept (use --force to recreate it from the starter template).');

            return;
        }

        ScaffoldFile::write($root, IgnoreFile::FILENAME, self::IGNORE_TEMPLATE, replace: $exists);

        $this->info($exists
            ? 'Recreated '.IgnoreFile::FILENAME.' from the starter template.'
            : 'Created '.IgnoreFile::FILENAME.'.');
    }

    /**
     * Create or seed the baseline. Seeding is opt-in: the --update-baseline
     * flag, or an interactive confirm defaulting to No, so a plain init
     * works with zero prerequisites (no token, no network). confirm()
     * returns the default when the input is non-interactive (-n) or stdin
     * is at end-of-file, the usual CI shape, so those runs fall through to
     * the empty baseline with zero API calls. Piped input that carries an
     * answer is read as that answer.
     *
     * Seeding accepts existing bytes rather than optimizing them. Keep the
     * prompt explicit because both workflow modes skip matching entries.
     */
    private function setUpBaseline(string $root): int
    {
        $path = $root.'/'.BaselineFile::FILENAME;
        $exists = is_file($path);

        $seed = (bool) $this->option('update-baseline');

        if (! $seed && ! $exists) {
            $seed = $this->confirm('Accept current images unchanged? Check and automatic optimization will skip them until they change (runs analyze . --update-baseline).', false);
        }

        if ($seed) {
            return $this->seedBaseline($path);
        }

        if ($exists) {
            $this->line(BaselineFile::FILENAME.' already exists, kept.');

            return self::SUCCESS;
        }

        BaselineFile::load($root)->save($root);
        $this->info('Created '.BaselineFile::FILENAME.' (empty).');

        return self::SUCCESS;
    }

    /**
     * Seed by delegating to analyze, reusing its locking, hashing, pruning,
     * and reporting; its exit code is passed through. A failed seed that
     * aborted before the baseline was saved still leaves an empty baseline
     * behind, so the project ends up scaffolded either way, but the run
     * fails because a requested seed did not happen.
     */
    private function seedBaseline(string $path): int
    {
        $exitCode = $this->call('analyze', ['input' => '.', '--update-baseline' => true]);

        if ($exitCode === self::SUCCESS) {
            return self::SUCCESS;
        }

        if (! is_file($path)) {
            BaselineFile::load(dirname($path))->save(dirname($path));
            $this->warn('The scan failed; wrote an empty '.BaselineFile::FILENAME.' instead. After fixing the problem, run: glimpse analyze . --update-baseline');
        }

        return self::FAILURE;
    }

    /**
     * Validate before scaffolding or seeding. An explicit mode also requests
     * the workflow, and overrides the default implied by --workflow.
     */
    private function requestedWorkflowMode(): ?string
    {
        $mode = $this->option('workflow-mode');

        if (($mode !== null || $this->input->hasParameterOption('--workflow-mode', true))
            && ! in_array($mode, ['check', 'optimize'], true)) {
            throw new ApiException('--workflow-mode must be check or optimize.');
        }

        return $mode ?? ($this->option('workflow') ? 'optimize' : null);
    }

    private function setUpWorkflow(string $root, ?string $mode): void
    {
        $path = $root.'/'.self::WORKFLOW_PATH;
        $exists = is_file($path);

        if ($exists && ($mode === null || ! $this->option('force'))) {
            $this->line(self::WORKFLOW_PATH.' already exists, kept (use --workflow-mode=check or --workflow-mode=optimize with --force to replace it).');
            $this->workflowKept = true;

            return;
        }

        if ($mode === null && $this->isGitRoot($root) && $this->input->isInteractive()) {
            $branch = OutputFormatter::escape($this->defaultBranch($root) ?? 'main');
            $this->line("Check and optimize: after a push to {$branch}, open an optimization PR. GLIMPSE_TOKEN is optional.");
            $this->line('Check only: check pull requests and pushes to main. The token is optional.');
            $choice = $this->choice('Which GitHub Actions workflow would you like?', [
                'Check and optimize',
                'Check only',
                'No workflow',
            ], 0);

            // Symfony makes input non-interactive when it reaches EOF and
            // returns the default answer. EOF must not opt into automation.
            if ($this->input->isInteractive()) {
                $mode = match ($choice) {
                    'Check and optimize' => 'optimize',
                    'Check only' => 'check',
                    default => null,
                };
            }
        }

        if ($mode === null) {
            return;
        }

        $template = self::WORKFLOW_TEMPLATE;
        $defaultBranch = null;

        if ($mode === 'optimize') {
            $defaultBranch = $this->defaultBranch($root);
            $this->workflowBranch = $defaultBranch ?? 'main';
            $template = str_replace('branches: [main]', 'branches: ['.$this->branchFilter($this->workflowBranch).']', self::OPTIMIZE_TEMPLATE);
        }

        ScaffoldFile::write($root, self::WORKFLOW_PATH, $template, replace: $exists);
        $this->info($exists
            ? 'Recreated '.self::WORKFLOW_PATH.' from the starter template.'
            : 'Created '.self::WORKFLOW_PATH.'.');

        if ($mode === 'optimize' && $defaultBranch === null) {
            $this->warn($this->gitStarted
                ? 'Git has no record of the default branch of origin, so the workflow lists main. Change it there if yours has another name.'
                : 'Git could not be started, so the default branch could not be determined. The workflow lists main. Change it there if yours has another name.');
        }

        if ($mode === 'optimize' && $this->hasOuterSpace($this->workflowBranch)) {
            $this->warn('The name of the default branch starts or ends with a space character. The workflow will refuse it. Rename the branch.');
        }

        $this->workflowWritten = $mode;
    }

    /**
     * Offer a Dependabot configuration that keeps the workflow up to date.
     * An existing one is never changed, also not with --force, and never
     * read: it can be a link to something that blocks, and only Dependabot
     * knows what its content means.
     */
    private function setUpDependabot(string $root): void
    {
        $requested = (bool) $this->option('dependabot');

        if ($this->workflowWritten === null && ! $requested) {
            return;
        }

        $pinned = match ($this->workflowWritten) {
            'optimize' => 'The workflow is pinned to a fixed version of Glimpse. ',
            'check' => 'The actions in the workflow are pinned to fixed versions. ',
            default => '',
        };

        foreach (self::DEPENDABOT_PATHS as $path) {
            // A link counts too, even when its target does not exist.
            if (! file_exists($root.'/'.$path) && ! is_link($root.'/'.$path)) {
                continue;
            }

            $this->line($path.' already exists, kept.');
            $this->updateStep = $pinned."To get PRs for new versions, {$path} needs an entry for github-actions. If it has none, add these lines under updates:\n".self::DEPENDABOT_ENTRY;

            return;
        }

        if (! $requested && $this->input->isInteractive()) {
            $this->line('Dependabot can keep the workflow up to date. It opens a PR for new versions.');
            $answer = $this->confirm('Create '.self::DEPENDABOT_PATH.'?', true);

            // EOF must not create the file, like for the workflow choice.
            if ($this->input->isInteractive()) {
                $requested = $answer;
            }
        }

        if (! $requested) {
            $this->updateStep = $pinned.'To get a PR for new versions, create '.self::DEPENDABOT_PATH.': glimpse init --dependabot';

            return;
        }

        ScaffoldFile::write($root, self::DEPENDABOT_PATH, self::DEPENDABOT_TEMPLATE);
        $this->info('Created '.self::DEPENDABOT_PATH.'.');
        $this->dependabotWritten = true;
        // A workflow from an earlier run may follow v1, and then gets no PRs for 1.x.
        $this->updateStep = $this->workflowWritten === null
            ? 'Dependabot checks your workflows once a week and opens PRs for actions that have an update.'
            : $pinned.'Dependabot opens a PR for new versions.';
    }

    /**
     * Whether the root is a git repository: .git is a directory in a
     * normal clone and a file in a worktree.
     */
    private function isGitRoot(string $root): bool
    {
        return file_exists($root.'/.git');
    }

    /**
     * The default branch that Git recorded for origin, without a network
     * request. null when there is no Git, no origin, or no such record.
     */
    private function defaultBranch(string $root): ?string
    {
        $prefix = 'refs/remotes/origin/';
        $this->gitStarted = true;

        try {
            $process = new Process(['git', 'symbolic-ref', '--quiet', $prefix.'HEAD'], $root);
            $process->run();
        } catch (ProcessException) {
            // PHP may not be allowed to start a process.
            $this->gitStarted = false;

            return null;
        }

        // The exit codes for a command that is missing or cannot be executed.
        $this->gitStarted = ! in_array($process->getExitCode(), [126, 127], true);

        $ref = rtrim($process->getOutput(), "\n");

        return $process->isSuccessful() && str_starts_with($ref, $prefix) ? substr($ref, strlen($prefix)) : null;
    }

    /**
     * A branch name as an item of a YAML list that GitHub reads as patterns.
     * Of the characters with a meaning in a pattern, Git allows only + and !
     * in a branch name.
     */
    private function branchFilter(string $branch): string
    {
        $pattern = addcslashes($branch, '+!');

        // Anything that YAML could read as something else than this text.
        if (! preg_match('~^[a-z][\w./-]*$~iD', $pattern) || preg_match('~^(true|false|null|yes|no|on|off|y|n)$~iD', $pattern)) {
            return "'".str_replace("'", "''", $pattern)."'";
        }

        return $pattern;
    }

    /**
     * Whether trim() in JavaScript changes this name: optimize-images.yml
     * refuses such a branch. Git itself refuses the ASCII space characters.
     */
    private function hasOuterSpace(string $branch): bool
    {
        $space = '[\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

        return preg_match("/\\A{$space}|{$space}\\z/u", $branch) === 1;
    }

    private function printNextSteps(bool $baselineEmpty): void
    {
        $branch = OutputFormatter::escape($this->workflowBranch);

        if ($baselineEmpty && $this->workflowWritten !== null) {
            $this->newLine();
            $this->warn($this->workflowWritten === 'check'
                ? 'The baseline is empty. The check-only workflow will fail on images above the threshold.'
                : "The baseline is empty. After the next push to {$branch}, automatic optimization will process all images reported by check and open a PR.");
        }

        $steps = ['Review '.IgnoreFile::FILENAME.' and tune the patterns for your project.'];

        if ($baselineEmpty) {
            $steps[] = 'To accept current images unchanged and skip them until they change: glimpse analyze . --update-baseline';
        }

        $files = [IgnoreFile::FILENAME, BaselineFile::FILENAME];

        if ($this->workflowWritten !== null) {
            $files[] = self::WORKFLOW_PATH;
        }

        if ($this->dependabotWritten) {
            $files[] = self::DEPENDABOT_PATH;
        }

        $commit = 'Commit '.collect($files)->join(', ', count($files) === 2 ? ' and ' : ', and ').'.';

        if ($this->workflowWritten !== null) {
            $steps[] = 'Optional: set the GLIMPSE_TOKEN secret for higher rate limits: gh secret set GLIMPSE_TOKEN';

            if ($this->workflowWritten === 'optimize') {
                $steps[] = "The workflow runs on pushes to {$branch}. To optimize other branches too, add them to branches in ".self::WORKFLOW_PATH.'. Each listed branch needs this file.';
                $steps[] = 'Allow GitHub Actions to create pull requests. Generated PR checks require approval.';
                $steps[] = 'Optimization uses quality 85, keeps formats and filenames, and may remove metadata. See https://glimpseimg.com/docs/cli/automatic-optimization';
            }
        }

        if ($this->updateStep !== null) {
            $steps[] = $this->updateStep;
        }

        $steps[] = $commit;

        if ($this->workflowWritten === null) {
            $steps[] = $this->workflowKept
                ? 'Review '.self::WORKFLOW_PATH.'; GLIMPSE_TOKEN is optional in both workflow modes.'
                : 'Gate new images in CI: glimpse check .  (see https://glimpseimg.com/docs/cli/continuous-integration)';
        }

        $this->newLine();
        $this->line('Next steps:');

        foreach ($steps as $index => $step) {
            $this->line('  '.($index + 1).'. '.$step);
        }
    }
}
