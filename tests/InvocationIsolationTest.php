<?php

namespace BracketSmith\Tests;

use BracketSmith\Api\Formatter;
use BracketSmith\BracketSmith;
use BracketSmith\Command\Application;
use BracketSmith\Command\RunContext;
use BracketSmith\Configuration\Configuration;
use BracketSmith\Reporting\ExecutionReport;
use PHPUnit\Framework\TestCase;

final class InvocationIsolationTest extends TestCase
{
    public function test_cli_invocation_state_after_failure_and_auxiliary(): void
    {
        $cwd = getcwd();
        $root = realpath(sys_get_temp_dir()) . '/bs-invocation-' . bin2hex(random_bytes(8));
        mkdir($root);
        $root = realpath($root);
        chdir($root);
        $source = '<?php return [1];';
        file_put_contents('input.php', $source);
        try {
            foreach ([
                [ [ '--dirty', '--output=json' ], 1 ],
                [ [ '--check', '--dry-run', '--output=json' ], 1 ],
                [ [ '--list-presets', '--output=json' ], 0 ],
                [ [ '--check', '--output=json', 'input.php' ], 2 ],
            ] as [ $arguments, $expected ]) {
                ob_start();
                try {
                    $code = Application::run($arguments);
                } finally {
                    $out = ob_get_clean();
                }
                $this->assertSame($expected, $code, $out);
                $this->assertNull(RunContext::$active);
                $this->assertNull(ExecutionReport::active());
                $this->assertSame($root, getcwd());
                $this->assertSame($source, file_get_contents('input.php'));
            }
            try {
                Configuration::withOverrides([ 'mode' => 'full' ], static function () {
                    throw new \RuntimeException('sentinel');
                });
                $this->fail('The sentinel must throw.');
            } catch (\RuntimeException $error) {
                $this->assertSame('sentinel', $error->getMessage());
            }
            file_put_contents('bracketsmith.json', '{broken');
            $api = new Formatter($root);
            $this->assertSame('<?php return [ 1 ];', $api->formatString($source)->getOutput());
            unlink('bracketsmith.json');
            $this->assertSame('core', Configuration::load()[ 'format' ][ 'mode' ]);
            $this->assertSame([ 'processed' => 0, 'changed' => 0 ], (new BracketSmith())->getStats());
        } finally {
            chdir($cwd);
            if (is_file($root . '/bracketsmith.json'))
                unlink($root . '/bracketsmith.json');
            unlink($root . '/input.php');
            rmdir($root);
        }
    }
}
