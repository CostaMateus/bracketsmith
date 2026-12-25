<?php

namespace BracketSmith\Import;

/** @internal */
final class StrictJson
{
    public static function decode(string $source)
    {
        $value = json_decode($source, false, 64, JSON_THROW_ON_ERROR);
        // json_decode accepts duplicate member names. Walk the validated grammar
        // without regex backtracking or reinterpreting the values.
        $offset = 0;
        self::walk($source, $offset);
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

    private static function walk(string $source, int &$offset): void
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
                self::walk($source, $offset);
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
                self::walk($source, $offset);
                $delimiter = self::next($source, $offset);
                $offset++;
            } while ($delimiter === ',');
        } elseif ($token === '"')
            self::quoted($source, $offset);
        else
            $offset += strcspn($source, " \t\r\n,]}", $offset);
    }
}
