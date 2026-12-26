<?php

namespace BracketSmith\Extension;

use BracketSmith\Pipeline\Process;

/** @internal Explicit local path snapshots, never following an ambiguous component. */
final class SafePath
{
    public static function root(string $root): string
    {
        $root = self::normalize($root);
        if (!self::absolute($root))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        return self::inspect(preg_match('~^[A-Za-z]:/$~D', $root) ? $root : (rtrim($root, '/') ?: '/'), false);
    }

    /** The operating system's current directory may use an alias (for example Windows 8.3). */
    public static function cwd(): string
    {
        $directory = getcwd();
        $canonical = $directory === false ? false : realpath($directory);
        if ($canonical === false)
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        return self::root($canonical);
    }

    private static function normalize(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
    }

    private static function absolute(string $path): bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? (bool) preg_match('~^[A-Za-z]:/~D', $path) : strpos($path, '/') === 0;
    }

    public static function localInput(string $path): void
    {
        $normalized = self::normalize($path);
        $rest = DIRECTORY_SEPARATOR === '\\' && preg_match('~^[A-Za-z]:/~D', $normalized) ? substr($normalized, 2) : $normalized;
        if ($rest === '' || strpos($rest, ':') !== false || strpos($rest, '//') === 0 ||
            !preg_match('//u', $rest) || preg_match('/\p{Cc}|\p{Cf}/u', $rest))
            throw new ExtensionFailure('PATH_REJECTED');
    }

    private static function segment(string $part): bool
    {
        return $part !== '' && $part !== '.' && $part !== '..' &&
            preg_match('//u', $part) && !preg_match('/[\x00-\x1f\x7f<>:"|?*\\\\]|\p{Cc}|\p{Cf}/u', $part) &&
            !preg_match('/[. ]$/D', $part) &&
            !preg_match('/^(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)/iuD', $part);
    }

    private static function inspect(string $absolute, bool $file): string
    {
        if (!self::absolute($absolute))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        $windows = DIRECTORY_SEPARATOR === '\\';
        $prefix = $windows ? substr($absolute, 0, 3) : '/';
        $parts = explode('/', substr($absolute, strlen($prefix)));
        if ($parts === [ '' ])
            $parts = [];
        if ($file && !$parts)
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        $path = $prefix;
        foreach ($parts as $i => $part) {
            if (!self::segment($part))
                throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
            $path = rtrim($path, '/') . '/' . $part;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            $expected = $file && $i === count($parts) - 1 ? 0100000 : 0040000;
            if ($stat === false || is_link($path) || ($stat[ 'mode' ] & 0170000) !== $expected ||
                (!$windows && $expected === 0100000 && $stat[ 'nlink' ] !== 1))
                throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        }
        $canonical = realpath($absolute);
        if ($canonical === false || ($windows ? strcasecmp(self::normalize($canonical), $absolute) !== 0 : $canonical !== $absolute))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        if ($windows)
            self::windowsIdentity($absolute, $file);
        return $canonical;
    }

    public static function windowsIdentity(string $path, bool $file): string
    {
        $system = getenv('SystemRoot') ?: '';
        $binary = preg_match('~^[A-Za-z]:[\\\\/]Windows$~iD', $system)
            ? realpath($system . '/System32/WindowsPowerShell/v1.0/powershell.exe') : false;
        if (!$binary || !is_file($binary))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        try {
            $proof = trim(Process::run([ $binary, '-NoLogo', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'RemoteSigned',
                '-File', dirname(__DIR__, 2) . '/resources/path-identity.ps1', '-Path', $path, '-Kind', $file ? 'file' : 'directory' ],
                sys_get_temp_dir(), 20));
            if (preg_match('/^[0-9A-F]+:[0-9A-F]+:[0-9A-F]+$/D', $proof))
                return $proof;
        } catch (\Throwable $error) {
            // An unavailable native proof is not an excuse to downgrade.
        }
        throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
    }

    public static function file(string $root, string $path, string $suffix, bool $relativeOnly = false): string
    {
        if ($relativeOnly && (strpos($path, '\\') !== false || self::absolute($path)))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        $path = self::normalize($path);
        $base = rtrim(self::normalize($root), '/') . '/';
        if (self::absolute($path)) {
            $same = DIRECTORY_SEPARATOR === '\\' ? strncasecmp($path, $base, strlen($base)) : strncmp($path, $base, strlen($base));
            if ($same !== 0)
                throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
            $path = substr($path, strlen($base));
        }
        if (preg_match('~(?:^|/)(?:\.git|vendor|node_modules|storage)(?:/|$)|(?:^|/)bootstrap/cache(?:/|$)~i', $path) ||
            substr($path, -strlen($suffix)) !== $suffix ||
            ($suffix === '.php' && preg_match('/\.blade\.php$/iD', $path)))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        return self::inspect($base . $path, true);
    }

    public static function filename(string $filename): void
    {
        if (!self::segment($filename) || strpos($filename, '/') !== false ||
            substr($filename, -4) !== '.php' || preg_match('/\.blade\.php$/iD', $filename))
            throw new ExtensionFailure('INVALID_ARGUMENT');
    }

    public static function read(string $path, int $limit, string $limitCode): array
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        $native = DIRECTORY_SEPARATOR === '\\' ? self::windowsIdentity($path, true) : null;
        if ($before === false || ($before[ 'mode' ] & 0170000) !== 0100000 || $before[ 'nlink' ] !== 1 || is_link($path))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        if ($before[ 'size' ] > $limit)
            throw new ExtensionFailure($limitCode);
        $handle = @fopen($path, 'rb');
        if (!$handle)
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        try {
            $opened = fstat($handle);
            $content = stream_get_contents($handle, $limit + 1);
            $after = fstat($handle);
        } finally {
            fclose($handle);
        }
        if ($content === false || strlen($content) > $limit)
            throw new ExtensionFailure($limitCode);
        clearstatcache(true, $path);
        $current = @lstat($path);
        foreach ([ 'dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime' ] as $key)
            if (!$opened || !$after || !$current || $before[ $key ] !== $opened[ $key ] || $before[ $key ] !== $after[ $key ] || $before[ $key ] !== $current[ $key ])
                throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        if (strlen($content) !== $before[ 'size' ] || ($native !== null && self::windowsIdentity($path, true) !== $native))
            throw new ExtensionFailure('EXTENSION_UNSAFE_PATH');
        if ($native !== null)
            $before[ '_nativeIdentity' ] = $native;
        return [ $content, $before ];
    }
}
