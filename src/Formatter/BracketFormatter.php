<?php

namespace BracketSmith\Formatter;

/** @internal */
final class BracketFormatter
{
    public function format( string $content ) : string
    {
        $tokens = token_get_all( $content );
        $result = "";
        $contexts = [];
        $attribute_depth = 0;
        $attribute_token = defined( 'T_ATTRIBUTE' ) ? T_ATTRIBUTE : null;

        foreach ( $tokens as $index => $token )
        {
            if ( $contexts === [] && is_array( $token ) && $token[ 0 ] === $attribute_token )
            {
                $attribute_depth++;
                $result .= $token[ 1 ];
                continue;
            }

            if ( $attribute_depth > 0 )
            {
                $result .= is_array( $token ) ? $token[ 1 ] : $token;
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

                $result .= $token[ 1 ];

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
                $result .= $token;
                continue;
            }

            if ( $token === '"' || $token === '`' )
            {
                if ( end( $contexts ) === $token )
                    array_pop( $contexts );
                else
                    $contexts[] = $token;

                $result .= $token;
                continue;
            }

            if ( $contexts !== [] )
            {
                if ( $token === '{' )
                    $contexts[] = '}';
                elseif ( $token === '}' && end( $contexts ) === '}' )
                    array_pop( $contexts );

                $result .= $token;
                continue;
            }

            if ( $token === "[" )
            {
                $result .= "[";
                $next_token = $tokens[ $index + 1 ] ?? null;
                $next_text = is_array( $next_token ) ? $next_token[ 1 ] : $next_token;

                if ( is_array( $next_token ) && $next_token[ 0 ] === T_WHITESPACE
                    && strpbrk( $next_text, "\r\n" ) === false )
                {
                    $next_token = $tokens[ $index + 2 ] ?? null;
                    $next_text = is_array( $next_token ) ? $next_token[ 1 ] : $next_token;
                }

                if ( $next_text !== "]" && $next_text !== null && ! preg_match( '/^[ \r\n\t\f\v]/', $next_text ) )
                    $result .= " ";

                continue;
            }

            if ( $token === "]" )
            {
                $previous = $tokens[ $index - 1 ] ?? null;
                if ( ! is_array( $previous ) || $previous[ 0 ] !== T_WHITESPACE
                    || strpbrk( $previous[ 1 ], "\r\n" ) === false )
                    $result = rtrim( $result, " \t\f\v" );

                if ( $result !== "" && substr( $result, -1 ) !== "[" && ! preg_match( '/[ \r\n\t\f\v]\z/', $result ) )
                    $result .= " ";

                $result .= "]";
                continue;
            }

            $result .= $token;
        }

        return $result;
    }

}
