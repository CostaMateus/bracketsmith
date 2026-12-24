<?php

namespace BracketSmith\Preset;

use InvalidArgumentException;

/** @internal */
final class Presets
{
    public static function resolve( array $format ) : array
    {
        $base = dirname( __DIR__, 2 ) . '/resources/';
        $rules = json_decode( file_get_contents( $base . 'preset.json' ), true, 512, JSON_THROW_ON_ERROR );
        $risky = json_decode( file_get_contents( $base . 'risky-rules.json' ), true, 512, JSON_THROW_ON_ERROR );
        $legacy = $format[ 'preset' ] === 'bracketsmith-legacy';
        $allowed = $format[ 'allowRisky' ];
        if ( $legacy && ! $allowed )
            throw new InvalidArgumentException( 'The legacy preset requires explicit risk authorization.' );
        if ( ! $legacy )
            foreach ( $risky as $rule )
                $rules[ $rule ] = false;
        foreach ( $format[ 'rules' ] as $name => $rule ) {
            if ( ! array_key_exists( $name, $rules ) )
                throw new InvalidArgumentException( 'Unknown preset rule: ' . $name );
            $rules[ $name ] = is_object( $rule ) ? json_decode( json_encode( $rule, JSON_THROW_ON_ERROR ), true, 512, JSON_THROW_ON_ERROR ) : $rule;
        }
        $runtime = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $target = $format[ 'targetPhp' ] ?? null;
        if ( $target !== null && version_compare( $target, $runtime, '>' ) )
            throw new InvalidArgumentException( 'Target PHP exceeds the execution runtime.' );
        foreach ( $risky as $rule ) {
            if ( $rules[ $rule ] === false )
                continue;
            if ( ! $allowed || $target === null )
                throw new InvalidArgumentException( 'Risky rule requires authorization and explicit target PHP: ' . $rule );
            $min = [ 'modernize_strpos' => '8.0', 'phpdoc_readonly_class_comment_to_keyword' => '8.2' ][ $rule ] ?? '7.4';
            if ( version_compare( $target, $min, '<' ) )
                throw new InvalidArgumentException( 'Rule is incompatible with target PHP: ' . $rule );
            if ( $rule === 'mb_str_functions' && ( $runtime !== $target || ! extension_loaded( 'mbstring' ) ) )
                throw new InvalidArgumentException( 'mb_str_functions requires matching runtime and target PHP plus mbstring.' );
        }
        if ( $legacy && $target === null )
            throw new InvalidArgumentException( 'The legacy preset requires explicit target PHP.' );
        return $rules;
    }
}
