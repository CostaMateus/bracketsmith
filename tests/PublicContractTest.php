<?php

namespace BracketSmith\Tests;

use BracketSmith\Api\Formatter;
use BracketSmith\Api\FormatResult;
use BracketSmith\BracketSmith;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class PublicContractTest extends TestCase
{
    public function test_public_signatures_and_result_contract(): void
    {
        $contracts = [
            BracketSmith::class => [ false, [
                '__construct' => [ [ 'dry_run:bool=false', 'verbose:bool=false' ], '' ],
                'run' => [ [ 'files_from_cli:array=[]' ], 'bool' ],
                'check' => [ [ 'files_from_cli:array=[]' ], 'bool' ],
                'processDirectory' => [ [ 'dir_path:string' ], 'bool' ],
                'processFile' => [ [ 'path:string' ], 'bool' ],
                'setInclude' => [ [ 'include:array' ], 'self' ],
                'getStats' => [ [], 'array' ],
            ] ],
            Formatter::class => [ true, [
                '__construct' => [ [ 'projectRoot:string' ], '' ],
                'formatString' => [ [ 'source:string', 'options:array=[]', 'filename:string="input.php"' ], FormatResult::class ],
                'formatFile' => [ [ 'path:string', 'options:array=[]' ], FormatResult::class ],
                'applyFile' => [ [ 'path:string', 'options:array=[]' ], FormatResult::class ],
                'listPresets' => [ [ 'extensions:array=[]' ], 'array' ],
                'listRules' => [ [ 'extensions:array=[]' ], 'array' ],
            ] ],
            FormatResult::class => [ true, [
                'getStatus' => [ [], 'string' ], 'getOutput' => [ [], '?string' ],
                'getChanged' => [ [], '?bool' ], 'getWritten' => [ [], '?bool' ],
                'getExitCode' => [ [], 'int' ], 'getDiagnostics' => [ [], 'array' ], 'toArray' => [ [], 'array' ],
            ] ],
        ];
        foreach ($contracts as $name => [ $final, $methods ]) {
            $class = new ReflectionClass($name);
            $this->assertSame($final, $class->isFinal());
            $public = array_map(static function (\ReflectionMethod $method): string {
                return $method->getName();
            }, $class->getMethods(\ReflectionMethod::IS_PUBLIC));
            // The result constructor is accessible internally but not a consumer contract.
            if ($name === FormatResult::class) {
                $this->assertStringContainsString('@internal', $class->getConstructor()->getDocComment());
                $public = array_values(array_diff($public, [ '__construct' ]));
            }
            $expectedMethods = array_keys($methods);
            sort($public);
            sort($expectedMethods);
            $this->assertSame($expectedMethods, $public, $name);
            foreach ($methods as $method => [ $expected, $return ]) {
                $reflection = $class->getMethod($method);
                $this->assertTrue($reflection->isPublic());
                $this->assertFalse($reflection->isStatic());
                $this->assertFalse($reflection->returnsReference());
                $actual = [];
                foreach ($reflection->getParameters() as $parameter) {
                    $actual[] = $parameter->getName() . ':' . (string) $parameter->getType() .
                        ($parameter->isDefaultValueAvailable() ? '=' . json_encode($parameter->getDefaultValue()) : '');
                }
                $this->assertSame($expected, $actual, $name . '::' . $method);
                $declaring = $reflection->getDeclaringClass()->getName();
                $actualReturn = self::typeName($reflection->getReturnType());
                $this->assertSame($return === 'self' ? $declaring : $return,
                    $actualReturn === 'self' ? $declaring : $actualReturn, $name . '::' . $method);
            }
        }
        $result = (new Formatter(realpath(__DIR__)))->formatString('<?php return [1];');
        $this->assertSame('<?php return [ 1 ];', $result->getOutput());
        $this->assertSame([ 'schemaVersion' => 1, 'status' => 'changed', 'changed' => true,
            'written' => false, 'exitCode' => 0, 'diagnostics' => [] ], $result->toArray());
    }

    private static function typeName(?\ReflectionType $type): string
    {
        if (!$type instanceof \ReflectionNamedType)
            return (string) $type;
        $name = $type->getName();
        return ($type->allowsNull() && $name !== 'mixed' && $name !== 'null' ? '?' : '') . $name;
    }

    public function test_legacy_consumer_named_arguments_and_subclass_dispatch(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-legacy-' . bin2hex(random_bytes(8));
        mkdir($root);
        $file = $root . '/input.php';
        $source = '<?php return [1];';
        file_put_contents($file, $source);
        try {
            // Keep the source of this test parseable on PHP 7.4.
            $smith = PHP_VERSION_ID >= 80000
                ? eval('return new \\BracketSmith\\BracketSmith(dry_run: true, verbose: false);')
                : new BracketSmith(true, false);
            $this->assertSame($smith, $smith->setInclude([ $file ]));
            ob_start();
            try {
                $this->assertTrue(PHP_VERSION_ID >= 80000
                    ? eval('return $smith->run(files_from_cli: []);')
                    : $smith->run());
                $this->assertSame([ 'processed' => 1, 'changed' => 1 ], $smith->getStats());
                $this->assertTrue($smith->check([ $file ]));
                $this->assertSame([ 'processed' => 1, 'changed' => 1 ], $smith->getStats());
            } finally {
                ob_end_clean();
            }
            $subclass = new class extends BracketSmith {
                public array $visited = [];
                public function processFile(string $path): bool
                {
                    $this->visited[] = $path;
                    return false;
                }
            };
            $this->assertFalse($subclass->processDirectory($root));
            $this->assertCount(1, $subclass->visited);
            $this->assertSame(realpath($file), realpath($subclass->visited[ 0 ]));
            $this->assertSame($source, file_get_contents($file));
        } finally {
            unlink($file);
            rmdir($root);
        }
    }

    public function test_explicit_api_named_arguments_preview_apply_and_repeat(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-stable-' . bin2hex(random_bytes(8));
        mkdir($root);
        $file = $root . '/input.php';
        $source = '<?php return [1];';
        file_put_contents($file, $source);
        try {
            $formatter = PHP_VERSION_ID >= 80000
                ? eval('return new \\BracketSmith\\Api\\Formatter(projectRoot: $root);')
                : new Formatter($root);
            $preview = PHP_VERSION_ID >= 80000
                ? eval('return $formatter->formatFile(path: "input.php", options: []);')
                : $formatter->formatFile('input.php');
            $string = PHP_VERSION_ID >= 80000
                ? eval('return $formatter->formatString(source: $source, options: [], filename: "input.php");')
                : $formatter->formatString($source);
            $this->assertSame($preview->toArray(), $string->toArray());
            $this->assertSame('<?php return [ 1 ];', $preview->getOutput());
            $this->assertSame($source, file_get_contents($file));
            $applied = PHP_VERSION_ID >= 80000
                ? eval('return $formatter->applyFile(path: "input.php", options: []);')
                : $formatter->applyFile('input.php');
            $this->assertTrue($applied->getWritten());
            $this->assertSame($preview->getOutput(), file_get_contents($file));
            $again = $formatter->applyFile('input.php');
            $this->assertSame([ 'schemaVersion' => 1, 'status' => 'unchanged', 'changed' => false,
                'written' => false, 'exitCode' => 0, 'diagnostics' => [] ], $again->toArray());
            $this->assertSame($formatter->listPresets(), $formatter->listPresets([]));
            $this->assertSame($formatter->listRules(), $formatter->listRules([]));
        } finally {
            unlink($file);
            rmdir($root);
        }
    }

    public function test_invalid_source_and_options_return_no_intermediate_output(): void
    {
        $api = new Formatter(realpath(__DIR__));
        foreach ([
            $api->formatString('<?php return (;'),
            $api->formatString('<?php return [1];', [ 'preset' => 'bracketsmith' ]),
            $api->formatString('<?php return [1];', [ 'rules' => [] ]),
            $api->formatString('<?php return [1];', [ 'unknown' => true ]),
            $api->formatString('<?php return [1];', [], '../input.php'),
        ] as $result) {
            $this->assertSame('failure', $result->getStatus());
            $this->assertNull($result->getOutput());
            $this->assertNull($result->getChanged());
            $this->assertFalse($result->getWritten());
            $this->assertSame(1, $result->getExitCode());
            $this->assertNotEmpty($result->getDiagnostics());
        }
    }
}
