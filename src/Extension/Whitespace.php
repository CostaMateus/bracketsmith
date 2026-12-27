<?php

namespace BracketSmith\Extension;

/** @internal Closed horizontal-whitespace vocabulary. */
final class Whitespace
{
    private const OPERATIONS = [ 'space_after_comma', 'space_before_semicolon' ];

    public static function format(string $source, array $operations): string
    {
        self::limit($source);
        foreach (self::OPERATIONS as $operation) {
            if (!array_key_exists($operation, $operations))
                continue;
            $units = self::units($source);
            $edits = [];
            $spaces = str_repeat(' ', $operations[ $operation ]);
            $after = $operation === 'space_after_comma';
            foreach ($units as $index => $unit) {
                if ($unit[ 0 ] !== ($after ? ',' : ';'))
                    continue;
                $step = $after ? 1 : -1;
                $adjacent = $index + $step;
                $whitespace = isset($units[ $adjacent ]) && $units[ $adjacent ][ 0 ] === T_WHITESPACE;
                $neighbor = $units[ $whitespace ? $adjacent + $step : $adjacent ] ?? null;
                if (!$neighbor || self::blocked($neighbor[ 0 ], $after))
                    continue;
                if ($whitespace && strspn($units[ $adjacent ][ 1 ], " \t") !== strlen($units[ $adjacent ][ 1 ]))
                    continue;
                $offset = $whitespace ? $adjacent : ($after ? $index + 1 : $index);
                $edits[ $offset ] = [ $whitespace, $spaces ];
            }
            $output = '';
            foreach ($units as $index => $unit) {
                if (isset($edits[ $index ])) {
                    $output .= $edits[ $index ][ 1 ];
                    if ($edits[ $index ][ 0 ])
                        continue;
                }
                $output .= $unit[ 1 ];
            }
            if (isset($edits[ count($units) ]))
                $output .= $edits[ count($units) ][ 1 ];
            self::limit($output);
            if (self::signature($units) !== self::signature(self::units($output)))
                throw new ExtensionFailure('RULE_INVARIANT_FAILED');
            $source = $output;
        }
        return $source;
    }

    public static function limit(string $source): void
    {
        if (strlen($source) > Catalog::MAX_SOURCE)
            throw new ExtensionFailure('RESOURCE_LIMIT');
    }

    private static function blocked($kind, bool $after): bool
    {
        return in_array($kind, array_merge(
            [ T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML, 'attribute', 'ambiguous' ],
            $after ? [ ')', ']', '}', ';', ',' ] : [ ',', ';', '(', '[', '{' ]
        ), true);
    }

    private static function signature(array $units): array
    {
        return array_values(array_filter($units, static fn(array $token): bool => $token[ 0 ] !== T_WHITESPACE));
    }

    /** Each protected expression is a single byte-exact unit, never a punctuation token. */
    private static function units(string $source): array
    {
        $units = [];
        $stack = [];
        $group = '';
        $kind = null;
        $attribute = defined('T_ATTRIBUTE') ? constant('T_ATTRIBUTE') : -1;
        foreach (\BracketSmith\Formatter\Tokenizer::read($source) as $token) {
            $id = is_array($token) ? $token[ 0 ] : $token;
            $bytes = is_array($token) ? $token[ 1 ] : $token;
            if (!$stack) {
                if ($id === $attribute || $id === T_START_HEREDOC || $id === '"' || $id === '`' || $id === 'b"' || $id === 'B"') {
                    $kind = $id === $attribute ? 'attribute' : 'string';
                    $stack[] = $id === $attribute ? ']' : ($id === T_START_HEREDOC ? T_END_HEREDOC : (strlen((string) $id) === 2 ? '"' : $id));
                    $group = $bytes;
                } else
                    $units[] = [ $id, $bytes ];
                continue;
            }

            $group .= $bytes;
            $top = end($stack);
            if ($id === $top) {
                array_pop($stack);
            } elseif ($top === '"' || $top === '`' || $top === T_END_HEREDOC) {
                if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES)
                    $stack[] = '}';
            } else {
                if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES)
                    $stack[] = '}';
                elseif ($id === '[' || $id === $attribute)
                    $stack[] = ']';
                elseif ($id === '"' || $id === '`' || $id === 'b"' || $id === 'B"')
                    $stack[] = strlen((string) $id) === 2 ? '"' : $id;
                elseif ($id === T_START_HEREDOC)
                    $stack[] = T_END_HEREDOC;
            }
            if (!$stack) {
                $units[] = [ $kind, $group ];
                $group = '';
            }
        }
        if ($stack)
            $units[] = [ 'ambiguous', $group ];
        return $units;
    }
}
