<?php

namespace BracketSmith\Cache;

use RuntimeException;

/** @internal Content identity, never stored as raw input or environment values. */
final class Fingerprint
{
    private static function file( string $path ) : string
    {
        $hash = @hash_file( 'sha256', $path );
        if ( $hash === false )
            throw new RuntimeException( 'Cannot fingerprint runtime or package.' );
        return $hash;
    }

    public static function context( array $format, array $rules, array $selection, array $engine ) : string
    {
        if ( isset($format[ '_extensionMeta' ]) || PHP_VERSION_ID >= 80600 || ( $format[ 'rules' ] ?? (object) [] ) != (object) [] )
            throw new RuntimeException( 'Cache eligibility is not established for this context.' );
        $package = dirname( __DIR__, 2 );
        if ( !class_exists( \Composer\InstalledVersions::class ) ||
            !\Composer\InstalledVersions::isInstalled( 'costamateus/bracketsmith' ) )
            throw new RuntimeException( 'Cannot identify the installed package version.' );
        $metadata = [ \Composer\InstalledVersions::getPrettyVersion( 'costamateus/bracketsmith' ),
            \Composer\InstalledVersions::getReference( 'costamateus/bracketsmith' ), $package ];
        $identity = [];
        foreach ( [ 'src', 'resources' ] as $directory ) {
            $iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $package . '/' . $directory, \FilesystemIterator::SKIP_DOTS ) );
            foreach ( $iterator as $file ) {
                if ( !$file->isFile() || $file->isLink() )
                    throw new RuntimeException( 'Cannot identify package.' );
                $identity[ substr( $file->getPathname(), strlen( $package ) ) ] = self::file( $file->getPathname() );
            }
        }
        $identity[ 'composer.json' ] = self::file( $package . '/composer.json' );
        $identity[ 'bin/bracketsmith' ] = self::file( $package . '/bin/bracketsmith' );
        ksort( $identity, SORT_STRING );
        $ini = [];
        $iniPaths = array_filter( array_merge( [ php_ini_loaded_file() ], explode( ',', php_ini_scanned_files() ?: '' ) ) );
        foreach ( $iniPaths as $path )
            $ini[ trim( $path ) ] = self::file( trim( $path ) );
        $extensions = [];
        foreach ( get_loaded_extensions() as $extension )
            $extensions[ $extension ] = phpversion( $extension );
        ksort( $extensions, SORT_STRING );
        $modules = [];
        $extensionDir = ini_get( 'extension_dir' );
        if ( $extensionDir && is_dir( $extensionDir ) ) {
            $total = 0;
            foreach ( new \FilesystemIterator( $extensionDir, \FilesystemIterator::SKIP_DOTS ) as $file ) {
                if ( !$file->isFile() || !preg_match( '/\.(?:so|dll)$/iD', $file->getFilename() ) )
                    continue;
                $total += $file->getSize();
                if ( count( $modules ) >= 256 || $total > 134217728 )
                    throw new RuntimeException( 'Extension fingerprint limit exceeded.' );
                $modules[ $file->getFilename() ] = self::file( $file->getPathname() );
            }
        } elseif ( $extensionDir )
            throw new RuntimeException( 'Cannot resolve PHP extension directory.' );
        ksort( $modules, SORT_STRING );
        if ( ini_get( 'auto_append_file' ) || ini_get( 'auto_prepend_file' ) || getenv( 'LD_PRELOAD' ) || getenv( 'DYLD_INSERT_LIBRARIES' ) )
            throw new RuntimeException( 'PHP runtime context is not cache eligible.' );
        $environment = getenv();
        ksort( $environment, SORT_STRING );
        $settings = ini_get_all( null, false );
        ksort( $settings, SORT_STRING );
        return hash( 'sha256', serialize( [ 1, realpath( getcwd() ), $format, $rules, $selection, $metadata, $identity,
            $engine, PHP_VERSION, PHP_BINARY, self::file( PHP_BINARY ), PHP_SAPI, PHP_OS, PHP_INT_SIZE,
            $ini, $extensions, $modules, $settings, $environment ] ) );
    }

    public static function files( string $context, array $plan, string $contentKey ) : string
    {
        $hash = hash_init( 'sha256' );
        hash_update( $hash, $context );
        foreach ( $plan as $file )
            hash_update( $hash, serialize( [ $file[ 'path' ], $file[ 'relative' ], strlen( $file[ $contentKey ] ), hash( 'sha256', $file[ $contentKey ] ) ] ) );
        return hash_final( $hash );
    }
}
