<?php

namespace MathiasGrimm\GlimpseCli\Support;

use MathiasGrimm\GlimpsePhp\ApiException;
use MathiasGrimm\GlimpsePhp\ImageResult;

/**
 * The quality scores of the images that a run optimized, for tools that show
 * them. Each entry carries the hash of both contents, so that a reader can
 * tell whether it is about the files at hand.
 */
class ScoreReport
{
    /** @var array<string, array{before: string, after: string, ssimulacra2: float|null, psnr: float|null}> */
    private array $scores = [];

    public function add(string $path, string $before, ImageResult $result): void
    {
        $this->scores[$path] = [
            'before' => hash('sha256', $before),
            'after' => hash('sha256', $result->bytes),
            'ssimulacra2' => $result->ssimulacra2,
            'psnr' => $result->psnr,
        ];
    }

    /**
     * Claim the file before any image changes, so that a path that cannot be
     * written stops the run early. An existing file is never replaced.
     */
    public function create(string $file): void
    {
        $handle = @fopen($file, 'x');

        if ($handle === false) {
            throw new ApiException(file_exists($file)
                ? "The report {$file} already exists."
                : "Could not write the report {$file}.");
        }

        fclose($handle);
        $this->write($file, []);
    }

    /**
     * @param  array<string, string>  $names  The name to report for each path.
     */
    public function write(string $file, array $names): void
    {
        $images = [];

        foreach ($names as $path => $name) {
            if (isset($this->scores[$path])) {
                $images[] = ['file' => $name] + $this->scores[$path];
            }
        }

        $json = json_encode(
            ['version' => 1, 'images' => $images],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ).PHP_EOL;

        if (@file_put_contents($file, $json) !== strlen($json)) {
            throw new ApiException("Could not write the report {$file}.");
        }
    }
}
