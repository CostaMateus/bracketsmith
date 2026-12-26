<?php

namespace BracketSmith\Pipeline;

use RuntimeException;

/** @internal Successful, exact-byte syntax proofs, scoped to one isolated run. */
final class SyntaxValidator
{
    private string $directory;
    private bool $batch = false;
    private array $memo = [];
    private int $bytes = 0;
    private array $lintOptions = [];

    public function __construct( string $directory, bool $matchRuntime = false )
    {
        $this->directory = $directory;
        $this->lintOptions = $matchRuntime ? [ '-d', 'short_open_tag=' . (ini_get('short_open_tag') ? '1' : '0') ] : [];
        if ( PHP_VERSION_ID < 80300 )
            return;
        $good = $directory . '/lint-good.php';
        $bad = $directory . '/lint-bad.php';
        $second = $directory . '/lint-second.php';
        try {
            if ( @file_put_contents( $good, "<?php return 1;\n" ) !== 16 ||
                @file_put_contents( $bad, "<?php return (;\n" ) !== 16 ||
                @file_put_contents( $second, "<?php return 2;\n" ) !== 16 )
                throw new RuntimeException( 'Cannot prepare syntax capability probe.' );
            try {
                $output = Process::run( array_merge([ PHP_BINARY, '-n', '-l' ], $this->lintOptions, [ $good, $second ]), $directory );
            } catch ( ProcessFailure $error ) {
                // Unknown multi-file capability. Prove single-file operation before falling back.
                Process::run( array_merge([ PHP_BINARY, '-n', '-l' ], $this->lintOptions, [ $good ]), $directory );
                return;
            }
            if ( !$this->complete( $output, [ $good, $second ] ) )
                return;
            try {
                Process::run( array_merge([ PHP_BINARY, '-n', '-l' ], $this->lintOptions, [ $good, $bad ]), $directory );
            } catch ( ProcessFailure $error ) {
                $this->batch = $error->diagnostic === 'INVALID_SYNTAX' && strpos( $error->getMessage(), 'Errors parsing ' . $bad ) !== false;
            }
        } finally {
            @unlink( $good );
            @unlink( $bad );
            @unlink( $second );
        }
    }

    public function validate( array $files ) : void
    {
        $pending = [];
        $length = 0;
        foreach ( $files as $path => $content ) {
            $key = hash( 'sha256', $content );
            if ( isset( $this->memo[ $key ] ) && $this->memo[ $key ] === $content )
                continue;
            // Conservative argument budget, including Windows quoting/UTF-16 expansion.
            $cost = 4 * strlen( $path ) + 8;
            if ( $pending && ( ! $this->batch || count( $pending ) >= 32 || $length + $cost > 12000 ) ) {
                $this->flush( $pending );
                $pending = [];
                $length = 0;
                if ( isset( $this->memo[ $key ] ) && $this->memo[ $key ] === $content )
                    continue;
            }
            $pending[ $path ] = $content;
            $length += $cost;
        }
        if ( $pending )
            $this->flush( $pending );
    }

    private function complete( string $output, array $paths ) : bool
    {
        $expected = '';
        foreach ( $paths as $path )
            $expected .= 'No syntax errors detected in ' . $path . "\n";
        return str_replace( "\r\n", "\n", $output ) === $expected;
    }

    private function flush( array $files ) : void
    {
        // Nothing from a failed batch becomes a proof.
        $output = Process::run( array_merge( [ PHP_BINARY, '-n', '-l' ], $this->lintOptions, array_keys( $files ) ), $this->directory );
        if ( count( $files ) > 1 && !$this->complete( $output, array_keys( $files ) ) ) {
            $this->batch = false;
            foreach ( array_keys( $files ) as $path )
                Process::run( array_merge([ PHP_BINARY, '-n', '-l' ], $this->lintOptions, [ $path ]), $this->directory );
        }
        foreach ( $files as $content ) {
            $key = hash( 'sha256', $content );
            if ( ! isset( $this->memo[ $key ] ) && $this->bytes + strlen( $content ) <= 8388608 && count( $this->memo ) < 4096 ) {
                $this->memo[ $key ] = $content;
                $this->bytes += strlen( $content );
            }
        }
    }
}
