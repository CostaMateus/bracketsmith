<?php

namespace BracketSmith\Cache;

use BracketSmith\Pipeline\Process;
use BracketSmith\Pipeline\ProcessFailure;

/** @internal Native ACL/reparse/NTFS hard-link proof; unknown results fail closed. */
final class WindowsCacheTrust
{
    public static function check( string $path, string $base, string $operation ) : bool
    {
        $system = getenv( 'SystemRoot' ) ?: '';
        if ( !preg_match( '~^[A-Za-z]:[\\\\/]Windows$~iD', $system ) )
            throw new ProcessFailure( 'Cache storage is unavailable.', 'CACHE_UNAVAILABLE' );
        $binary = realpath( $system . '/System32/WindowsPowerShell/v1.0/powershell.exe' );
        if ( !$binary || !is_file( $binary ) )
            throw new ProcessFailure( 'Cache storage is unavailable.', 'CACHE_UNAVAILABLE' );
        try {
            $result = trim( Process::run( [ $binary, '-NoLogo', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'RemoteSigned',
                '-File', dirname( __DIR__, 2 ) . '/resources/cache-trust.ps1', '-Path', $path, '-Base', $base, '-Project', getcwd(), '-Operation', $operation ],
                sys_get_temp_dir(), 20, null, true ) );
            if ( $result === 'safe' )
                return true;
            if ( $result === 'absent' )
                return false;
        } catch ( \Throwable $error ) {
            // Native proof unavailable; do not downgrade to weaker PHP metadata.
        }
        throw new ProcessFailure( 'Cache storage is unavailable.', 'CACHE_UNAVAILABLE' );
    }
}
