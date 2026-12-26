<?php

namespace BracketSmith\Preset;

use InvalidArgumentException;

/** @internal */
final class Presets
{
    public static function catalog() : array
    {
        $base = dirname( __DIR__, 2 ) . '/resources/';
        return [
            'rules' => json_decode( file_get_contents( $base . 'preset.json' ), true, 512, JSON_THROW_ON_ERROR ),
            'risky' => json_decode( file_get_contents( $base . 'risky-rules.json' ), true, 512, JSON_THROW_ON_ERROR ),
        ];
    }

    public static function aliases(): array
    {
        return [
            'visibility_required' => 'modifier_keywords',
            'no_unneeded_curly_braces' => 'no_unneeded_braces',
            'single_space_after_construct' => 'single_space_around_construct',
            'no_trailing_comma_in_list_call' => 'no_trailing_comma_in_singleline',
        ];
    }

    public static function minimumTarget(string $rule): string
    {
        return [ 'modernize_strpos' => '8.0', 'phpdoc_readonly_class_comment_to_keyword' => '8.2' ][ $rule ] ?? '7.4';
    }

    public static function metadata(): array
    {
        $catalog = self::catalog();
        $rules = $catalog[ 'rules' ];
        ksort($rules, SORT_STRING);
        $result = [];
        foreach ($rules as $name => $value) {
            $risky = in_array($name, $catalog[ 'risky' ], true);
            $result[] = [
                'name' => $name,
                'safe' => $risky ? false : $value,
                'legacy' => $value,
                'risky' => $risky,
                'minimumTarget' => $risky ? self::minimumTarget($name) : null,
                'requiresMatchingRuntime' => $name === 'mb_str_functions',
                'requiresExtensions' => $name === 'mb_str_functions' ? [ 'mbstring' ] : [],
                'aliases' => array_keys(self::aliases(), $name, true),
            ];
        }
        return $result;
    }

    public static function resolve( array $format ) : array
    {
        $catalog = self::catalog();
        $rules = $catalog[ 'rules' ];
        $risky = $catalog[ 'risky' ];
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
            $rules[ $name ] = !isset($format[ '_extensionMeta' ]) && is_object( $rule ) ? json_decode( json_encode( $rule, JSON_THROW_ON_ERROR ), true, 512, JSON_THROW_ON_ERROR ) : $rule;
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
            $min = self::minimumTarget($rule);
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
