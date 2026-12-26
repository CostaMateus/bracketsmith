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

    public function __construct( string $directory )
    {
        $this->directory = $directory;
        if ( PHP_VERSION_ID < 80300 )
            return;
        $good = $directory . '/lint-good.php';
        $bad = $directory . '/lint-bad.php';
        try {
            if ( file_put_contents( $good, "<?php return 1;\n" ) !== 16 ||
                file_put_contents( $bad, "<?php return (;\n" ) !== 16 )
                throw new RuntimeException( 'Cannot prepare syntax capability probe.' );
            Process::run( [ PHP_BINARY, '-n', '-l', $good, $good ], $directory );
            try {
                Process::run( [ PHP_BINARY, '-n', '-l', $good, $bad ], $directory );
            } catch ( ProcessFailure $error ) {
                $this->batch = $error->diagnostic === 'INVALID_SYNTAX';
            }
        } finally {
            @unlink( $good );
            @unlink( $bad );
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

    private function flush( array $files ) : void
    {
        // Nothing from a failed batch becomes a proof.
        Process::run( array_merge( [ PHP_BINARY, '-n', '-l' ], array_keys( $files ) ), $this->directory );
        foreach ( $files as $content ) {
            $key = hash( 'sha256', $content );
            if ( ! isset( $this->memo[ $key ] ) && $this->bytes + strlen( $content ) <= 8388608 && count( $this->memo ) < 4096 ) {
                $this->memo[ $key ] = $content;
                $this->bytes += strlen( $content );
            }
        }
    }
}
