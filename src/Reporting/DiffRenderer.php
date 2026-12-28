<?php

namespace BracketSmith\Reporting;

/** @internal */
final class DiffRenderer
{
    public const MAX_FILE = 2097152;
    public const MAX_TOTAL = 16777216;

    public static function render(string $path, string $original, string $output): string
    {
        if ($original === $output)
            return '';
        foreach ([ $original, $output ] as $text)
            if (strlen($text) > self::MAX_FILE || !preg_match('//u', $text) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\r(?!\n)|[\x{0080}-\x{009F}]|\p{Cf}|\p{Zl}|\p{Zp}/u', $text))
                throw new \RuntimeException('Diff cannot safely represent this file.');
        if (!preg_match('//u', $path) || preg_match('/\p{Cc}|\p{Cf}|\p{Zl}|\p{Zp}/u', $path))
            throw new \RuntimeException('Diff cannot safely represent this path.');
        $a = preg_split('/(?<=\n)/', $original, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('/(?<=\n)/', $output, -1, PREG_SPLIT_NO_EMPTY);
        if (count($a) + count($b) > 100000)
            throw new \RuntimeException('Diff line limit exceeded.');
        $ops = self::operations($a, $b);
        $ranges = [];
        foreach ($ops as $i => $op) {
            if ($op[ 0 ] === ' ')
                continue;
            $start = max(0, $i - 3);
            $end = min(count($ops) - 1, $i + 3);
            $last = count($ranges) - 1;
            if ($last >= 0 && $start <= $ranges[ $last ][ 1 ] + 1)
                $ranges[ $last ][ 1 ] = $end;
            else
                $ranges[] = [ $start, $end ];
        }
        $label = static function (string $name): string {
            return preg_match('/[\s"\\\\]/', $name) ? '"' . addcslashes($name, "\\" . '"') . '"' : $name;
        };
        $patch = '--- ' . $label('a/' . $path) . "\n+++ " . $label('b/' . $path) . "\n";
        $old = 1;
        $new = 1;
        $cursor = 0;
        foreach ($ranges as [ $start, $end ]) {
            while ($cursor < $start) {
                $old += $ops[ $cursor ][ 0 ] !== '+' ? 1 : 0;
                $new += $ops[ $cursor ][ 0 ] !== '-' ? 1 : 0;
                $cursor++;
            }
            $o = $n = 0;
            $chunk = '';
            for ($i = $start; $i <= $end; $i++) {
                [ $sign, $line ] = $ops[ $i ];
                $o += $sign !== '+' ? 1 : 0;
                $n += $sign !== '-' ? 1 : 0;
                $chunk .= $sign . $line;
                if (substr($line, -1) !== "\n")
                    $chunk .= "\n\\ No newline at end of file\n";
            }
            $patch .= sprintf("@@ -%d,%d +%d,%d @@\n", $o ? $old : $old - 1, $o, $n ? $new : $new - 1, $n) . $chunk;
            $old += $o;
            $new += $n;
            $cursor = $end + 1;
        }
        return $patch;
    }

    /** A deterministic bounded edit script; anchors preserve nearby unchanged lines. */
    private static function operations(array $a, array $b): array
    {
        $i = $j = 0;
        $n = count($a);
        $m = count($b);
        $work = 0;
        $ops = [];
        while ($i < $n && $j < $m) {
            if ($a[ $i ] === $b[ $j ]) {
                $ops[] = [ ' ', $a[ $i++ ] ];
                $j++;
                continue;
            }
            $anchor = null;
            // Bounded nearest common-line lookup without a quadratic matrix.
            $lookup = [];
            for ($y = 0; $y <= 64 && $j + $y < $m; $y++) {
                $key = "\0" . $b[ $j + $y ];
                if (!isset($lookup[ $key ]))
                    $lookup[ $key ] = $y;
                $work++;
            }
            $best = 65;
            for ($x = 0; $x <= 64 && $i + $x < $n; $x++) {
                $key = "\0" . $a[ $i + $x ];
                if (++$work > 2000000)
                    throw new \RuntimeException('Diff work limit exceeded.');
                if (isset($lookup[ $key ]) && $x + $lookup[ $key ] < $best) {
                    $best = $x + $lookup[ $key ];
                    $anchor = [ $x, $lookup[ $key ] ];
                }
            }
            [ $x, $y ] = $anchor ?? [ 1, 1 ];
            while ($x-- > 0)
                $ops[] = [ '-', $a[ $i++ ] ];
            while ($y-- > 0)
                $ops[] = [ '+', $b[ $j++ ] ];
        }
        while ($i < $n)
            $ops[] = [ '-', $a[ $i++ ] ];
        while ($j < $m)
            $ops[] = [ '+', $b[ $j++ ] ];
        return $ops;
    }
}
