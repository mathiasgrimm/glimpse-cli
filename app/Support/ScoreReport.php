<?php

namespace MathiasGrimm\GlimpseCli\Support;

use MathiasGrimm\GlimpsePhp\ApiException;
use MathiasGrimm\GlimpsePhp\ImageResult;

/**
 * The quality scores of the images that a run optimized, for tools that show
 * them. The two hashes tell which bytes a score is about. The name is for
 * people: bytes that are not valid UTF-8 are replaced in it.
 */
class ScoreReport
{
    /** @var resource|null */
    private $handle = null;

    private string $file = '';

    /** @var array<string, array{before: string, after: string, ssimulacra2: float|null, psnr: float|null}> */
    private array $scores = [];

    /**
     * Create the file before any image changes, so that a path that cannot
     * be written stops the run early. It never replaces a file, and stays
     * open, so that the scores cannot end up in another one. It is empty
     * until the run is over.
     */
    public function start(string $file): void
    {
        $handle = @fopen($file, 'x');

        if ($handle === false) {
            throw file_exists($file)
                ? new ProtectedFileException("The report {$file} already exists.", $file)
                : new ApiException("Could not write the report {$file}.");
        }

        $this->handle = $handle;
        $this->file = $file;
        $this->scores = [];
    }

    /**
     * Remember the scores of an image that was just written. Does nothing
     * without a report.
     */
    public function add(string $path, string $before, ImageResult $result): void
    {
        if ($this->handle === null) {
            return;
        }

        $this->scores[$path] = [
            'before' => hash('sha256', $before),
            'after' => hash('sha256', $result->bytes),
            'ssimulacra2' => $result->ssimulacra2,
            'psnr' => $result->psnr,
        ];
    }

    /**
     * An image that no longer has the scored bytes is left out: two names
     * can lead to the same file, and the last write wins.
     *
     * @param  array<string, string>  $paths  The path of each image, by its reported name.
     */
    public function finish(array $paths): void
    {
        if ($this->handle === null) {
            return;
        }

        $images = [];

        foreach ($paths as $name => $path) {
            $path = Paths::normalize($path);

            if (isset($this->scores[$path]) && @hash_file('sha256', $path) === $this->scores[$path]['after']) {
                $images[] = ['file' => (string) $name] + $this->scores[$path];
            }
        }

        $json = json_encode(
            ['version' => 1, 'images' => $images],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        ).PHP_EOL;

        $written = @fwrite($this->handle, $json) === strlen($json);

        if (! $this->close() || ! $written) {
            throw new ApiException("Could not write the report {$this->file}.");
        }
    }

    /**
     * End the report, also when the run failed: a later command must not
     * write into it.
     */
    public function close(): bool
    {
        $closed = $this->handle === null || @fclose($this->handle);
        $this->handle = null;

        return $closed;
    }
}
