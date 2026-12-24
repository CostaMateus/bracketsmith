<?php

namespace BracketSmith\Configuration;

use InvalidArgumentException;
use stdClass;

/** @internal */
final class Configuration
{
    public const INCLUDE = [ 'app/', 'config/', 'database/', 'lang/', 'routes/' ];
    public const EXCLUDE = [ 'vendor/', 'storage/', 'bootstrap/cache/', 'node_modules/', '.git/' ];

    private static array $overrides = [];

    /** Scope CLI overrides to construction, without changing the legacy constructor. */
    public static function withOverrides( array $overrides, callable $construct )
    {
        $previous = self::$overrides;
        self::$overrides = $overrides;
        try {
            return $construct();
        } finally {
            self::$overrides = $previous;
        }
    }

    public static function load() : array
    {
        $path = getcwd() . DIRECTORY_SEPARATOR . 'bracketsmith.json';
        $config = new stdClass();
        if ( file_exists( $path ) || is_link( $path ) ) {
            $json = @file_get_contents( $path );
            if ( $json === false )
                throw new InvalidArgumentException( 'Cannot read bracketsmith.json.' );
            $config = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );
            if ( ! $config instanceof stdClass )
                throw new InvalidArgumentException( 'bracketsmith.json must contain an object.' );
        }
        self::keys( (array) $config, [ 'include', 'exclude', 'format' ] );
        foreach ( [ 'include', 'exclude' ] as $key )
            if ( property_exists( $config, $key ) )
                self::paths( $config->$key, $key );

        $format = [];
        if ( property_exists( $config, 'format' ) ) {
            if ( ! $config->format instanceof stdClass )
                throw new InvalidArgumentException( 'format must be an object.' );
            $format = (array) $config->format;
            self::keys( $format, [ 'mode', 'preset', 'allowRisky', 'targetPhp', 'rules' ] );
            self::validateFormat( $format );
        }
        $format = array_replace( [ 'mode' => 'core', 'preset' => 'bracketsmith', 'allowRisky' => false, 'rules' => new stdClass() ], $format, self::$overrides );
        self::validateFormat( $format );
        if ( $format[ 'mode' ] === 'core' && array_intersect( array_keys( self::$overrides ), [ 'preset', 'allowRisky', 'targetPhp' ] ) !== [] )
            throw new InvalidArgumentException( 'Preset, risk and target PHP options require full mode.' );

        return [
            'include' => $config->include ?? self::INCLUDE,
            'exclude' => $config->exclude ?? self::EXCLUDE,
            'customInclude' => property_exists( $config, 'include' ),
            'format' => $format,
        ];
    }

    public static function paths( $paths, string $key ) : void
    {
        if ( ! is_array( $paths ) || array_keys( $paths ) !== array_keys( array_values( $paths ) ) )
            throw new InvalidArgumentException( "$key must be a list of paths." );
        foreach ( $paths as $path )
            if ( ! is_string( $path ) || trim( $path ) === '' )
                throw new InvalidArgumentException( "$key paths must be non-empty strings." );
    }

    private static function keys( array $config, array $allowed ) : void
    {
        $unknown = array_diff( array_keys( $config ), $allowed );
        if ( $unknown !== [] )
            throw new InvalidArgumentException( 'Unknown configuration keys: ' . implode( ', ', $unknown ) );
    }

    private static function validateFormat( array $format ) : void
    {
        foreach ( $format as $key => $value ) {
            switch ( $key ) {
                case 'mode':
                    if ( ! in_array( $value, [ 'core', 'full' ], true ) )
                        throw new InvalidArgumentException( 'format.mode must be core or full.' );
                    break;
                case 'preset':
                    if ( ! in_array( $value, [ 'bracketsmith', 'bracketsmith-legacy' ], true ) )
                        throw new InvalidArgumentException( 'Unknown format.preset.' );
                    break;
                case 'allowRisky':
                    if ( ! is_bool( $value ) )
                        throw new InvalidArgumentException( 'format.allowRisky must be boolean.' );
                    break;
                case 'targetPhp':
                    if ( ! is_string( $value ) || ! preg_match( '/^(7\.4|8\.[0-6])$/D', $value ) )
                        throw new InvalidArgumentException( 'format.targetPhp must be a supported major.minor version.' );
                    break;
                case 'rules':
                    if ( ! $value instanceof stdClass )
                        throw new InvalidArgumentException( 'format.rules must be an object.' );
                    foreach ( $value as $name => $rule )
                        if ( ! preg_match( '/^[a-z][a-z0-9_]*$/D', $name ) || ( ! is_bool( $rule ) && ! $rule instanceof stdClass ) )
                            throw new InvalidArgumentException( 'Invalid rule configuration: ' . $name );
                    break;
            }
        }
    }
}
