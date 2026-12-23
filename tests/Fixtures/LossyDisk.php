<?php

namespace Tests\Fixtures;

/**
 * A disk that accepts writes to one file, reports them as done and keeps
 * nothing, the way a network disk can when the error only shows up later.
 * It stands in for PHP's own file:// handling between mount() and unmount(),
 * and passes everything else through.
 */
final class LossyDisk
{
    private static string $name = '';

    private static int $losses = 0;

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $handle;

    private bool $loses = false;

    /**
     * Lose the next writes to the file with this name; every later one is kept.
     */
    public static function mount(string $name, int $losses = 1): void
    {
        self::$name = $name;
        self::$losses = $losses;
        self::enable();
    }

    public static function unmount(): void
    {
        self::$losses = 0;
        @stream_wrapper_restore('file');
    }

    private static function enable(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    private static function native(callable $call): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $call();
        } finally {
            self::enable();
        }
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->loses = self::$losses > 0 && basename($path) === self::$name && strpbrk($mode, 'waxc+') !== false;
        $this->handle = self::native(fn () => @fopen($path, $mode)) ?: null;

        if ($this->handle !== null && $this->loses) {
            self::$losses--;
        }

        return $this->handle !== null;
    }

    public function stream_write(string $data): int
    {
        return $this->loses ? strlen($data) : (int) fwrite($this->handle, $data);
    }

    public function stream_read(int $count): string
    {
        return (string) fread($this->handle, $count);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_set_option(): bool
    {
        return false;
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(fn () => ($flags & STREAM_URL_STAT_LINK) !== 0 ? @lstat($path) : @stat($path));
    }

    public function unlink(string $path): bool
    {
        return self::native(fn () => @unlink($path));
    }
}
