<?php

namespace BracketSmith\Cache;

use BracketSmith\Import\StrictJson;
use BracketSmith\Pipeline\ProcessFailure;

/** @internal One non-executable proof per canonical project, in private account storage. */
final class CacheStore
{
    private string $base;
    private string $directory;
    private string $record;
    private int $uid;
    private bool $windows;

    public function __construct( string $root )
    {
        $this->windows = DIRECTORY_SEPARATOR === '\\';
        if ( !$this->windows && !function_exists( 'posix_geteuid' ) )
            $this->fail( 'CACHE_UNAVAILABLE' );
        $this->uid = $this->windows ? 0 : posix_geteuid();
        $root = realpath( $root );
        if ( $root === false )
            $this->fail( 'CACHE_UNAVAILABLE' );
        $root = $this->normalize( $root );
        if ( $this->windows ) {
            $base = $this->normalize( getenv( 'LOCALAPPDATA' ) ?: '' );
            if ( !preg_match( '~^[A-Za-z]:/~', $base ) )
                $this->fail( 'CACHE_UNAVAILABLE' );
        } else {
            $base = getenv( 'XDG_CACHE_HOME' );
            if ( !$base || $base[ 0 ] !== '/' ) {
                $home = getenv( 'HOME' ) ?: '';
                if ( $home === '' || $home[ 0 ] !== '/' )
                    $this->fail( 'CACHE_UNAVAILABLE' );
                $base = rtrim( $home, '/' ) . '/.cache';
            }
        }
        if ( $base === '/.cache' || preg_match( '~(?:^|/)\.{1,2}(?:/|$)|//~', $base ) )
            $this->fail( 'CACHE_UNAVAILABLE' );
        $base = rtrim( $base, '/' );
        if ( $base === '' || $this->within( $base, $root ) )
            $this->fail( 'CACHE_UNAVAILABLE' );
        $this->base = $base;
        $this->directory = $base . '/bracketsmith/v1';
        if ( $this->within( $this->directory, $root ) )
            $this->fail( 'CACHE_UNAVAILABLE' );
        $this->record = $this->directory . '/' . hash( 'sha256', $this->windows ? strtolower( $root ) : $root ) . '.json';
    }

    private function normalize( string $path ) : string
    {
        return $this->windows ? str_replace( '\\', '/', $path ) : $path;
    }

    private function within( string $candidate, string $root ) : bool
    {
        if ( $this->windows ) {
            $candidate = strtolower( $candidate );
            $root = strtolower( $root );
        }
        return $candidate === $root || strpos( $candidate . '/', rtrim( $root, '/' ) . '/' ) === 0;
    }

    private function fail( string $code ) : void
    {
        throw new ProcessFailure( str_replace( '_', ' ', $code ), $code );
    }

    private function directory( bool $create ) : bool
    {
        if ( $this->windows )
            return WindowsCacheTrust::check( $this->directory, $this->base, $create ? 'create' : 'directory' );
        $current = '';
        foreach ( explode( '/', ltrim( $this->directory, '/' ) ) as $part ) {
            $current .= '/' . $part;
            clearstatcache( true, $current );
            $private = strpos( $current, $this->base . '/' ) === 0;
            $stat = @lstat( $current );
            if ( $stat === false ) {
                if ( !$create )
                    return false;
                if ( !@mkdir( $current, 0700 ) && !is_dir( $current ) )
                    $this->fail( 'CACHE_WRITE_FAILED' );
                clearstatcache( true, $current );
                $stat = @lstat( $current );
            }
            if ( !$stat || ( $stat[ 'mode' ] & 0170000 ) !== 0040000 || realpath( $current ) !== $current ||
                ( $private ? ( $stat[ 'uid' ] !== $this->uid || ( $stat[ 'mode' ] & 0777 ) !== 0700 ) :
                    ( !in_array( $stat[ 'uid' ], [ 0, $this->uid ], true ) || ( $stat[ 'mode' ] & 0022 ) !== 0 ) ) )
                $this->fail( 'CACHE_UNAVAILABLE' );
        }
        return true;
    }

    private function metadata() : ?array
    {
        if ( $this->windows && !WindowsCacheTrust::check( $this->record, $this->base, 'file' ) )
            return null;
        clearstatcache( true, $this->record );
        $stat = @lstat( $this->record );
        if ( $stat === false )
            return null;
        if ( !$this->windows && ( ( $stat[ 'mode' ] & 0170000 ) !== 0100000 || ( $stat[ 'mode' ] & 0777 ) !== 0600 ||
            $stat[ 'uid' ] !== $this->uid || $stat[ 'nlink' ] !== 1 || realpath( $this->record ) !== $this->record ) )
            $this->fail( 'CACHE_UNAVAILABLE' );
        return $stat;
    }

    private function sameIdentity( ?array $actual, array $expected ) : bool
    {
        if ( $actual === null )
            return false;
        foreach ( [ 'ino', 'dev', 'uid', 'mode', 'nlink', 'size', 'mtime' ] as $key )
            if ( $actual[ $key ] !== $expected[ $key ] )
                return false;
        return true;
    }

    public function read() : ?string
    {
        if ( !$this->directory( false ) || !( $stat = $this->metadata() ) )
            return null;
        if ( $stat[ 'size' ] > 65536 )
            $this->fail( 'CACHE_INVALID' );
        $handle = @fopen( $this->record, 'rb' );
        if ( $handle === false )
            $this->fail( 'CACHE_UNAVAILABLE' );
        try {
            $actual = fstat( $handle );
            if ( !$actual || $actual[ 'ino' ] !== $stat[ 'ino' ] || $actual[ 'dev' ] !== $stat[ 'dev' ] ||
                !$this->directory( false ) || !$this->sameIdentity( $this->metadata(), $stat ) )
                $this->fail( 'CACHE_UNAVAILABLE' );
            $raw = stream_get_contents( $handle, 65537 );
            if ( $raw === false || strlen( $raw ) !== $stat[ 'size' ] || strlen( $raw ) > 65536 )
                $this->fail( 'CACHE_INVALID' );
            try {
                $value = StrictJson::decode( $raw );
            } catch ( \Throwable $error ) {
                $this->fail( 'CACHE_INVALID' );
            }
            if ( !$value instanceof \stdClass || count( (array) $value ) !== 2 || ( $value->schema ?? null ) !== 1 ||
                !is_string( $value->fingerprint ?? null ) || !preg_match( '/^[0-9a-f]{64}$/D', $value->fingerprint ) )
                $this->fail( 'CACHE_INVALID' );
            return $value->fingerprint;
        } finally {
            fclose( $handle );
        }
    }

    public function write( string $fingerprint ) : void
    {
        if ( !preg_match( '/^[0-9a-f]{64}$/D', $fingerprint ) || !$this->directory( true ) )
            $this->fail( 'CACHE_WRITE_FAILED' );
        $this->metadata();
        $temporary = $this->directory . '/proof-' . bin2hex( random_bytes( 16 ) );
        $mask = umask( 0077 );
        try {
            $handle = @fopen( $temporary, 'xb' );
        } finally {
            umask( $mask );
        }
        if ( $handle === false )
            $this->fail( 'CACHE_WRITE_FAILED' );
        try {
            $data = json_encode( [ 'schema' => 1, 'fingerprint' => $fingerprint ], JSON_THROW_ON_ERROR );
            if ( fwrite( $handle, $data ) !== strlen( $data ) || !fflush( $handle ) )
                $this->fail( 'CACHE_WRITE_FAILED' );
            $stat = fstat( $handle );
            fclose( $handle );
            $handle = null;
            clearstatcache( true, $temporary );
            $current = @lstat( $temporary );
            if ( !$stat || !$current || $stat[ 'ino' ] !== $current[ 'ino' ] || $stat[ 'dev' ] !== $current[ 'dev' ] ||
                ( !$this->windows && ( $current[ 'nlink' ] !== 1 || ( $current[ 'mode' ] & 0777 ) !== 0600 ) ) ||
                !$this->directory( false ) || ( $this->windows && !WindowsCacheTrust::check( $temporary, $this->base, 'file' ) ) )
                $this->fail( 'CACHE_WRITE_FAILED' );
            $this->metadata();
            if ( !@rename( $temporary, $this->record ) )
                $this->fail( 'CACHE_WRITE_FAILED' );
        } finally {
            if ( is_resource( $handle ) )
                fclose( $handle );
            if ( $this->directory( false ) && is_file( $temporary ) && !is_link( $temporary ) )
                @unlink( $temporary );
        }
    }

    public function clear() : bool
    {
        if ( !$this->directory( false ) || !$this->metadata() )
            return false;
        if ( !$this->directory( false ) || !$this->metadata() || !@unlink( $this->record ) )
            $this->fail( 'CACHE_CLEAR_FAILED' );
        return true;
    }
}
