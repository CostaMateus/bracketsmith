<?php

namespace BracketSmith\Import;

use BracketSmith\Preset\Presets;
use BracketSmith\Reporting\ExecutionReport;
use InvalidArgumentException;
use stdClass;

/** @internal */
final class Importer
{
    private const LIMIT = 1048576;

    public static function execute(string $command, string $path, bool $allowRisky, ?string $target, ExecutionReport $report): array
    {
        $result = [ 'candidate' => null, 'source' => ExecutionReport::path($path)[ 'path' ], 'validation' => 'failed',
            'omissions' => [], 'disabledRiskyRules' => (object) [] ];
        try {
            $source = self::read($path);
        } catch (\Throwable $e) {
            $report->diagnostic('error', 'PATH_REJECTED', 'Cannot read a supported regular import file inside the project root.', $path);
            return $result;
        }
        try {
            $catalog = Presets::catalog();
            $sourceRisk = null;
            if ($command === 'import-pint') {
                $data = self::object(StrictJson::decode($source));
                self::keys($data, [ 'preset', 'rules', 'exclude', 'notName', 'notPath', 'name', 'path' ]);
                if (($data->preset ?? 'laravel') !== 'laravel' || (property_exists($data, 'preset') && !is_string($data->preset)))
                    throw new InvalidArgumentException('Only the Laravel preset from Pint 1.32.4 is supported.');
                $base = self::object(StrictJson::decode(file_get_contents(dirname(__DIR__, 2) . '/resources/pint-laravel-1.32.4.json')));
                $overrides = property_exists($data, 'rules') ? self::object($data->rules) : new stdClass();
                $rules = array_replace(self::normalize($base, $catalog), self::normalize($overrides, $catalog));
                foreach ([ 'exclude', 'notName', 'notPath', 'name', 'path' ] as $key)
                    if (property_exists($data, $key)) {
                        if (!is_array($data->$key) || count(array_filter($data->$key, static fn($v) => !is_string($v))) > 0)
                            throw new InvalidArgumentException('Invalid Pint file selector.');
                        $result[ 'omissions' ][] = $key;
                        $report->diagnostic('warning', 'IMPORT_SELECTION_OMITTED', 'Pint selector not translated: ' . $key);
                    }
            } else {
                if (substr(ltrim($source), 0, 1) === '{') {
                    $data = self::object(StrictJson::decode($source));
                    self::keys($data, [ 'rules', 'riskyAllowed' ]);
                    $rules = self::normalize(self::object($data->rules ?? null), $catalog);
                    if (property_exists($data, 'riskyAllowed') && !is_bool($data->riskyAllowed))
                        throw new InvalidArgumentException('Invalid riskyAllowed type.');
                    $sourceRisk = $data->riskyAllowed ?? null;
                } else {
                    [ $data, $sourceRisk ] = StaticPhpConfig::parse($source);
                    $rules = self::normalize($data, $catalog);
                }
            }
            $rules = array_replace(array_fill_keys(array_keys($catalog[ 'rules' ]), false), $rules);
            ksort($rules, SORT_STRING);
            $disabled = [];
            foreach ($catalog[ 'risky' ] as $name)
                if ($rules[ $name ] !== false) {
                    if ($allowRisky && $sourceRisk === false)
                        throw new InvalidArgumentException('Source forbids active risky rules.');
                    if (!$allowRisky) {
                        $disabled[ $name ] = $rules[ $name ];
                        $rules[ $name ] = false;
                        $report->diagnostic('warning', 'IMPORT_RISK_DISABLED', 'Risky rule disabled: ' . $name);
                    }
                }
            $format = [ 'mode' => 'full', 'preset' => 'bracketsmith', 'allowRisky' => $allowRisky, 'rules' => (object) $rules ];
            if ($target !== null)
                $format[ 'targetPhp' ] = $target;
            Presets::resolve($format);
            $result[ 'disabledRiskyRules' ] = (object) $disabled;
            $candidate = [ 'include' => [], 'format' => $format ];
            $encoded = json_encode($candidate, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $result[ 'candidate' ] = $candidate;
            $result[ 'validation' ] = count(array_filter($rules, static fn($value) => is_object($value))) ? 'pending_engine_validation' : 'structural';
            if ($result[ 'validation' ] === 'pending_engine_validation')
                $report->diagnostic('warning', 'IMPORT_ENGINE_VALIDATION_REQUIRED', 'Verify rule options with the supported engine in an isolated project.');
            $report->diagnostic('info', 'IMPORT_SELECT_FILES', 'Candidate contains no file selection. Review scope and verify with Full --check before adoption.');
            if (!$report->json)
                echo $encoded . "\n";
            return $result;
        } catch (\Throwable $e) {
            $code = $e instanceof \JsonException || $e instanceof \ParseError ? 'IMPORT_INVALID' : 'IMPORT_UNSUPPORTED';
            // Never interpolate source text, PHP parser output or untrusted rule names.
            $report->diagnostic('error', $code, 'Invalid or unsupported configuration; use explicit supported rules and review the documented import subset.');
            return $result;
        }
    }

    private static function read(string $path): string
    {
        $root = realpath(getcwd());
        $absolute = realpath($path);
        if ($root === false || $absolute === false || !is_file($absolute))
            throw new InvalidArgumentException('Invalid import file.');
        $win = DIRECTORY_SEPARATOR === '\\';
        $normalize = static fn(string $value): string => DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $value) : $value;
        $root = rtrim($normalize($root), '/') . '/';
        $absolute = $normalize($absolute);
        if (($win ? strncasecmp($absolute, $root, strlen($root)) : strncmp($absolute, $root, strlen($root))) !== 0)
            throw new InvalidArgumentException('Outside root.');
        $relative = substr($absolute, strlen($root));
        $lower = strtolower('/' . $relative . '/');
        foreach ([ '/.git/', '/vendor/', '/node_modules/', '/storage/', '/bootstrap/cache/' ] as $protected)
            if (strpos($lower, $protected) !== false)
                throw new InvalidArgumentException('Protected path.');
        $spelling = $normalize($path);
        if (!preg_match($win ? '~^(?:[A-Za-z]:/|//)~' : '~^/~', $spelling))
            $spelling = $root . $spelling;
        $prefix = $win ? strncasecmp($spelling, $root, strlen($root)) : strncmp($spelling, $root, strlen($root));
        if ($prefix !== 0)
            throw new InvalidArgumentException('Outside root.');
        $walk = rtrim($root, '/');
        foreach (explode('/', substr($spelling, strlen($root))) as $part) {
            if ($part === '' || $part === '.')
                continue;
            if ($part === '..')
                throw new InvalidArgumentException('Parent traversal is not supported.');
            $walk .= '/' . $part;
            if (is_link($walk))
                throw new InvalidArgumentException('Symlink import path.');
        }
        // Reject junctions/reparse points that realpath resolves differently even
        // when PHP does not identify them as symbolic links.
        if (($win ? strcasecmp($walk, $absolute) : strcmp($walk, $absolute)) !== 0)
            throw new InvalidArgumentException('Non-canonical import path.');
        $before = @lstat($absolute);
        if (!$before || ($before[ 'mode' ] & 0170000) !== 0100000)
            throw new InvalidArgumentException('Invalid file identity.');
        $handle = @fopen($absolute, 'rb');
        if ($handle === false)
            throw new InvalidArgumentException('Unreadable input.');
        try {
            $stat = fstat($handle);
            clearstatcache(true, $absolute);
            $after = @lstat($absolute);
            $canonical = realpath($absolute);
            if (!$stat || !$after || $canonical === false || $normalize($canonical) !== $absolute ||
                $stat[ 'dev' ] !== $before[ 'dev' ] || $stat[ 'ino' ] !== $before[ 'ino' ] ||
                $stat[ 'dev' ] !== $after[ 'dev' ] || $stat[ 'ino' ] !== $after[ 'ino' ] ||
                $stat[ 'size' ] > self::LIMIT || ($stat[ 'mode' ] & 0170000) !== 0100000 || ($after[ 'mode' ] & 0170000) !== 0100000)
                throw new InvalidArgumentException('Invalid file.');
            $source = stream_get_contents($handle, self::LIMIT + 1);
            if ($source === false || strlen($source) > self::LIMIT)
                throw new InvalidArgumentException('Import size limit.');
            return $source;
        } finally {
            fclose($handle);
        }
    }

    private static function object($value): stdClass
    {
        if (!$value instanceof stdClass)
            throw new InvalidArgumentException('Expected object.');
        return $value;
    }

    private static function keys(stdClass $value, array $allowed): void
    {
        if (array_diff(array_keys((array) $value), $allowed))
            throw new InvalidArgumentException('Unknown configuration property.');
    }

    private static function normalize(stdClass $input, array $catalog): array
    {
        $result = [];
        foreach ($input as $name => $value) {
            $replacement = Presets::aliases()[ $name ] ?? $name;
            if (!is_bool($value) && !$value instanceof stdClass)
                throw new InvalidArgumentException('Invalid rule options.');
            if ($name !== $replacement && !is_bool($value))
                throw new InvalidArgumentException('Deprecated rule has unsupported option translation.');
            if (!array_key_exists($replacement, $catalog[ 'rules' ]))
                throw new InvalidArgumentException('Unsupported rule.');
            if (array_key_exists($replacement, $result) && json_encode($result[ $replacement ], JSON_THROW_ON_ERROR) !== json_encode($value, JSON_THROW_ON_ERROR))
                throw new InvalidArgumentException('Conflicting rules.');
            $result[ $replacement ] = $value;
        }
        return $result;
    }
}
