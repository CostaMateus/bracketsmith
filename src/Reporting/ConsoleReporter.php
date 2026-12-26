<?php

namespace BracketSmith\Reporting;

/** @internal */
final class ConsoleReporter
{
    public static function log( string $message ) : void
    {
        if ( ! ( ExecutionReport::active()->json ?? false ) && ! ( ExecutionReport::active()->diff ?? false ) )
            echo self::safe( $message ) . "\n";
    }

    public static function error( string $message, bool $stderr ) : void
    {
        if ( ( ExecutionReport::active()->json ?? false ) || ( ExecutionReport::active()->diff ?? false ) )
            return;
        if ( $stderr )
            fwrite( STDERR, self::safe( $message ) . "\n" );
        else
            self::log( $message );
    }

    private static function safe( string $message ) : string
    {
        if ( \BracketSmith\Command\RunContext::$active === null )
            return $message;
        if ( !preg_match( '//u', $message ) )
            return 'Unrepresentable diagnostic text.';
        return preg_replace_callback( '/[\p{Cc}\p{Cf}]/u', static fn( $match ) =>
            implode( '', array_map( static fn( $byte ) => sprintf( '\\x%02X', ord( $byte ) ), str_split( $match[ 0 ] ) ) ), $message );
    }

    public static function summary( bool $dryRun, int $changed, int $processed ) : string
    {
        if ( $dryRun )
            return sprintf( '🔍 Verification completed: %d of %d files would require changes.', $changed, $processed );
        return sprintf( '✅ Processing completed: %d of %d files were changed.', $changed, $processed );
    }
}
