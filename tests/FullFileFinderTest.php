<?php

namespace BracketSmith\Tests;

use BracketSmith\Filesystem\FullFileFinder;
use PHPUnit\Framework\TestCase;

final class FullFileFinderTest extends TestCase
{
    public function test_native_separators_and_canonical_deduplication(): void
    {
        $root = sys_get_temp_dir() . '/bsm-path-' . bin2hex(random_bytes(8));
        mkdir($root);
        $root = realpath($root);
        mkdir($root . '/sub');
        $file = $root . '/sub/f.php';
        file_put_contents($file, '<?php return [ 1 ];');
        $cwd = getcwd();
        try {
            chdir($root);
            $finder = new FullFileFinder($root, []);
            $paths = [ 'sub/f.php', './sub/f.php', $file ];
            if (DIRECTORY_SEPARATOR === '\\')
                $paths[] = 'sub\\f.php';
            $this->assertSame([ 'sub/f.php' ], array_column($finder->select($paths), 'relative'));
            $this->assertSame('sub/f.php', $finder->scope($paths[ count($paths) - 1 ]));
            if (DIRECTORY_SEPARATOR !== '\\') {
                $literal = $root . '/sub\\f.php';
                file_put_contents($literal, '<?php return [ 2 ];');
                try {
                    foreach ([ [ 'sub\\f.php', 'sub/f.php' ], [ '.' ] ] as $selection) {
                        try {
                            $finder->select($selection);
                            $this->fail('Ambiguous path was accepted.');
                        } catch (\RuntimeException $error) {
                            $this->assertStringContainsString('Invalid, protected or missing full-mode path:', $error->getMessage());
                        }
                    }
                    $this->assertSame('<?php return [ 1 ];', file_get_contents($file));
                    $this->assertSame('<?php return [ 2 ];', file_get_contents($literal));
                } finally {
                    unlink($literal);
                }
            }
        } finally {
            chdir($cwd);
            unlink($file);
            rmdir($root . '/sub');
            rmdir($root);
        }
    }
}
