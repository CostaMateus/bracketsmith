<?php

namespace BracketSmith\Tests;

use BracketSmith\Extension\Catalog;
use BracketSmith\Extension\ExtensionFailure;
use BracketSmith\Extension\Whitespace;
use BracketSmith\Import\StrictJson;
use PHPUnit\Framework\TestCase;

final class ResourceBoundaryTest extends TestCase
{
    private function rejects(callable $action): void
    {
        try {
            $action();
            $this->fail('An out-of-bound resource was accepted.');
        } catch (ExtensionFailure $error) {
            $this->assertNotEmpty($error->getMessage());
        }
    }

    public function test_catalog_count_size_and_graph_limits(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-limits-' . bin2hex(random_bytes(8));
        mkdir($root);
        $rule = [ 'operation' => 'space_after_comma', 'spaces' => 1 ];
        $bundle = static function (string $namespace, array $rules, array $presets = []): string {
            return json_encode([ 'schemaVersion' => 1, 'namespace' => $namespace,
                'presets' => (object) $presets, 'customRules' => (object) $rules ], JSON_THROW_ON_ERROR);
        };
        $put = static function (string $name, string $bytes) use ($root): void {
            file_put_contents($root . '/' . $name, $bytes);
        };
        try {
            $rules = $presets = [];
            for ($i = 0; $i < 128; $i++) {
                $rules[ 'r' . $i ] = $rule;
                $presets[ 'p' . $i ] = [ 'extends' => [ 'bracketsmith' ] ];
            }
            $put('count.json', $bundle('count', $rules, $presets));
            $catalog = new Catalog($root, [ 'count.json' ]);
            $this->assertCount(128, $catalog->presets());
            $rules[ 'extra' ] = $rule;
            $put('count.json', $bundle('count', $rules, $presets));
            $this->rejects(static fn() => new Catalog($root, [ 'count.json' ]));
            unset($rules[ 'extra' ]);
            $presets[ 'extra' ] = [ 'extends' => [ 'bracketsmith' ] ];
            $put('count.json', $bundle('count', $rules, $presets));
            $this->rejects(static fn() => new Catalog($root, [ 'count.json' ]));

            $files = [];
            for ($i = 0; $i < 17; $i++) {
                $name = 'b' . $i . '.json';
                $put($name, $bundle('b' . $i, [ 'r' => $rule ]));
                $files[] = $name;
            }
            $this->assertInstanceOf(Catalog::class, new Catalog($root, array_slice($files, 0, 16)));
            $this->rejects(static fn() => new Catalog($root, $files));
            for ($i = 0; $i < 4; $i++)
                $put($files[ $i ], str_pad($bundle('b' . $i, [ 'r' => $rule ]), 262144));
            $this->assertInstanceOf(Catalog::class, new Catalog($root, array_slice($files, 0, 4)));
            $this->rejects(static fn() => new Catalog($root, array_slice($files, 0, 5)));
            $put($files[ 0 ], str_pad($bundle('b0', [ 'r' => $rule ]), 262145));
            $this->rejects(static fn() => new Catalog($root, [ $files[ 0 ] ]));

            $chain = [];
            for ($i = 0; $i < 15; $i++)
                $chain[ 'p' . $i ] = [ 'extends' => [ $i === 0 ? 'bracketsmith' : 'chain:p' . ($i - 1) ] ];
            $put('chain.json', $bundle('chain', [], $chain));
            $this->assertCount(15, (new Catalog($root, [ 'chain.json' ]))->presets());
            $chain[ 'p15' ] = [ 'extends' => [ 'chain:p14' ] ];
            $put('chain.json', $bundle('chain', [], $chain));
            $this->rejects(static fn() => new Catalog($root, [ 'chain.json' ]));

            $parents = [];
            for ($i = 0; $i < 9; $i++)
                $parents[ 'p' . $i ] = [ 'extends' => [ 'bracketsmith' ] ];
            $refs = array_map(static fn($p) => 'parents:' . $p, array_keys($parents));
            $parents[ 'child' ] = [ 'extends' => array_slice($refs, 0, 8) ];
            $put('parents.json', $bundle('parents', [], $parents));
            $this->assertCount(10, (new Catalog($root, [ 'parents.json' ]))->presets());
            $parents[ 'child' ][ 'extends' ] = $refs;
            $put('parents.json', $bundle('parents', [], $parents));
            $this->rejects(static fn() => new Catalog($root, [ 'parents.json' ]));
        } finally {
            foreach (new \FilesystemIterator($root) as $file)
                unlink($file->getPathname());
            rmdir($root);
        }
    }

    public function test_source_and_json_depth_boundaries(): void
    {
        Whitespace::limit(str_repeat('x', 16777216));
        $this->assertTrue(true);
        $this->rejects(static fn() => Whitespace::limit(str_repeat('x', 16777217)));
        foreach ([ 32, 64 ] as $depth) {
            $nested = static fn(int $n) => str_repeat('[', $n) . '0' . str_repeat(']', $n);
            $this->assertIsArray(StrictJson::decode($nested($depth - 1), $depth));
            try {
                StrictJson::decode($nested($depth), $depth);
                $this->fail('JSON exceeded its depth budget.');
            } catch (\JsonException $error) {
                $this->assertSame(JSON_ERROR_DEPTH, $error->getCode());
            }
        }
    }
}
