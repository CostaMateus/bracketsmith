<?php

namespace BracketSmith\Tests;

use BracketSmith\Pipeline\Process;
use BracketSmith\Pipeline\ProcessFailure;
use PHPUnit\Framework\TestCase;

final class ProcessTest extends TestCase
{
    public function test_php_child_has_a_finite_limit_even_with_unlimited_ini(): void
    {
        $directory = sys_get_temp_dir() . '/bsm-process-' . bin2hex( random_bytes( 8 ) );
        mkdir( $directory, 0700 );
        $ini = $directory . '/php.ini';
        try {
            file_put_contents( $ini, "memory_limit=-1\n" );
            $environment = array_merge( getenv(), [ 'PHPRC' => $ini, 'PHP_INI_SCAN_DIR' => '' ] );
            $limit = Process::run( [ PHP_BINARY, '-d', 'auto_prepend_file=', '-r', 'echo ini_get("memory_limit");' ], $directory, 30, $environment );
            $this->assertSame( '512M', $limit );
        } finally {
            unlink( $ini );
            rmdir( $directory );
        }
    }

    public function test_php_memory_exhaustion_is_an_operational_failure(): void
    {
        // The guard prevents a large allocation if the production cap is missing.
        $code = 'if (ini_get("memory_limit") !== "512M") exit(0); str_repeat("x", 536870912);';
        try {
            Process::run( [ PHP_BINARY, '-r', $code ], sys_get_temp_dir() );
            $this->fail( 'A child exceeding its memory budget was accepted.' );
        } catch ( ProcessFailure $error ) {
            $this->assertSame( 'ENGINE_FAILURE', $error->diagnostic );
            $this->assertMatchesRegularExpression( '/(?:Allowed memory size|(?:Hard )?memory limit|Out of memory)/i', $error->getMessage() );
        }
    }

    public function test_lint_keeps_its_own_budget_and_syntax_diagnostic(): void
    {
        $limit = Process::run( [ PHP_BINARY, '-n', '-r', 'echo ini_get("memory_limit");' ], sys_get_temp_dir() );
        $this->assertSame( '128M', $limit );
        $file = tempnam( sys_get_temp_dir(), 'bsm-process-lint-' );
        try {
            file_put_contents( $file, '<?php return (;' );
            try {
                Process::run( [ PHP_BINARY, '-n', '-l', $file ], sys_get_temp_dir() );
                $this->fail( 'Invalid PHP was accepted.' );
            } catch ( ProcessFailure $error ) {
                $this->assertSame( 'INVALID_SYNTAX', $error->diagnostic );
            }
        } finally {
            unlink( $file );
        }
    }

    public function test_lint_memory_exhaustion_is_not_a_syntax_error(): void
    {
        $file = tempnam( sys_get_temp_dir(), 'bsm-process-memory-' );
        try {
            // A valid, deliberately large array exhausts the lint compilation budget.
            file_put_contents( $file, '<?php return [' . str_repeat( '1,', 4000000 ) . '];' );
            try {
                Process::run( [ PHP_BINARY, '-n', '-l', $file ], sys_get_temp_dir() );
                $this->fail( 'A lint process exceeding its memory budget was accepted.' );
            } catch ( ProcessFailure $error ) {
                $this->assertSame( 'ENGINE_FAILURE', $error->diagnostic );
            }
        } finally {
            unlink( $file );
        }
    }
}
