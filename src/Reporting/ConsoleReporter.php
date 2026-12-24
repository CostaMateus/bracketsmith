<?php

namespace BracketSmith\Reporting;

/** @internal */
final class ConsoleReporter
{
    public static function log( string $message ) : void
    {
        echo $message . "\n";
    }

    public static function error( string $message, bool $stderr ) : void
    {
        if ( $stderr )
            fwrite( STDERR, $message . "\n" );
        else
            self::log( $message );
    }

    public static function summary( bool $dryRun, int $changed, int $processed ) : string
    {
        if ( $dryRun )
            return sprintf( '🔍 Verification completed: %d of %d files would require changes.', $changed, $processed );
        return sprintf( '✅ Processing completed: %d of %d files were changed.', $changed, $processed );
    }
}
