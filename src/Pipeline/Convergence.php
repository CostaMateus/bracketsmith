<?php

namespace BracketSmith\Pipeline;

use RuntimeException;

/** @internal */
final class Convergence
{
    public static function stabilize( array $initial, callable $pass ) : array
    {
        $current = $initial;
        $seen = [ hash( 'sha256', serialize( $current ) ) => true ];
        for ( $i = 0; $i < 4; $i++ ) {
            $next = $pass( $current );
            if ( $next === $current )
                return $next;
            $hash = hash( 'sha256', serialize( $next ) );
            if ( isset( $seen[ $hash ] ) )
                throw new RuntimeException( 'Formatting cycle detected.' );
            $seen[ $hash ] = true;
            $current = $next;
        }
        throw new RuntimeException( 'Formatting did not converge within four passes.' );
    }
}
