<?php

namespace BracketSmith\Tests;

use BracketSmith\Pipeline\SyntaxValidator;
use BracketSmith\Pipeline\ProcessFailure;
use PHPUnit\Framework\TestCase;

final class SyntaxValidatorTest extends TestCase
{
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
