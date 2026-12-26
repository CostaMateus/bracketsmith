<?php

namespace BracketSmith\Pipeline;

use BracketSmith\Extension\Whitespace;
use BracketSmith\Formatter\BracketFormatter;
use RuntimeException;

/** @internal Explicit, linted native formatting, without ambient CLI state. */
final class CorePipeline
{
    public function format(string $source, array $operations): string
    {
        Whitespace::limit($source);
        $directory = sys_get_temp_dir() . '/bracketsmith-core-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700))
            throw new RuntimeException('Cannot create isolated formatting directory.');
        $file = $directory . '/input.php';
        try {
            $lint = new SyntaxValidator($directory, true);
            $validate = static function (string $content) use ($lint, $file): void {
                if (@file_put_contents($file, $content) !== strlen($content))
                    throw new RuntimeException('Cannot write staged file.');
                $lint->validate([ $file => $content ]);
            };
            $validate($source);
            $native = new BracketFormatter();
            $result = Convergence::stabilize([ $source ], static function (array $current) use ($native, $operations, $validate): array {
                $next = Whitespace::format($native->format($current[ 0 ]), $operations);
                $validate($next);
                return [ $next ];
            });
            return $result[ 0 ];
        } finally {
            if (is_file($file))
                @unlink($file);
            if (!@rmdir($directory))
                throw new RuntimeException('Cannot clean isolated formatting directory.');
        }
    }
}
