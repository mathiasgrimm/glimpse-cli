<?php

namespace MathiasGrimm\GlimpseCli\Commands;

use MathiasGrimm\GlimpseCli\Commands\Concerns\UpdatesBaseline;
use MathiasGrimm\GlimpseCli\Support\ScoreReport;
use MathiasGrimm\GlimpsePhp\Client;

class OptimizeCommand extends GlimpseCommand
{
    use UpdatesBaseline;

    protected $signature = 'optimize
        {input : Path to the image, or - for stdin}
        {--quality= : Re-encode quality 1-100 (omit for the lossless optimizer chain)}
        {--o|output= : Output path, or - for stdout}
        {--i|in-place : Write the result over the input file}
        {--json : Print the result metadata as JSON}
        {--force : Overwrite the output file if it exists}';

    protected $description = 'Optimize an image, keeping its format';

    public function handle(Client $client, ScoreReport $scores): int
    {
        return $this->runGuarded(function () use ($client, $scores) {
            $input = $this->inputArgument();
            $output = $this->resolveOutput($input);
            $quality = $this->intOption('quality');

            $bytes = $this->readImage($input);
            $result = $this->imageWithRetry(fn () => $client->optimize($bytes, $quality));

            $path = $this->writeResult($input, $output, 'optimized', $result);
            $scores->add($path, $bytes, $result);
            $this->recordInBaseline($input, $path);
            $this->emit($result, $path);

            return self::SUCCESS;
        });
    }
}
