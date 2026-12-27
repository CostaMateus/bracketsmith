<?php

namespace BracketSmith\Tests;

use BracketSmith\Api\Formatter;
use BracketSmith\Formatter\BracketFormatter;
use PHPUnit\Framework\TestCase;

final class CoreConformanceTest extends TestCase
{
    public function test_raw_core_fixtures_and_idempotence(): void
    {
        $root = __DIR__ . '/fixtures/portable-v1/';
        $manifest = json_decode(file_get_contents($root . 'manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        $this->assertGreaterThanOrEqual(24, count($manifest[ 'coreFixtures' ]));
        $api = new Formatter(realpath(__DIR__));
        $native = new BracketFormatter();
        foreach ($manifest[ 'coreFixtures' ] as $fixture) {
            if (version_compare(PHP_VERSION, $fixture[ 'minimumPhp' ], '<'))
                continue;
            $input = file_get_contents($root . $fixture[ 'input' ]);
            $expected = file_get_contents($root . $fixture[ 'output' ]);
            $name = $fixture[ 'name' ];
            $this->assertSame($fixture[ 'inputSha256' ], hash('sha256', $input), $name);
            $this->assertSame($fixture[ 'outputSha256' ], hash('sha256', $expected), $name);
            token_get_all($input, TOKEN_PARSE);
            token_get_all($expected, TOKEN_PARSE);
            $this->assertSame($expected, $native->format($input), $name);
            $this->assertSame($expected, $native->format($expected), $name);
            $result = $api->formatString($input, $fixture[ 'options' ]);
            $this->assertSame($fixture[ 'status' ], $result->getStatus(), $name);
            $this->assertSame($expected, $result->getOutput(), $name);
            $this->assertFalse($result->getWritten(), $name);
            $this->assertSame($fixture[ 'exitCode' ], $result->getExitCode(), $name);
            $this->assertSame($fixture[ 'diagnostics' ], $result->getDiagnostics(), $name);
        }
    }

    public function test_many_closing_brackets_preserve_exact_bytes_and_idempotence(): void
    {
        $native = new BracketFormatter();
        $source = '<?php ' . str_repeat('$a = [ 1  ];' . "\n", 512);
        $expected = '<?php ' . str_repeat('$a = [ 1 ];' . "\n", 512);
        $this->assertSame($expected, $native->format($source));
        $this->assertSame($expected, $native->format($expected));
    }

    private static function significant(string $source): array
    {
        return array_values(array_filter(token_get_all($source, TOKEN_PARSE), static function ($token) {
            return !is_array($token) || $token[ 0 ] !== T_WHITESPACE;
        }));
    }

    public function test_seeded_core_properties(): void
    {
        $native = new BracketFormatter();
        foreach ([ 1901, 1902, 1903 ] as $seed) {
            mt_srand($seed, MT_RAND_MT19937);
            for ($i = 0; $i < 100; $i++) {
                $gap = [ '', ' ', "\t", "\r\n" ][ mt_rand(0, 3) ];
                $value = mt_rand(0, 9999);
                $source = '<?php $items=[' . $gap . '[' . $gap . $value . $gap . ']' . $gap . ']; $s=b"$items[0]"; $v=$items[' . $gap . '0' . $gap . '];';
                $message = 'seed=' . $seed . ' case=' . $i . ' source=' . bin2hex($source);
                $actual = $native->format($source);
                $this->assertSame(self::significant($source), self::significant($actual), $message);
                $this->assertSame($actual, $native->format($actual), $message);
            }
        }
    }
}
