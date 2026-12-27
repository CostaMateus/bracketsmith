<?php

namespace BracketSmith\Tests;

use BracketSmith\Pipeline\SyntaxValidator;
use BracketSmith\Pipeline\ProcessFailure;
use PHPUnit\Framework\TestCase;

final class SyntaxValidatorTest extends TestCase
{
    public function test_simulated_invalid_stage_preserves_original_and_rejects_proof(): void
    {
        $directory = sys_get_temp_dir() . '/bsm-stage-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $original = $directory . '/original.php';
        $stage = $directory . '/stage.php';
        $source = '<?php return [1];';
        $invalid = '<?php return [ 1 ;';
        file_put_contents($original, $source);
        file_put_contents($stage, $source);
        try {
            $validator = new SyntaxValidator($directory);
            $validator->validate([ $stage => $source ]);
            file_put_contents($stage, $invalid);
            try {
                $validator->validate([ $stage => $invalid ]);
                $this->fail('An invalid intermediate output obtained a syntax proof.');
            } catch (ProcessFailure $error) {
                $this->assertSame('INVALID_SYNTAX', $error->diagnostic);
                $this->assertSame($source, file_get_contents($original));
                $this->assertSame($invalid, file_get_contents($stage));
            }
        } finally {
            unlink($original);
            unlink($stage);
            rmdir($directory);
        }
    }

    public function test_repeated_bytes_and_invalid_last_file(): void
    {
        $directory = sys_get_temp_dir() . '/bsm-lint-' . bin2hex( random_bytes( 8 ) );
        mkdir( $directory, 0700 );
        $first = $directory . '/first.php';
        $last = $directory . '/-last file.php';
        try {
            $valid = "<?php return 42;\n";
            $invalid = "<?php return (;\n";
            file_put_contents( $first, $valid );
            file_put_contents( $last, $valid );
            $lint = new SyntaxValidator( $directory );
            $lint->validate( [ $first => $valid, $last => $valid ] );
            $lint->validate( [ $last => $valid ] );
            $this->assertTrue( true );
            file_put_contents( $last, $invalid );
            $this->expectException( ProcessFailure::class );
            $lint->validate( [ $first => $valid, $last => $invalid ] );
        } finally {
            unlink( $first );
            unlink( $last );
            rmdir( $directory );
        }
    }
}
