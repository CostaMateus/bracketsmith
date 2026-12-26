<?php

namespace BracketSmith\Import;

/** @internal */
final class StrictJson
{
    public static function decode(string $source, int $depth = 64, bool $strictNumbers = false)
    {
        $value = json_decode($source, false, $depth, JSON_THROW_ON_ERROR);
        // json_decode accepts duplicate member names. Walk the validated grammar
        // without regex backtracking or reinterpreting the values.
        $offset = 0;
        self::walk($source, $offset, $strictNumbers);
        return $value;
    }

    private static function next(string $source, int &$offset): string
    {
        $offset += strspn($source, " \t\r\n", $offset);
        return $source[ $offset ] ?? '';
    }

    private static function quoted(string $source, int &$offset): string
    {
        $start = $offset++;
        while ($offset < strlen($source)) {
            $c = $source[ $offset++ ];
            if ($c === '\\')
                $offset++;
            elseif ($c === '"')
                return json_decode(substr($source, $start, $offset - $start), true, 64, JSON_THROW_ON_ERROR);
        }
        throw new \InvalidArgumentException('Invalid JSON string.');
    }

    private static function walk(string $source, int &$offset, bool $strictNumbers): void
    {
        $token = self::next($source, $offset);
        if ($token === '{') {
            $offset++;
            $seen = [];
            if (self::next($source, $offset) === '}') {
                $offset++;
                return;
            }
            do {
                self::next($source, $offset);
                $key = self::quoted($source, $offset);
                if (isset($seen[ "\0" . $key ]))
                    throw new \InvalidArgumentException('Duplicate JSON member.');
                $seen[ "\0" . $key ] = true;
                self::next($source, $offset);
                $offset++; // colon
                self::walk($source, $offset, $strictNumbers);
                $delimiter = self::next($source, $offset);
                $offset++;
            } while ($delimiter === ',');
        } elseif ($token === '[') {
            $offset++;
            if (self::next($source, $offset) === ']') {
                $offset++;
                return;
            }
            do {
                self::walk($source, $offset, $strictNumbers);
                $delimiter = self::next($source, $offset);
                $offset++;
            } while ($delimiter === ',');
        } elseif ($token === '"')
            self::quoted($source, $offset);
        else {
            $length = strcspn($source, " \t\r\n,]}", $offset);
            if ($strictNumbers && ($token === '-' || ($token >= '0' && $token <= '9'))) {
                $literal = substr($source, $offset, $length);
                $number = json_decode($literal, true, 32, JSON_THROW_ON_ERROR);
                if (is_float($number) && (!is_finite($number) || strpbrk($literal, '.eE') === false || ($number == 0.0 && preg_match('/[1-9]/', preg_split('/[eE]/', $literal, 2)[ 0 ]))))
                    throw new \InvalidArgumentException('Unrepresentable JSON number.');
            }
            $offset += $length;
        }
    }
}
