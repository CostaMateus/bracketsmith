<?php

namespace BracketSmith\Configuration;

use InvalidArgumentException;
use stdClass;
use BracketSmith\Extension\Catalog;
use BracketSmith\Extension\ExtensionFailure;
use BracketSmith\Extension\SafePath;
use BracketSmith\Import\StrictJson;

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

    public static function load(bool $inspect = false) : array
    {
        $path = getcwd() . DIRECTORY_SEPARATOR . 'bracketsmith.json';
        $config = new stdClass();
        if ( file_exists( $path ) || is_link( $path ) ) {
            $json = $inspect
                ? SafePath::read(SafePath::file(SafePath::cwd(), 'bracketsmith.json', '.json', true), Catalog::MAX_BUNDLE, 'EXTENSION_INVALID')[ 0 ]
                : self::readConfiguration($path);
            $config = StrictJson::decode( $json, $inspect ? 32 : 512, $inspect );
            if ( ! $config instanceof stdClass )
                throw new InvalidArgumentException( 'bracketsmith.json must contain an object.' );
        }
        $optIn = self::extended(self::$overrides) || (isset($config->format) && $config->format instanceof stdClass && self::extended((array) $config->format));
        try {
            self::keys( (array) $config, [ 'include', 'exclude', 'format' ] );
            foreach ( [ 'include', 'exclude' ] as $key )
                if ( property_exists( $config, $key ) )
                    self::paths( $config->$key, $key );

            $format = [];
            if ( property_exists( $config, 'format' ) ) {
                if ( ! $config->format instanceof stdClass )
                    throw new InvalidArgumentException( 'format must be an object.' );
                $format = (array) $config->format;
                self::keys( $format, [ 'mode', 'preset', 'allowRisky', 'targetPhp', 'rules', 'extensions', 'customRules' ] );
                self::validateFormat( $format );
            }
            $declared = self::extended($format);
            $format = array_replace( [ 'mode' => 'core', 'preset' => 'bracketsmith', 'allowRisky' => false, 'rules' => new stdClass() ], $format, self::$overrides );
            self::validateFormat( $format );
            $extended = $declared || self::extended($format);
            if ($extended && isset($json)) {
                if (strlen($json) > Catalog::MAX_BUNDLE)
                    throw new ExtensionFailure();
                try {
                    StrictJson::decode($json, 32, true);
                } catch (\Throwable $error) {
                    throw new ExtensionFailure();
                }
            }
            if ( $format[ 'mode' ] === 'core' && array_intersect( array_keys( self::$overrides ), [ 'preset', 'allowRisky', 'targetPhp' ] ) !== [] )
                throw new InvalidArgumentException( 'Preset, risk and target PHP options require full mode.' );

            if (!$inspect && $extended)
                $format = (new Catalog(SafePath::cwd(), $format[ 'extensions' ] ?? []))->resolve($format);

            return [
                'include' => $config->include ?? self::INCLUDE,
                'exclude' => $config->exclude ?? self::EXCLUDE,
                'customInclude' => property_exists( $config, 'include' ),
                'format' => $format,
            ];
        } catch (ExtensionFailure $error) {
            throw $error;
        } catch (\Throwable $error) {
            if ($optIn || $inspect)
                throw new ExtensionFailure('INVALID_CONFIG');
            throw $error;
        }
    }

    /** Read only a regular local configuration, keeping the legacy size contract. */
    private static function readConfiguration(string $path): string
    {
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (!$before || ($before[ 'mode' ] & 0170000) !== 0100000 || is_link($path))
            throw new InvalidArgumentException('Cannot read bracketsmith.json.');
        $handle = @fopen($path, 'rb');
        if (!$handle)
            throw new InvalidArgumentException('Cannot read bracketsmith.json.');
        try {
            $opened = fstat($handle);
            self::verifyConfiguration($before, $opened);
            $size = $before[ 'size' ];
            if ($size > Catalog::MAX_BUNDLE) {
                if (self::extended(self::$overrides) || ExtensionProbe::declared($handle, $size))
                    throw new ExtensionFailure();
                // Large regular configurations without opt-in retain their prior size contract.
                if (!rewind($handle))
                    throw new InvalidArgumentException('Cannot read bracketsmith.json.');
            }
            $json = stream_get_contents($handle, $size);
            self::verifyConfiguration($before, fstat($handle));
            clearstatcache(true, $path);
            self::verifyConfiguration($before, @lstat($path));
            if ($json === false || strlen($json) !== $size || is_link($path))
                throw new InvalidArgumentException('Cannot read bracketsmith.json.');
            return $json;
        } finally {
            fclose($handle);
        }
    }

    private static function verifyConfiguration(array $before, $current): void
    {
        foreach ([ 'dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime' ] as $key)
            if (!$current || $before[ $key ] !== $current[ $key ])
                throw new InvalidArgumentException('Cannot read bracketsmith.json.');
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

    public static function extended(array $format): bool
    {
        return array_key_exists('extensions', $format) || array_key_exists('customRules', $format) ||
            (isset($format[ 'preset' ]) && is_string($format[ 'preset' ]) && Catalog::id($format[ 'preset' ]));
    }

    public static function explicit(string $root, array $options): array
    {
        self::keys($options, [ 'mode', 'preset', 'allowRisky', 'targetPhp', 'rules', 'extensions', 'customRules' ]);
        $budget = Catalog::MAX_BUNDLE;
        self::jsonValue((object) $options, 1, $budget);
        if (strlen(json_encode((object) $options, JSON_THROW_ON_ERROR)) > Catalog::MAX_BUNDLE)
            throw new ExtensionFailure();
        self::validateFormat($options);
        if (($options[ 'mode' ] ?? 'core') === 'core' && array_intersect(array_keys($options), [ 'preset', 'allowRisky', 'targetPhp', 'rules' ]))
            throw new ExtensionFailure('INVALID_CONFIG');
        $format = array_replace([ 'mode' => 'core', 'preset' => 'bracketsmith', 'allowRisky' => false, 'rules' => new stdClass() ], $options);
        return (new Catalog($root, $format[ 'extensions' ] ?? []))->resolve($format);
    }

    private static function jsonValue($value, int $depth, int &$budget): void
    {
        if ($depth > 32 || --$budget < 0)
            throw new ExtensionFailure();
        if (is_object($value) || is_array($value)) {
            if ((is_object($value) && get_class($value) !== stdClass::class) ||
                (is_array($value) && $value !== array_values($value)))
                throw new ExtensionFailure();
            foreach ($value as $key => $child) {
                $budget -= strlen((string) $key);
                if (!preg_match('//u', (string) $key))
                    throw new ExtensionFailure();
                self::jsonValue($child, $depth + 1, $budget);
            }
        } elseif (is_string($value)) {
            $budget -= strlen($value);
            if ($budget < 0 || !preg_match('//u', $value))
                throw new ExtensionFailure();
        } elseif (!is_null($value) && !is_bool($value) && !is_int($value) && !(is_float($value) && is_finite($value)))
            throw new ExtensionFailure();
    }

    public static function validateFormat( array $format ) : void
    {
        foreach ( $format as $key => $value ) {
            switch ( $key ) {
                case 'mode':
                    if ( ! in_array( $value, [ 'core', 'full' ], true ) )
                        throw new InvalidArgumentException( 'format.mode must be core or full.' );
                    break;
                case 'preset':
                    if ( ! is_string($value) || (!in_array( $value, [ 'bracketsmith', 'bracketsmith-legacy' ], true ) && !Catalog::id($value)) )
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
                case 'extensions':
                    if (!is_array($value) || $value !== array_values($value) || count($value) > 16)
                        throw new ExtensionFailure();
                    foreach ($value as $path)
                        if (!is_string($path))
                            throw new ExtensionFailure();
                    break;
                case 'customRules':
                    if (!$value instanceof stdClass)
                        throw new ExtensionFailure();
                    foreach ($value as $id => $active)
                        if (!Catalog::id($id) || !is_bool($active))
                            throw new ExtensionFailure();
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
