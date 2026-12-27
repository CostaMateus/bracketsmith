<?php

namespace BracketSmith\Formatter;

/** @internal PHP 7.4 can emit raw source bytes in tokenizer warnings. */
final class Tokenizer
{
    public static function read( string $source, int $flags = 0 ) : array
    {
        // The scanner emits compile warnings that can bypass error handlers.
        // Suppress its raw diagnostic and reject malformed tokens explicitly.
        $tokens = @token_get_all( $source, $flags );
        foreach ( $tokens as $token )
            if ( is_array( $token ) && $token[ 0 ] === T_BAD_CHARACTER )
                throw new \ParseError( 'Invalid PHP token.' );
        return $tokens;
    }
}
