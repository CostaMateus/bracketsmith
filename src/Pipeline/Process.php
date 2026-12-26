<?php

namespace BracketSmith\Pipeline;

use RuntimeException;

/** @internal */
final class Process
{
    public static function run( array $arguments, string $directory, int $timeout = 120, ?array $environment = null, bool $bounded = true ) : string
    {
        if ( ! function_exists( 'proc_open' ) )
            throw new RuntimeException( 'Full mode requires proc_open.' );
        // Only the PHP children are governed by the PHP allocator. Keep
        // native Git and Windows trust commands unchanged.
        $isPhp = ( $arguments[ 0 ] ?? null ) === PHP_BINARY;
        $isolated = $isPhp && ( $arguments[ 1 ] ?? '' ) === '-n';
        $lint = $isolated && ( $arguments[ 2 ] ?? '' ) === '-l';
        if ( $isPhp )
            array_splice( $arguments, $isolated ? 2 : 1, 0, [ '-d', 'memory_limit=' . ( $isolated ? '128M' : '512M' ) ] );
        $stdout = @tmpfile();
        $stderr = @tmpfile();
        if ( $stdout === false || $stderr === false ) {
            if ( is_resource( $stdout ) ) fclose( $stdout );
            if ( is_resource( $stderr ) ) fclose( $stderr );
            throw new RuntimeException( 'Cannot create process output streams.' );
        }
        $process = null;
        try {
            $process = @proc_open( $arguments, [ 0 => [ 'pipe', 'r' ], 1 => $stdout, 2 => $stderr ], $pipes, $directory, $environment, [ 'bypass_shell' => true ] );
            if ( ! is_resource( $process ) )
                throw new RuntimeException( 'Cannot start external PHP process.' );
            fclose( $pipes[ 0 ] );
            $start = microtime( true );
            do {
                $status = proc_get_status( $process );
                if ( $bounded && ( fstat( $stdout )[ 'size' ] + fstat( $stderr )[ 'size' ] > 16777216 ) )
                    throw new RuntimeException( 'External process output limit exceeded.' );
                if ( ! $status[ 'running' ] )
                    break;
                if ( microtime( true ) - $start >= $timeout ) {
                    proc_terminate( $process, 9 );
                    throw new RuntimeException( 'External PHP process timed out.' );
                }
                usleep( 10000 );
            } while ( true );
            $closed = proc_close( $process );
            $process = null;
            $exit = $status[ 'exitcode' ] >= 0 ? $status[ 'exitcode' ] : $closed;
            rewind( $stdout );
            rewind( $stderr );
            $output = stream_get_contents( $stdout );
            $error = stream_get_contents( $stderr );
            if ( $exit !== 0 ) {
                $diagnostics = $output . "\n" . $error;
                $memoryExhausted = preg_match( '/^(?:PHP )?(?:Fatal error:\s*)?(?:Allowed memory size of \d+ bytes exhausted|(?:Hard )?memory limit of \d+ bytes exhausted|Out of memory \(allocated )/mi', $diagnostics );
                $syntax = $lint && !$memoryExhausted && strpos( $diagnostics, 'Errors parsing ' ) !== false &&
                    preg_match( '/(?:Parse error|Fatal error):/i', $diagnostics );
                throw new ProcessFailure( 'External PHP process failed (' . $exit . '): ' . trim( $error . "\n" . $output ), $syntax ? 'INVALID_SYNTAX' : 'ENGINE_FAILURE' );
            }
            return $output;
        } finally {
            if ( is_resource( $process ) ) {
                proc_terminate( $process, 9 );
                proc_close( $process );
            }
            fclose( $stdout );
            fclose( $stderr );
        }
    }
}
