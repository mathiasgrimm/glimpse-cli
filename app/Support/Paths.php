<?php

namespace MathiasGrimm\GlimpseCli\Support;

use InvalidArgumentException;

/**
 * Path helpers for the working-directory anchor shared by the baseline
 * and the ignore file: glimpse reads both from the directory it is run
 * from, the way composer, phpunit, and phpstan resolve their config, and
 * keys every entry relative to it. Directory separators are normalized to
 * forward slashes so keys match across platforms.
 */
final class Paths
{
    /**
     * The path with forward slashes as its directory separators. Only
     * Windows separates directories with a backslash. Everywhere else a
     * backslash is an ordinary character in a file name, so replacing it
     * would name a different file: assets\photo.png is not
     * assets/photo.png. Every rewrite of separators goes through here.
     */
    public static function normalize(string $path, string $separator = DIRECTORY_SEPARATOR): string
    {
        return $separator === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    /**
     * The directory whose baseline and ignore file govern this run:
     * always the current working directory. No upward search, so a file
     * elsewhere can never capture a scan or a write; run glimpse from the
     * project root to use the project's configuration.
     */
    public static function root(): string
    {
        return rtrim(self::normalize((string) getcwd()), '/');
    }

    /**
     * The canonical form of a directory: its realpath with separators
     * normalized to forward slashes, or the given path minus any trailing
     * slash when it cannot be resolved. Must match root()'s normalization
     * exactly, or the root-equality check in keyPrefix() misfires.
     */
    public static function canonical(string $dir): string
    {
        $real = realpath($dir);

        return $real === false
            ? rtrim(self::normalize($dir), '/')
            : self::normalize($real);
    }

    /**
     * Whether two paths lead to one file on disk, however they are spelled:
     * through a link, or in another letter case on a disk that ignores case.
     * Null when the disk cannot tell, because a path does not resolve or the
     * file system has no inode numbers. Compare with === so that an unknown
     * answer never counts as the one that overwrites or deletes something.
     */
    public static function sameFile(string $first, string $second): ?bool
    {
        clearstatcache(true);

        $firstReal = realpath($first);
        $secondReal = realpath($second);

        if ($firstReal === false || $secondReal === false) {
            return null;
        }

        if ($firstReal === $secondReal) {
            return true;
        }

        $firstStat = @stat($firstReal);
        $secondStat = @stat($secondReal);

        if ($firstStat === false || $secondStat === false || $firstStat['ino'] === 0 || $secondStat['ino'] === 0) {
            return null;
        }

        return $firstStat['dev'] === $secondStat['dev'] && $firstStat['ino'] === $secondStat['ino'];
    }

    /**
     * Whether an open stream, like STDOUT, leads into the regular file at
     * the path. A closed stream or one that cannot be examined leads
     * nowhere, and a terminal, a pipe or a device is not a file.
     */
    public static function isOpenAs(string $path, mixed $stream): bool
    {
        clearstatcache(true);

        // macOS resolves a path like /dev/stdout to /dev/fd/N and reports
        // another device number for the file there, so the descriptor itself
        // is examined.
        $descriptor = preg_match('#^/dev/fd/(\d+)$#D', (string) realpath($path), $matches) === 1
            ? @fopen("php://fd/{$matches[1]}", 'r')
            : false;

        $file = $descriptor === false ? @stat($path) : fstat($descriptor);
        $open = is_resource($stream) ? @fstat($stream) : false;

        return $file !== false && $open !== false && $file['ino'] !== 0
            && ($file['mode'] & 0170000) === 0100000
            && $file['dev'] === $open['dev'] && $file['ino'] === $open['ino'];
    }

    /**
     * Whether the path names an open descriptor of a process, like
     * /dev/stdout or /dev/fd/3, directly or through links. The disk reports
     * whatever the descriptor is connected to, so one that is redirected
     * into a file looks like a regular file. The links are followed one by
     * one because Linux resolves such a path all the way to that file.
     */
    public static function isDescriptor(string $path): bool
    {
        for ($hops = 0; $hops < 40; $hops++) {
            $directory = rtrim(self::canonical(dirname($path)), '/');
            $path = $directory.'/'.basename($path);

            if (preg_match('#^/dev/(std(in|out|err)|fd/\d+)$|^/proc/(self|thread-self|\d+(/task/\d+)?)/fd/\d+$#D', $path) === 1) {
                return true;
            }

            $target = is_link($path) ? @readlink($path) : false;

            if ($target === false) {
                return false;
            }

            $path = str_starts_with($target, '/') ? $target : $directory.'/'.$target;
        }

        return false;
    }

    /**
     * Whether the path lies strictly inside the directory. Both are
     * expected to be canonical absolute paths; separators are normalized
     * before comparing.
     */
    public static function contains(string $directory, string $path): bool
    {
        $directory = rtrim(self::normalize($directory), '/');
        $path = self::normalize($path);

        return $directory !== '' && str_starts_with($path, $directory.'/');
    }

    /**
     * The path of a file relative to a directory that contains it. A path
     * outside the directory throws: a blind substr would silently produce
     * a wrong key (and a sibling like /scan/rootbeer under /scan/root a
     * mangled one), quietly corrupting the baseline instead of surfacing
     * the caller's bug.
     */
    public static function relativePath(string $directory, string $path): string
    {
        $directory = self::normalize($directory);
        $path = self::normalize($path);
        $base = rtrim($directory, '/');

        if ($base !== '' && ! str_starts_with($path, $base.'/')) {
            throw new InvalidArgumentException("{$path} is not inside {$directory}.");
        }

        return ltrim(substr($path, strlen($base)), '/');
    }

    /**
     * The key prefix that maps scan-relative paths to root-relative keys,
     * e.g. 'assets/' when scanning <root>/assets. Empty when the scan
     * directory is the root itself, null when it lies outside the root:
     * its files cannot have root-relative keys, so neither the baseline
     * nor the ignore file applies to them.
     */
    public static function keyPrefix(string $root, string $dir): ?string
    {
        $real = self::canonical($dir);

        if ($real === $root) {
            return '';
        }

        return self::contains($root, $real)
            ? self::relativePath($root, $real).'/'
            : null;
    }
}
