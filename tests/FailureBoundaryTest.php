<?php

namespace BracketSmith\Tests;

use BracketSmith\Api\Formatter;
use PHPUnit\Framework\TestCase;

final class FailureBoundaryTest extends TestCase
{
    public function test_invalid_requests_leave_source_unchanged(): void
    {
        $root = realpath(sys_get_temp_dir()) . '/bs-failure-' . bin2hex(random_bytes(8));
        mkdir($root);
        $source = '<?php return [1];';
        file_put_contents($root . '/input.php', $source);
        file_put_contents($root . '/invalid.php', '<?php return [1;');
        file_put_contents($root . '/bundle.json', '{"schemaVersion":1,"namespace":"team","customRules":{"ignored":{"operation":"invalid","spaces":1}}}');
        $api = new Formatter($root);
        try {
            $cases = [
                [ 'input.php', [ 'mode' => 'other' ] ],
                [ 'input.php', [ 'allowRisky' => true ] ],
                [ 'input.php', [ 'targetPhp' => '8.4' ] ],
                [ 'input.php', [ 'rules' => [ 'array_syntax' => true ] ] ],
                [ 'input.php', [ 'extensions' => [ 'bundle.json' ] ] ],
                [ 'input.php', [ 'extensions' => [ 'missing.json' ] ] ],
                [ 'input.php', [ 'customRules' => (object) [ 'team:missing' => true ] ] ],
                [ '../input.php', [] ],
                [ 'php://memory', [] ],
                [ 'missing.php', [] ],
                [ 'bundle.json', [] ],
                [ 'invalid.php', [] ],
            ];
            foreach ($cases as [ $path, $options ]) {
                $result = $api->applyFile($path, $options);
                $this->assertSame('failure', $result->getStatus(), $path);
                $this->assertFalse($result->getWritten(), $path);
                $this->assertNull($result->getOutput(), $path);
                $this->assertSame(1, $result->getExitCode(), $path);
                $this->assertNotEmpty($result->getDiagnostics(), $path);
                $this->assertSame($source, file_get_contents($root . '/input.php'), $path);
                $this->assertSame('<?php return [1;', file_get_contents($root . '/invalid.php'), $path);
            }
        } finally {
            foreach (new \FilesystemIterator($root) as $file)
                unlink($file->getPathname());
            rmdir($root);
        }
    }
}
