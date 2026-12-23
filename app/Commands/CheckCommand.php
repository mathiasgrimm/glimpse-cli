<?php

namespace MathiasGrimm\GlimpseCli\Commands;

use Illuminate\Support\Str;
use MathiasGrimm\GlimpseCli\Commands\Concerns\AnalyzesImages;
use MathiasGrimm\GlimpseCli\Support\BaselineFile;
use MathiasGrimm\GlimpseCli\Support\ImageFinder;
use MathiasGrimm\GlimpseCli\Support\Paths;
use MathiasGrimm\GlimpseCli\Support\ProtectedFileException;
use MathiasGrimm\GlimpseCli\Support\ScoreReport;
use MathiasGrimm\GlimpsePhp\ApiException;
use MathiasGrimm\GlimpsePhp\Client;
use MathiasGrimm\GlimpsePhp\SampleProbe;
use Symfony\Component\Console\Output\BufferedOutput;

class CheckCommand extends GlimpseCommand
{
    use AnalyzesImages;

    protected $signature = 'check
        {input : Path to an image or a directory to scan recursively}
        {--threshold=10 : Flag images whose best-format estimated saving is at least this percent (0-100)}
        {--fix : Optimize flagged images in place after checking succeeds}
        {--quality= : Re-encode quality for --fix (omit to use the optimize default)}
        {--skips-from= : With --fix, keep the images skipped in this other baseline file and record them in .glimpse-baseline.json}
        {--report= : With --fix, write the quality scores of the optimized images to this new JSON file}
        {--json : Print the results as JSON}';

    protected $description = 'Fail when images would benefit from optimization; built for CI';

    public function handle(Client $client, SampleProbe $probe, ScoreReport $scores): int
    {
        try {
            return $this->runGuarded(function () use ($client, $probe, $scores) {
                $threshold = $this->threshold();
                $quality = $this->intOption('quality');

                if ($quality !== null && ! $this->option('fix')) {
                    throw new ApiException('--quality requires --fix.');
                }

                $skipsFrom = $this->fixOption('skips-from');
                $report = $this->fixOption('report');
                $input = $this->inputArgument();

                [$dir, $files] = $this->collect($input);

                // Optimizing writes to a descriptor directly, without a copy of
                // the old content to put back when the write fails.
                if ($this->option('fix') && Paths::isDescriptor($input)) {
                    throw new ProtectedFileException("--fix cannot replace {$input}: it leads to an open file descriptor. Nothing changed.", $input);
                }

                // The baseline is written during the run, over the report.
                if ($report !== null && strcasecmp(basename($report), BaselineFile::FILENAME) === 0) {
                    throw new ApiException('--report cannot be '.BaselineFile::FILENAME.'.');
                }

                if ($report !== null) {
                    $scores->start($report);
                }

                $skipped = 0;
                $skips = $skipsFrom === null ? null : $this->loadSkips($skipsFrom, $input);
                $carried = [];

                if (is_dir($input)) {
                    $root = Paths::root();
                    $baseline = BaselineFile::load($root);

                    if ($skips !== null) {
                        $carried = $this->carrySkips($baseline, $skips, $root, $input, $files);
                    }

                    [$files, $skipped] = $this->partitionByBaseline($baseline, $root, $input, $files);
                }

                if ($files === []) {
                    $kept = $this->saveSkips($skips, $carried, $skipsFrom);
                    $scores->finish([]);

                    $this->option('json')
                        ? $this->emitJson([], [], 0, $threshold, $skipped, keptSkips: $kept)
                        : $this->info($skipped > 0
                            ? $this->allCoveredMessage($skipped)
                            : "No images found in {$input}.");

                    return self::SUCCESS;
                }

                $bar = $this->option('json') ? null : $this->output->createProgressBar(count($files));
                $bar?->start();

                $rows = [];
                $paths = [];

                try {
                    foreach ($files as $path) {
                        $rows[] = $row = $this->analyzeFile($client, $probe, $dir, $path, target: null, quality: null);
                        $paths[(string) $row['file']] = $path;
                        $bar?->advance();
                    }

                    $bar?->finish();
                } finally {
                    // An aborting exception (auth, rate limit, forbidden) must
                    // not leave a half-rendered bar under the error output.
                    $bar?->clear();
                }

                if ($bar !== null) {
                    $this->newLine();
                }

                $failed = array_values(array_filter($rows, fn (array $row) => isset($row['error'])));
                $offenders = $this->sortBySaved(array_values(array_filter(
                    $rows,
                    fn (array $row) => ! isset($row['error'])
                        && is_numeric($row['saved_percent'] ?? null)
                        && $row['saved_percent'] >= $threshold,
                )));

                if ($this->option('fix') && $failed === []) {
                    $kept = $this->saveSkips($skips, $carried, $skipsFrom);

                    $status = $this->fix($paths, $offenders, count($rows), $threshold, $skipped, $quality, $kept);
                    $scores->finish($paths);

                    return $status;
                }

                $this->option('json')
                    ? $this->emitJson($offenders, $failed, count($rows), $threshold, $skipped)
                    : $this->render($offenders, $failed, count($rows), $threshold, $skipped);

                return $offenders === [] && $failed === [] ? self::SUCCESS : self::FAILURE;
            });
        } finally {
            $scores->close();
        }
    }

    /**
     * @param  array<string, string>  $paths  The path each file was analyzed at, by its reported name.
     * @param  list<array<string, mixed>>  $offenders
     */
    private function fix(array $paths, array $offenders, int $total, float $threshold, int $skipped, ?int $quality, int $keptSkips): int
    {
        $fixed = [];
        $failed = [];

        foreach ($offenders as $row) {
            $file = (string) $row['file'];
            $path = Paths::normalize($paths[$file]);
            $arguments = ['input' => $path, '--output' => $path, '--force' => true];

            if ($quality !== null) {
                $arguments['--quality'] = $quality;
            }

            $output = new BufferedOutput;
            $status = $this->runCommand(OptimizeCommand::class, $arguments, $output);
            $message = trim($output->fetch());

            if (! $this->option('json')) {
                $this->line($message);
            }

            if ($status !== self::SUCCESS) {
                $failed[] = ['file' => $file, 'error' => $message];
                break;
            }

            $fixed[] = $file;
        }

        if ($this->option('json')) {
            $this->emitJson($offenders, $failed, $total, $threshold, $skipped, $fixed, $keptSkips);
        } else {
            $this->info(sprintf('Optimized %d %s.', count($fixed), Str::plural('image', count($fixed))));

            if ($skipped > 0) {
                $this->line($this->baselineSkippedLine($skipped));
            }
        }

        return $failed === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The path in an option that belongs to --fix, or null when it was not
     * given. An option given without a value is refused instead of ignored:
     * without --skips-from, running on would optimize images somebody
     * decided to keep.
     */
    private function fixOption(string $name): ?string
    {
        $path = $this->option($name);

        if ($path === null && ! $this->input->hasParameterOption("--{$name}", true)) {
            return null;
        }

        if (! $this->option('fix')) {
            throw new ApiException("--{$name} requires --fix.");
        }

        if (! is_string($path) || $path === '') {
            throw new ApiException("--{$name} requires a file.");
        }

        return $path;
    }

    private function loadSkips(string $path, string $input): BaselineFile
    {
        if (! is_dir($input) || Paths::keyPrefix(Paths::root(), $input) === null) {
            throw new ApiException('--skips-from requires the input to be the current working directory or a directory inside it.');
        }

        return BaselineFile::read($path);
    }

    /**
     * Take the skips over in memory, so the scan treats their images as
     * covered. Nothing is written yet: saveSkips() does that once checking
     * has succeeded.
     *
     * @param  list<string>  $files
     * @return array<string, string>
     */
    private function carrySkips(BaselineFile $baseline, BaselineFile $skips, string $root, string $dir, array $files): array
    {
        $prefix = (string) Paths::keyPrefix($root, $dir);
        $found = [];

        foreach ($files as $path) {
            $found[$prefix.Paths::relativePath($dir, $path)] = $path;
        }

        $carried = $baseline->carrySkips($skips, $found);

        // saveSkips() checks again; refusing here already saves the requests.
        if ($carried !== []) {
            $this->refuseSymlinkedBaseline($root);
        }

        return $carried;
    }

    /**
     * Saving swaps a new file into place, which would replace the link and
     * leave its target behind.
     */
    private function refuseSymlinkedBaseline(string $root): void
    {
        if (is_link($root.'/'.BaselineFile::FILENAME)) {
            throw new ApiException('The baseline must not be a symlink. Nothing changed.');
        }
    }

    /**
     * Record the carried skips and return how many were written. The
     * baseline is read again under its lock, so an entry another process
     * wrote while the images were being checked is kept. A failure is
     * thrown rather than reported as a warning, which stops the run before
     * any image is optimized.
     *
     * @param  array<string, string>  $carried
     */
    private function saveSkips(?BaselineFile $skips, array $carried, ?string $from): int
    {
        if ($skips === null || $carried === []) {
            return 0;
        }

        $root = Paths::root();
        $baseline = BaselineFile::load($root, forUpdate: true);
        $kept = count($baseline->carrySkips($skips, $carried));

        // With nothing left to write, the lock goes with $baseline when
        // this method returns.
        if ($kept === 0) {
            return 0;
        }

        $this->refuseSymlinkedBaseline($root);
        $baseline->save($root);

        if (! $this->option('json')) {
            $this->line(sprintf('Kept %d %s from %s.', $kept, Str::plural('skip', $kept), $from));
        }

        return $kept;
    }

    /**
     * Resolve the scan root and the files to check. A directory is
     * scanned recursively (honoring .glimpseignore); a single file is
     * checked as-is, displayed by its basename.
     *
     * @return array{string, list<string>}
     */
    private function collect(string $input): array
    {
        if (is_dir($input)) {
            return [$input, (new ImageFinder)->find($input)];
        }

        if (is_file($input)) {
            $dir = dirname($input);

            // A bare name carries no directory, so it gets the one that
            // dirname() reports: every path must lie inside the scan root.
            return [$dir, [$dir === '.' ? './'.basename($input) : $input]];
        }

        throw new ApiException("File not found: {$input}");
    }

    private function threshold(): float
    {
        $value = $this->option('threshold');

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 100) {
            throw new ApiException('The --threshold option must be a number between 0 and 100.');
        }

        return (float) $value;
    }

    /**
     * @param  list<array<string, mixed>>  $offenders
     * @param  list<array<string, mixed>>  $failed
     */
    private function render(array $offenders, array $failed, int $total, float $threshold, int $baselineSkipped): void
    {
        $percent = rtrim(rtrim(number_format($threshold, 1), '0'), '.');

        if ($offenders !== []) {
            $this->table(['File', 'Current', 'Estimated', 'Format', 'Saved %'], array_map(fn (array $row) => [
                $row['file'],
                $this->humanSize((int) $row['source_size']),
                is_int($row['size'] ?? null) ? '~'.$this->humanSize($row['size']) : '?',
                is_string($row['format'] ?? null) ? strtoupper((string) $row['format']) : '?',
                is_numeric($row['saved_percent'] ?? null) ? $row['saved_percent'].'%' : '?',
            ], $offenders));

            $this->error(sprintf(
                '%d of %d %s %s optimization (threshold: %s%%).',
                count($offenders),
                $total,
                Str::plural('image', $total),
                count($offenders) === 1 ? 'needs' : 'need',
                $percent,
            ));
        } else {
            $this->info($total === 1
                ? "The 1 image is within the {$percent}% threshold."
                : "All {$total} images are within the {$percent}% threshold.");
        }

        if ($failed !== []) {
            $this->newLine();
            $this->error(sprintf('%d %s could not be checked:', count($failed), Str::plural('file', count($failed))));

            foreach ($failed as $row) {
                $this->line("  <fg=red>{$row['file']}</>: {$row['error']}");
            }
        }

        if ($baselineSkipped > 0) {
            $this->line($this->baselineSkippedLine($baselineSkipped));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $offenders
     * @param  list<array<string, mixed>>  $failed
     * @param  list<string>  $fixed
     */
    private function emitJson(array $offenders, array $failed, int $total, float $threshold, int $baselineSkipped, array $fixed = [], int $keptSkips = 0): void
    {
        $this->printJson([
            'threshold' => $threshold,
            'total' => $total,
            'needs_optimization' => count($offenders),
            'files' => $offenders,
            'failed' => $failed,
            'baseline_skipped' => $baselineSkipped,
        ] + ($this->option('fix') ? ['fixed' => $fixed] : [])
            + ($this->option('skips-from') === null ? [] : ['kept_skips' => $keptSkips]));
    }
}
