<?php

namespace MathiasGrimm\GlimpseCli\Commands;

use LaravelZero\Framework\Commands\Command;
use MathiasGrimm\GlimpseCli\Commands\Concerns\GuardsApiErrors;
use MathiasGrimm\GlimpseCli\Commands\Concerns\RetriesImageCalls;
use MathiasGrimm\GlimpseCli\Glimpse\Config;
use MathiasGrimm\GlimpseCli\Support\Paths;
use MathiasGrimm\GlimpseCli\Support\ProtectedFileException;
use MathiasGrimm\GlimpsePhp\ApiException;
use MathiasGrimm\GlimpsePhp\ImageResult;
use MathiasGrimm\GlimpsePhp\ScoreStatus;
use Symfony\Component\Console\Output\OutputInterface;

abstract class GlimpseCommand extends Command
{
    use GuardsApiErrors;
    use RetriesImageCalls;

    protected const MAX_INPUT_BYTES = 15 * 1024 * 1024;

    protected function rejectPublicToken(): void
    {
        if (app(Config::class)->usingPublicToken()) {
            throw new ApiException('Personal usage requires your own token. Run `glimpse auth` or set GLIMPSE_TOKEN.');
        }
    }

    protected function inputArgument(): string
    {
        $input = $this->argument('input');

        return is_string($input) ? $input : '';
    }

    /**
     * Read the input image bytes. The size limit mirrors the API's upload
     * cap; commands that never upload the bytes (analyze) disable it.
     */
    protected function readImage(string $path, bool $limitBytes = true): string
    {
        if ($path === '-') {
            $bytes = (string) stream_get_contents(STDIN);
        } else {
            if (! is_file($path)) {
                throw new ApiException("File not found: {$path}");
            }

            $bytes = (string) file_get_contents($path);
        }

        if ($bytes === '') {
            throw new ApiException('The input image is empty.');
        }

        if ($limitBytes && strlen($bytes) > self::MAX_INPUT_BYTES) {
            throw new ApiException('The image exceeds the 15 MiB limit.');
        }

        return $bytes;
    }

    /**
     * Resolve the final output path, write the result to it, and remove the
     * original when an in-place write went to another file. An in-place
     * result that resolves to the input file itself, whatever the two paths
     * look like, is written to the input as it was given.
     */
    protected function writeResult(string $input, ?string $output, ?string $suffix, ImageResult $result): string
    {
        $path = $output ?? $this->defaultOutputPath($input, $this->inPlace() ? null : $suffix, $result->format);

        if ($path === '-') {
            fwrite(STDOUT, $result->bytes);

            return $path;
        }

        if ($this->inPlace() && Paths::sameFile($input, $path) === true) {
            $this->writeImage($input, $result->bytes);

            return $input;
        }

        $this->refuseExistingTarget($path);
        $isNew = ! file_exists($path);
        $this->writeImage($path, $result->bytes);

        if ($this->inPlace() && $this->isLeftover($input, $path, $isNew, $result->bytes) && ! @unlink($input)) {
            throw new ApiException("Wrote {$path}, but could not remove {$input}.");
        }

        return $path;
    }

    /**
     * Whether the input is certainly another file than the one the result
     * was just written to. Some disks number a file by its name, so two
     * names of one file look like two files. Such a file was there before
     * the write and now reads as the result, which is why an input with that
     * content only counts as a leftover when the result got a new file.
     */
    private function isLeftover(string $input, string $path, bool $isNew, string $bytes): bool
    {
        if (Paths::sameFile($input, $path) !== false) {
            return false;
        }

        $content = $isNew ? null : @file_get_contents($input);

        return $content !== false && $content !== $bytes;
    }

    protected function refuseExistingTarget(string $path): void
    {
        if (file_exists($path) && ! $this->option('force')) {
            throw new ProtectedFileException("{$path} already exists. Use --force to overwrite.", $path);
        }
    }

    /**
     * Write the image bytes, or throw with the disk as it was before. The
     * file is written through rather than swapped for a new one, so links,
     * the owner and the permissions survive. Opening it for writing empties
     * it first, so its content is copied aside before that. The write only
     * counts once the file reads back as the image: some errors show up
     * late, and a write to a device can succeed without keeping anything.
     *
     * An explicit output may also be a pipe, a device or a descriptor of
     * this process, like /dev/stdout. Those cannot be copied or read back,
     * so they are just written to. An in-place result must end up in a real
     * file, because the input may be removed for it.
     */
    private function writeImage(string $path, string $bytes): void
    {
        $exists = file_exists($path);
        $isStream = Paths::isDescriptor($path) || ($exists && ! is_file($path));

        if ($isStream && $this->inPlace()) {
            throw new ApiException("Could not write {$path}: it is not a regular file.");
        }

        if ($this->inPlace()) {
            $this->refuseOwnOutput($path);
        }

        $backup = $exists && ! $isStream ? $this->backUp($path) : null;

        if (@file_put_contents($path, $bytes) === strlen($bytes)
            && ($isStream || (! $this->inPlace() && ! is_file($path)) || @file_get_contents($path) === $bytes)) {
            if ($backup !== null) {
                @unlink($backup);
            }

            return;
        }

        if ($backup !== null) {
            $this->restore($path, $backup);
        } elseif (! $exists && ($partial = realpath($path)) !== false) {
            @unlink($partial);
        }

        throw new ApiException("Could not write {$path}.");
    }

    /**
     * Refuse a target that the shell redirected this command's own output
     * into: the messages would land in the image after it was verified.
     */
    private function refuseOwnOutput(string $path): void
    {
        if (Paths::isOpenAs($path, STDOUT) || Paths::isOpenAs($path, STDERR)) {
            throw new ProtectedFileException("Could not write {$path}: the output of this command goes to the same file. Redirect it somewhere else.", $path);
        }
    }

    /**
     * Copy the file to a private temporary one next to it, or in the
     * system's temporary directory when its own directory is not writable.
     */
    private function backUp(string $path): string
    {
        $backup = @tempnam(dirname($path), '.glimpse-backup-');

        if ($backup !== false) {
            if (@copy($path, $backup) && @hash_file('xxh128', $backup) === @hash_file('xxh128', $path)) {
                return $backup;
            }

            @unlink($backup);
        }

        throw new ApiException("Could not write {$path}: backing up its current content failed.");
    }

    /**
     * Put the content back after a failed write. The backup is only removed
     * once the file holds that content again.
     */
    private function restore(string $path, string $backup): void
    {
        $hash = @hash_file('xxh128', $backup);

        if (@hash_file('xxh128', $path) !== $hash) {
            @copy($backup, $path);
        }

        if ($hash === false || @hash_file('xxh128', $path) !== $hash) {
            throw new ApiException("Could not write {$path}. Its previous content is in {$backup}.");
        }

        @unlink($backup);
    }

    /**
     * Resolve the --output option, failing fast on unusable combinations
     * before any bytes are uploaded.
     */
    protected function resolveOutput(string $input): ?string
    {
        $output = $this->option('output');
        $output = is_string($output) && $output !== '' ? $output : null;

        if ($this->inPlace()) {
            if ($output !== null) {
                throw new ApiException('--in-place cannot be combined with -o/--output.');
            }

            if ($input === '-') {
                throw new ApiException('--in-place cannot be used when reading from stdin.');
            }
        }

        if ($input === '-' && $output === null) {
            throw new ApiException('Provide -o/--output when reading from stdin.');
        }

        if ($output !== null && $output !== '-') {
            $this->refuseExistingTarget($output);
        }

        return $output;
    }

    protected function inPlace(): bool
    {
        return (bool) $this->option('in-place');
    }

    protected function defaultOutputPath(string $input, ?string $suffix, string $extension): string
    {
        $dir = dirname($input);
        $name = pathinfo($input, PATHINFO_FILENAME);

        $filename = implode('.', array_filter([$name, $suffix, $extension], fn ($part) => $part !== null && $part !== ''));

        return ($dir === '.' ? '' : $dir.'/').$filename;
    }

    protected function intOption(string $name): ?int
    {
        $value = $this->option($name);

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_numeric($value)) {
            throw new ApiException("The --{$name} option must be a number.");
        }

        return (int) $value;
    }

    /**
     * Print a --json document. It is written raw: the console formatter
     * would drop the backslash of a name like a\>b.png, which breaks the
     * JSON, and take <info> in a name for a style tag.
     */
    protected function printJson(mixed $document, int $flags = 0): void
    {
        $this->output->writeln((string) json_encode($document, $flags | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
    }

    protected function emit(ImageResult $result, string $path): void
    {
        if ($this->option('json')) {
            $payload = [
                'output' => $path,
                'format' => $result->format,
                'mime_type' => $result->mimeType,
                'size' => $result->size,
                'width' => $result->width,
                'height' => $result->height,
            ];

            $scores = [
                'psnr' => $result->psnr,
                'psnr_status' => $result->psnrStatus?->value,
                'ssimulacra2' => $result->ssimulacra2,
                'ssimulacra2_status' => $result->ssimulacra2Status?->value,
            ];

            $payload += $this->hasScoreStatus($result)
                ? $scores
                : array_filter($scores, fn (float|string|null $value): bool => $value !== null);

            $path === '-'
                ? fwrite(STDERR, json_encode($payload, JSON_UNESCAPED_SLASHES).PHP_EOL)
                : $this->printJson($payload);

            return;
        }

        $summary = sprintf(
            'Wrote %s (%s, %s, %dx%d%s)',
            $path === '-' ? 'stdout' : $path,
            $result->mimeType,
            $this->humanSize($result->size),
            $result->width,
            $result->height,
            $this->scoreSummary($result),
        );

        $path === '-' ? fwrite(STDERR, $summary.PHP_EOL) : $this->info($summary);
    }

    /**
     * Resize, thumbnail and older APIs send no status. Their output only has
     * the scores that are there.
     */
    private function hasScoreStatus(ImageResult $result): bool
    {
        return $result->psnrStatus !== null || $result->ssimulacra2Status !== null;
    }

    private function scoreSummary(ImageResult $result): string
    {
        // %.2F is locale-independent; %.2f would print a comma under some locales.
        $psnr = $result->psnr === null ? null : sprintf('%.2F dB', $result->psnr);
        $ssimulacra2 = $result->ssimulacra2 === null ? null : sprintf('%.2F', $result->ssimulacra2);

        if ($this->hasScoreStatus($result)) {
            $psnr = $this->describeScore($psnr, $result->psnrStatus, 'no loss');
            $ssimulacra2 = $this->describeScore($ssimulacra2, $result->ssimulacra2Status, '100.00');
        }

        return ($psnr === null ? '' : ", PSNR {$psnr}")
            .($ssimulacra2 === null ? '' : ", SSIMULACRA2 {$ssimulacra2}");
    }

    private function describeScore(?string $score, ?ScoreStatus $status, string $identical): string
    {
        return match ($status) {
            ScoreStatus::Identical => $identical,
            ScoreStatus::Unsupported => 'not supported',
            ScoreStatus::Failed => 'not measured',
            ScoreStatus::Measured, null => $score ?? 'not measured',
        };
    }

    protected function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 1).' MB';
    }
}
