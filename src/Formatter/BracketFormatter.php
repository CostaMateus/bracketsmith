<?php

namespace BracketSmith\Formatter;

/** @internal */
final class BracketFormatter
{
    public function format( string $content ) : string
    {
        $tokens = \BracketSmith\Formatter\Tokenizer::read( $content );
        $result = "";
        $pending = "";
        // Hold only trailing horizontal whitespace; never trim the accumulated prefix.
        $append = static function ( string $text ) use ( &$result, &$pending ) : void {
            $prefix = rtrim( $text, " \t\f\v" );
            if ( $prefix !== "" )
            {
                $result .= $pending . $prefix;
                $pending = substr( $text, strlen( $prefix ) );
            }
            else
                $pending .= $text;
        };
        $contexts = [];
        $attribute_depth = 0;
        $attribute_token = defined( 'T_ATTRIBUTE' ) ? T_ATTRIBUTE : null;

        foreach ( $tokens as $index => $token )
        {
            if ( $contexts === [] && is_array( $token ) && $token[ 0 ] === $attribute_token )
            {
                $attribute_depth++;
                $append( $token[ 1 ] );
                continue;
            }

            if ( $attribute_depth > 0 )
            {
                $append( is_array( $token ) ? $token[ 1 ] : $token );
                if ( $token === '[' )
                    $attribute_depth++;
                elseif ( $token === ']' )
                    $attribute_depth--;
                continue;
            }

            if ( is_array( $token ) )
            {
                if ( $contexts === [] && $token[ 0 ] === T_WHITESPACE
                    && ( $tokens[ $index - 1 ] ?? null ) === '['
                    && strpbrk( $token[ 1 ], "\r\n" ) === false )
                    continue;

                $append( $token[ 1 ] );

                if ( $token[ 0 ] === T_START_HEREDOC )
                    $contexts[] = T_END_HEREDOC;
                elseif ( $token[ 0 ] === T_END_HEREDOC )
                    array_pop( $contexts );
                elseif ( $token[ 0 ] === T_CURLY_OPEN || $token[ 0 ] === T_DOLLAR_OPEN_CURLY_BRACES )
                    $contexts[] = '}';

                continue;
            }

            // Binary-prefixed interpolated strings open with b"/B" and close with ".
            if ( $token === 'b"' || $token === 'B"' )
            {
                $contexts[] = '"';
                $append( $token );
                continue;
            }

            if ( $token === '"' || $token === '`' )
            {
                if ( end( $contexts ) === $token )
                    array_pop( $contexts );
                else
                    $contexts[] = $token;

                $append( $token );
                continue;
            }

            if ( $contexts !== [] )
            {
                if ( $token === '{' )
                    $contexts[] = '}';
                elseif ( $token === '}' && end( $contexts ) === '}' )
                    array_pop( $contexts );

                $append( $token );
                continue;
            }

            if ( $token === "[" )
            {
                $append( "[" );
                $next_token = $tokens[ $index + 1 ] ?? null;
                $next_text = is_array( $next_token ) ? $next_token[ 1 ] : $next_token;

                if ( is_array( $next_token ) && $next_token[ 0 ] === T_WHITESPACE
                    && strpbrk( $next_text, "\r\n" ) === false )
                {
                    $next_token = $tokens[ $index + 2 ] ?? null;
                    $next_text = is_array( $next_token ) ? $next_token[ 1 ] : $next_token;
                }

                if ( $next_text !== "]" && $next_text !== null && ! preg_match( '/^[ \r\n\t\f\v]/', $next_text ) )
                    $append( " " );

                continue;
            }

            if ( $token === "]" )
            {
                $previous = $tokens[ $index - 1 ] ?? null;
                if ( ! is_array( $previous ) || $previous[ 0 ] !== T_WHITESPACE
                    || strpbrk( $previous[ 1 ], "\r\n" ) === false )
                    $pending = "";

                if ( $pending === "" && $result !== "" && strpos( "[ \r\n\t\f\v", $result[ strlen( $result ) - 1 ] ) === false )
                    $append( " " );

                $append( "]" );
                continue;
            }

            $append( $token );
        }

        return $result . $pending;
    }

}
