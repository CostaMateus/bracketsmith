<?php

namespace BracketSmith\Configuration;

use BracketSmith\Extension\Catalog;

/** @internal Detect opt-in keys in oversized legacy-compatible configurations with bounded memory. */
final class ExtensionProbe
{
    public static function declared(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!$handle)
            throw new \InvalidArgumentException('Cannot read bracketsmith.json.');
        $stack = [];
        $last = $key = '';
        $quoted = $escaped = $capture = $keyPosition = $presetValue = false;
        $buffer = '';
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 8192);
                if ($chunk === false)
                    throw new \InvalidArgumentException('Cannot read bracketsmith.json.');
                $length = strlen($chunk);
                for ($i = 0; $i < $length; $i++) {
                    $c = $chunk[ $i ];
                    if ($quoted) {
                        if ($capture && strlen($buffer) <= 1024)
                            $buffer .= $c;
                        if ($escaped) {
                            $escaped = false;
                            continue;
                        }
                        if ($c === '\\') {
                            $escaped = true;
                            continue;
                        }
                        if ($c !== '"')
                            continue;
                        $quoted = false;
                        if ($capture && strlen($buffer) <= 1024) {
                            $value = json_decode($buffer);
                            if ($keyPosition) {
                                $key = is_string($value) ? $value : '';
                                if (count($stack) === 2 && in_array($key, [ 'extensions', 'customRules' ], true))
                                    return true;
                            } elseif ($presetValue && is_string($value) && Catalog::id($value))
                                return true;
                        } elseif ($keyPosition)
                            $key = '';
                        $last = '"';
                        continue;
                    }
                    if (strpos(" \t\r\n", $c) !== false)
                        continue;
                    $depth = count($stack);
                    $format = $depth === 2 && end($stack) === 'format';
                    if ($c === '"') {
                        $quoted = true;
                        $escaped = false;
                        $keyPosition = ($depth === 1 && end($stack) === '{' || $format) && in_array($last, [ '{', ',' ], true);
                        $presetValue = $format && $last === ':' && $key === 'preset';
                        $capture = $keyPosition || $presetValue;
                        $buffer = '"';
                    } elseif ($c === '{' || $c === '[') {
                        $stack[] = $c === '{' && $depth === 1 && end($stack) === '{' && $last === ':' && $key === 'format' ? 'format' : $c;
                        if (count($stack) > 512)
                            throw new \InvalidArgumentException('Configuration nesting limit exceeded.');
                        $last = $c;
                    } elseif ($c === '}' || $c === ']') {
                        array_pop($stack);
                        $last = $c;
                    } else
                        $last = $c;
                }
            }
            return false;
        } finally {
            fclose($handle);
        }
    }
}
