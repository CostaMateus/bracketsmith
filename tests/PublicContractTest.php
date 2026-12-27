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
            foreach ($methods as $method => [ $expected, $return ]) {
                $reflection = $class->getMethod($method);
                $this->assertTrue($reflection->isPublic());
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
