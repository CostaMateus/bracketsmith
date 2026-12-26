<?php

namespace BracketSmith\Tests;

use BracketSmith\Api\Formatter;
use BracketSmith\Extension\Catalog;
use BracketSmith\Extension\Whitespace;
use PHPUnit\Framework\TestCase;

final class ExtensionTest extends TestCase
{
    public function test_native_whitespace_preserves_protected_contexts(): void
    {
        $source = '<?php f(1,2); $s = "x,y"; // a,b' . "\n" . 'f(1, /* comment */2);';
        $expected = '<?php f(1, 2); $s = "x,y"; // a,b' . "\n" . 'f(1, /* comment */2);';
        $this->assertSame($expected, Whitespace::format($source, [ 'space_after_comma' => 1 ]));
        $this->assertSame($expected, Whitespace::format($expected, [ 'space_after_comma' => 1 ]));
    }

    public function test_api_returns_exact_bytes_and_never_writes_preview(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $source = '<?php return [1,2];';
            file_put_contents($root . '/input.php', $source);
            $formatter = new Formatter($root);
            $preview = $formatter->formatFile('input.php');
            $this->assertSame('changed', $preview->getStatus());
            $this->assertSame('<?php return [ 1,2 ];', $preview->getOutput());
            $this->assertFalse($preview->getWritten());
            $this->assertSame($source, file_get_contents($root . '/input.php'));
            $this->assertTrue($formatter->applyFile('input.php')->getWritten());
            $this->assertSame('unchanged', $formatter->formatFile('input.php')->getStatus());
            $this->assertSame('failure', $formatter->formatString('<?php return (;')->getStatus());
        } finally {
            unlink($root . '/input.php');
            rmdir($root);
        }
    }

    public function test_api_binary_interpolation_in_native_and_opt_in_core(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            file_put_contents($root . '/bundle.json', '{"schemaVersion":1,"namespace":"team","customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
            $formatter = new Formatter($root);
            $source = '<?php $s=b"$items[0]"; $t=B"{$items[1]}"; $a=[1,2];';
            $cases = [
                [ [], '<?php $s=b"$items[0]"; $t=B"{$items[1]}"; $a=[ 1,2 ];' ],
                [ [ 'extensions' => [ 'bundle.json' ], 'customRules' => (object) [ 'team:comma' => true ] ],
                    '<?php $s=b"$items[0]"; $t=B"{$items[1]}"; $a=[ 1, 2 ];' ],
            ];
            foreach ($cases as [ $options, $expected ]) {
                file_put_contents($root . '/input.php', $source);
                $direct = $formatter->formatString($source, $options);
                $this->assertSame('changed', $direct->getStatus());
                $this->assertSame($expected, $direct->getOutput());
                $preview = $formatter->formatFile('input.php', $options);
                $this->assertSame($expected, $preview->getOutput());
                $this->assertFalse($preview->getWritten());
                $this->assertSame($source, file_get_contents($root . '/input.php'));
                $apply = $formatter->applyFile('input.php', $options);
                $this->assertTrue($apply->getWritten());
                $this->assertSame($expected, file_get_contents($root . '/input.php'));
                $this->assertSame('unchanged', $formatter->formatFile('input.php', $options)->getStatus());
                $this->assertSame('unchanged', $formatter->formatString($expected, $options)->getStatus());
            }
        } finally {
            unlink($root . '/input.php');
            unlink($root . '/bundle.json');
            rmdir($root);
        }
    }

    public function test_bundle_graph_resolution_and_public_catalog(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            file_put_contents($root . '/bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"base":{"extends":["bracketsmith"],"customRules":{"team:comma":true}},"child":{"extends":["team:base"],"customRules":{"team:comma":false}}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
            $catalog = new Catalog($root, [ 'bundle.json' ]);
            $this->assertSame('team:base', $catalog->presets()[ 0 ][ 'name' ]);
            $this->assertSame('team:child', $catalog->presets()[ 1 ][ 'name' ]);
            $formatter = new Formatter($root);
            $result = $formatter->formatString('<?php return [1,2];', [
                'extensions' => [ 'bundle.json' ],
                'customRules' => (object) [ 'team:comma' => true ],
            ]);
            $this->assertSame('<?php return [ 1, 2 ];', $result->getOutput());
        } finally {
            unlink($root . '/bundle.json');
            rmdir($root);
        }
    }

    public function test_portable_fixtures_exact_bytes_and_idempotence(): void
    {
        $root = __DIR__ . '/fixtures/portable-v1/';
        $manifest = json_decode(file_get_contents($root . 'manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($manifest[ 'fixtures' ] as $fixture) {
            if (version_compare(PHP_VERSION, $fixture[ 'minimumPhp' ], '<'))
                continue;
            $input = file_get_contents($root . $fixture[ 'input' ]);
            $expected = file_get_contents($root . $fixture[ 'output' ]);
            $this->assertSame($fixture[ 'inputSha256' ], hash('sha256', $input), $fixture[ 'name' ]);
            $this->assertSame($fixture[ 'outputSha256' ], hash('sha256', $expected), $fixture[ 'name' ]);
            $actual = Whitespace::format($input, $fixture[ 'operations' ]);
            $this->assertSame($expected, $actual, $fixture[ 'name' ]);
            $this->assertSame($actual, Whitespace::format($actual, $fixture[ 'operations' ]), $fixture[ 'name' ]);
        }
    }

    public function test_structural_failures_are_not_deferred_to_selection(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        $bad = [
            [ '{"schemaVersion":1,"schemaVersion":1,"namespace":"team","customRules":{}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","customRules":{"x":{"operation":"space_after_comma","spaces":true}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["team:b"]},"b":{"extends":["team:a"]}}}', 'PRESET_CYCLE' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["bracketsmith","bracketsmith-legacy"]}}}', 'PRESET_CONFLICT' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["team:missing"]}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["bracketsmith"],"allowRisky":true}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["bracketsmith"],"rules":{"array_syntax":{"number":1e999}}}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["bracketsmith"],"rules":{"array_syntax":{"number":9223372036854775808}}}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","customRules":{"x":{"operation":"space_after_comma","spaces":1,"sp\u0061ces":0}}}', 'EXTENSION_INVALID' ],
            [ '{"schemaVersion":1,"namespace":"team","presets":{"a":{"extends":["bracketsmith"],"rules":{"array_syntax":{"number":1.5e-999999}}}}}', 'EXTENSION_INVALID' ],
        ];
        try {
            $formatter = new Formatter($root);
            foreach ($bad as [ $bytes, $code ]) {
                file_put_contents($root . '/bundle.json', $bytes);
                $result = $formatter->formatString('<?php return [1];', [ 'extensions' => [ 'bundle.json' ] ]);
                $this->assertSame('failure', $result->getStatus());
                $this->assertSame($code, $result->getDiagnostics()[ 0 ][ 'code' ]);
                $this->assertNull($result->getOutput());
                $this->assertFalse($result->getWritten());
            }
        } finally {
            unlink($root . '/bundle.json');
            rmdir($root);
        }
    }

    public function test_resolution_diamond_risk_and_operation_conflicts(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $bundle = [
                'schemaVersion' => 1, 'namespace' => 'team',
                'presets' => [
                    'common' => [ 'extends' => [ 'bracketsmith' ], 'rules' => [ 'array_syntax' => [ 'syntax' => 'short' ] ], 'customRules' => [ 'team:one' => true ] ],
                    'left' => [ 'extends' => [ 'team:common' ], 'rules' => [ 'array_syntax' => [ 'syntax' => 'long' ] ], 'customRules' => [ 'team:one' => false ] ],
                    'right' => [ 'extends' => [ 'team:common' ], 'rules' => [ 'strict_comparison' => true ] ],
                    'diamond' => [ 'extends' => [ 'team:left', 'team:right' ] ],
                    'legacy' => [ 'extends' => [ 'bracketsmith-legacy' ], 'rules' => [ 'strict_comparison' => false ] ],
                ],
                'customRules' => [
                    'one' => [ 'operation' => 'space_after_comma', 'spaces' => 1 ],
                    'zero' => [ 'operation' => 'space_after_comma', 'spaces' => 0 ],
                ],
            ];
            file_put_contents($root . '/bundle.json', json_encode($bundle, JSON_THROW_ON_ERROR));
            $catalog = new Catalog($root, [ 'bundle.json' ]);
            $options = [ 'mode' => 'full', 'preset' => 'team:diamond', 'rules' => (object) [ 'strict_comparison' => false ], 'allowRisky' => false ];
            $resolved = $catalog->resolve($options);
            $this->assertSame('long', $resolved[ 'rules' ]->array_syntax->syntax);
            $this->assertSame([], $resolved[ '_customOperations' ]);
            $this->assertSame('team:diamond', $resolved[ '_extensionMeta' ][ 'preset' ]);
            $presets = array_column($catalog->presets(), null, 'name');
            $this->assertTrue($presets[ 'team:diamond' ][ 'requiresRisk' ]);
            $this->assertTrue($presets[ 'team:legacy' ][ 'requiresTarget' ]);
            $formatter = new Formatter($root);
            $result = $formatter->formatString('<?php f(1,2);', [
                'extensions' => [ 'bundle.json' ],
                'customRules' => (object) [ 'team:one' => true, 'team:zero' => true ],
            ]);
            $this->assertSame('PRESET_CONFLICT', $result->getDiagnostics()[ 0 ][ 'code' ]);
            $legacy = $formatter->formatString('<?php f(1,2);', [ 'mode' => 'full', 'preset' => 'team:legacy', 'extensions' => [ 'bundle.json' ] ]);
            $this->assertSame('INVALID_CONFIG', $legacy->getDiagnostics()[ 0 ][ 'code' ]);
        } finally {
            unlink($root . '/bundle.json');
            rmdir($root);
        }
    }

    public function test_path_and_explicit_api_isolation(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            file_put_contents($root . '/bracketsmith.json', 'INVALID JSON');
            file_put_contents($root . '/input.php', '<?php return [1];');
            $formatter = new Formatter($root);
            $this->assertSame('<?php return [ 1 ];', $formatter->formatFile('input.php')->getOutput());
            $this->assertSame('<?php return [ 1 ];', $formatter->formatFile($root . '/input.php')->getOutput());
            $cwd = getcwd();
            foreach ([ '../input.php', 'php://filter', 'input.php:stream', 'CON.php', 'input.php/', 'input.php'.chr(0) ] as $path) {
                $this->assertSame('failure', $formatter->formatFile($path)->getStatus(), $path);
                $this->assertSame('failure', $formatter->formatString('<?php return [1];', [], $path)->getStatus());
            }
            $this->assertSame($cwd, getcwd());
            if (@link($root . '/input.php', $root . '/hard.php')) {
                try {
                    $this->assertSame('failure', $formatter->formatFile('hard.php')->getStatus());
                    $this->assertSame('failure', $formatter->applyFile('input.php')->getStatus());
                } finally {
                    unlink($root . '/hard.php');
                }
            }
            if (@symlink($root . '/input.php', $root . '/link.php')) {
                try {
                    $this->assertSame('failure', $formatter->formatFile('link.php')->getStatus());
                } finally {
                    unlink($root . '/link.php');
                }
            }
            $this->assertSame('<?php return [1];', file_get_contents($root . '/input.php'));
            $this->assertSame('INVALID JSON', file_get_contents($root . '/bracketsmith.json'));
            $this->assertSame('RESOURCE_LIMIT', $formatter->formatString(str_repeat('x', Catalog::MAX_SOURCE + 1))->getDiagnostics()[ 0 ][ 'code' ]);
        } finally {
            unlink($root . '/input.php');
            unlink($root . '/bracketsmith.json');
            rmdir($root);
        }
    }

    public function test_result_shape_binary_bytes_and_interleaved_instances(): void
    {
        $base = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($base);
        mkdir($base . '/one');
        mkdir($base . '/two');
        try {
            $one = new Formatter($base . '/one');
            $two = new Formatter($base . '/two');
            $source = '<?php $bytes = "' . chr(255) . '"; return [1];';
            $result = $one->formatString($source);
            $this->assertSame('<?php $bytes = "' . chr(255) . '"; return [ 1 ];', $result->getOutput());
            $this->assertSame([
                'schemaVersion' => 1, 'status' => 'changed', 'changed' => true,
                'written' => false, 'exitCode' => 0, 'diagnostics' => [],
            ], $result->toArray());
            $bad = $two->formatString('<?php return [1];', [ 'extensions' => [ 'missing.json' ] ]);
            $this->assertSame('failure', $bad->getStatus());
            $this->assertNull($bad->getChanged());
            $this->assertSame(1, $bad->getExitCode());
            $this->assertNull($bad->getOutput());
            $this->assertSame($result->getOutput(), $one->formatString($source)->getOutput());
            $presetList = $one->listPresets();
            $presetList[ 'presets' ][ 0 ][ 'name' ] = 'mutated';
            $this->assertSame('bracketsmith', $one->listPresets()[ 'presets' ][ 0 ][ 'name' ]);
            $sentinel = $base . '/executed';
            $noExecution = $one->formatString('<?php file_put_contents(' . var_export($sentinel,true) . ', "bad");');
            $this->assertSame(0, $noExecution->getExitCode());
            $this->assertFileDoesNotExist($sentinel);
        } finally {
            rmdir($base . '/one');
            rmdir($base . '/two');
            rmdir($base);
        }
    }

    public function test_atomic_write_failure_is_reported_without_intermediate_bytes(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root . '/input.php';
        try {
            $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
            $target = var_export($root, true);
            foreach ([ false, true ] as $uncertain) {
                file_put_contents($path, '<?php return [1];');
                $hook = $uncertain ? 'file_put_contents($to, "<?php return [9];");' : '';
                $code = 'namespace BracketSmith; function rename($from,$to) {' . $hook . ' return false; } '
                    . 'require ' . $autoload . '; $f = new \BracketSmith\Api\Formatter(' . $target . '); '
                    . 'echo json_encode($f->applyFile("input.php")->toArray());';
                $out = tmpfile();
                $err = tmpfile();
                $process = proc_open([ PHP_BINARY, '-r', $code ], [ 0=>[ 'pipe','r' ],1=>$out,2=>$err ], $pipes, $root, null, [ 'bypass_shell'=>true ]);
                fclose($pipes[ 0 ]);
                $exit = proc_close($process);
                rewind($out);
                rewind($err);
                $data = json_decode(stream_get_contents($out), true, 32, JSON_THROW_ON_ERROR);
                $this->assertSame('', stream_get_contents($err));
                fclose($out);
                fclose($err);
                $this->assertSame(0, $exit);
                $this->assertSame('failure', $data[ 'status' ]);
                $this->assertSame($uncertain ? null : false, $data[ 'written' ]);
                $this->assertSame('FILE_WRITE_FAILED', $data[ 'diagnostics' ][ 0 ][ 'code' ]);
                $this->assertSame($uncertain ? '<?php return [9];' : '<?php return [1];', file_get_contents($path));
                $this->assertSame([], glob($root . '/bsm*'));
            }
        } finally {
            unlink($path);
            rmdir($root);
        }
    }

    public function test_same_bytes_replacement_is_not_the_same_identity(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        $path = $root . '/input.php';
        $replacement = $root . '/replacement.php';
        try {
            $bytes = '<?php return [1];';
            file_put_contents($path, $bytes);
            $canonical = \BracketSmith\Extension\SafePath::file($root, 'input.php', '.php');
            [ $source, $snapshot ] = \BracketSmith\Extension\SafePath::read($canonical, Catalog::MAX_SOURCE, 'RESOURCE_LIMIT');
            file_put_contents($replacement, $bytes);
            touch($replacement, $snapshot[ 'mtime' ]);
            $this->assertTrue(rename($replacement, $path));
            $this->assertSame($bytes, file_get_contents($path));
            if (DIRECTORY_SEPARATOR === '\\')
                $this->assertNotSame($snapshot[ '_nativeIdentity' ], \BracketSmith\Extension\SafePath::windowsIdentity($path, true));
            $this->expectException(\RuntimeException::class);
            (new \BracketSmith\AtomicFileWriter())->verify($canonical, 'input.php', $source, $snapshot);
        } finally {
            if (file_exists($replacement))
                unlink($replacement);
            unlink($path);
            rmdir($root);
        }
    }

    public function test_windows_junction_is_rejected_by_native_identity_proof(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\')
            $this->markTestSkipped('Windows-specific native reparse-point fixture.');
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        mkdir($root . '/target');
        try {
            file_put_contents($root . '/target/input.php', '<?php return [1];');
            file_put_contents($root . '/target/bundle.json', '{"schemaVersion":1,"namespace":"team","customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
            $binary = getenv('SystemRoot') . '/System32/WindowsPowerShell/v1.0/powershell.exe';
            \BracketSmith\Pipeline\Process::run([ $binary, '-NoProfile', '-NonInteractive', '-Command',
                'New-Item -ItemType Junction -Path junction -Target (Join-Path (Get-Location) target) | Out-Null' ], $root);
            $formatter = new Formatter($root);
            $this->assertSame('EXTENSION_UNSAFE_PATH', $formatter->formatFile('junction/input.php')->getDiagnostics()[ 0 ][ 'code' ]);
            $this->assertSame('EXTENSION_UNSAFE_PATH', $formatter->formatString('<?php return [1];', [ 'extensions'=>[ 'junction/bundle.json' ] ])->getDiagnostics()[ 0 ][ 'code' ]);
            $this->assertSame('<?php return [1];', file_get_contents($root . '/target/input.php'));
        } finally {
            if (is_dir($root . '/junction'))
                rmdir($root . '/junction');
            unlink($root . '/target/input.php');
            unlink($root . '/target/bundle.json');
            rmdir($root . '/target');
            rmdir($root);
        }
    }

    public function test_portable_graph_and_path_cases(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__ . '/fixtures/portable-v1/manifest.json'), false, 32, JSON_THROW_ON_ERROR);
        $root = realpath(sys_get_temp_dir()) . '/bs-ext-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            foreach ($manifest->resolutionCases as $case) {
                $this->assertSame($case->bundleSha256, hash('sha256', $case->bundle), $case->name);
                file_put_contents($root . '/bundle.json', $case->bundle);
                try {
                    $catalog = new Catalog($root, [ 'bundle.json' ]);
                    $resolved = $catalog->resolve((array) $case->format);
                    $this->assertSame('ok', $case->expected->status, $case->name);
                    $this->assertSame($case->expected->base, $resolved[ 'preset' ]);
                    $this->assertSame($case->expected->preset, $resolved[ '_extensionMeta' ][ 'preset' ]);
                    $this->assertEquals($case->expected->rules, $resolved[ 'rules' ]);
                    $this->assertSame($case->expected->customRules, $resolved[ '_extensionMeta' ][ 'customRules' ]);
                    $this->assertSame((array) $case->expected->operations, $resolved[ '_customOperations' ]);
                } catch (\BracketSmith\Extension\ExtensionFailure $error) {
                    $this->assertSame('error', $case->expected->status, $case->name);
                    $this->assertSame($case->expected->diagnostics, [ $error->diagnostic ], $case->name);
                }
            }
            foreach ($manifest->pathCases as $case) {
                try {
                    new Catalog($root, [ $case->path ]);
                    $this->fail('Unsafe path accepted.');
                } catch (\BracketSmith\Extension\ExtensionFailure $error) {
                    $this->assertSame($case->diagnostics, [ $error->diagnostic ], $case->path);
                }
            }
        } finally {
            unlink($root . '/bundle.json');
            rmdir($root);
        }
    }
}
