<?php

namespace BracketSmith\Filesystem;

use RuntimeException;
use FilesystemIterator;

/** @internal */
final class FullFileFinder
{
    private string $root;
    private array $exclude;
    private array $selected = [];

    public function __construct( string $root, array $exclude )
    {
        $canonical = realpath( $root );
        if ( $canonical === false || ! is_dir( $canonical ) )
            throw new RuntimeException( 'Cannot resolve the project root.' );
        $this->requireUnambiguous( $canonical );
        $this->root = $this->normalize( $canonical );
        $this->exclude = $exclude;
    }

    public function select( array $paths, bool $optional = false ) : array
    {
        $this->selected = [];
        foreach ( $paths as $path ) {
            if ( $optional && ! file_exists( $path ) && ! is_link( $path ) )
                continue;
            $this->visit( $path, true );
        }
        return array_values( $this->selected );
    }

    public function scope( string $path ) : string
    {
        $this->requireUnambiguous( $path );
        $real = realpath( $path );
        if ( $real !== false )
            $this->requireUnambiguous( $real );
        $canonical = $real === false ? null : $this->normalize( $real );
        $relative = $canonical === null ? null : $this->relative( $canonical );
        if ( $relative === null || $this->hasLink( $path, $canonical ) || $this->protected( $relative, is_dir( $path ) ) )
            throw new RuntimeException( 'Invalid, protected or missing full-mode path: ' . $path );
        if ( ! is_dir( $path ) )
            $this->select( [ $path ] );
        return $relative;
    }

    // Legacy Core keeps its file types and lexical reporting, but implicit
    // selections share the strict physical-root and link boundary.
    public function coreTarget( string $path ) : string
    {
        \BracketSmith\Extension\SafePath::localInput( $path );
        $this->requireUnambiguous( $path );
        clearstatcache( true );
        $real = realpath( $path );
        if ( $real !== false )
            $this->requireUnambiguous( $real );
        $canonical = $real === false ? null : $this->normalize( $real );
        $relative = $canonical === null ? null : $this->relative( $canonical );
        if ( $relative === null || $this->hasLink( $path, $canonical ) || $this->protected( $relative, is_dir( $path ) )
            || ( ! is_dir( $path ) && ! is_file( $path ) ) )
            throw new RuntimeException( 'Invalid, protected or missing full-mode path: ' . $path );
        if ( ! is_dir( $path ) ) {
            $stat = @stat( $real );
            if ( $stat === false || $stat[ 'nlink' ] !== 1 )
                throw new RuntimeException( 'Cannot select file or file has multiple hard links: ' . $path );
        }
        if ( DIRECTORY_SEPARATOR === '\\' ) {
            try {
                \BracketSmith\Extension\SafePath::windowsIdentity( $real, !is_dir( $real ) );
            } catch ( \Throwable $error ) {
                throw new RuntimeException( 'Invalid, protected or missing full-mode path: ' . $path, 0, $error );
            }
        }
        return $real;
    }

    public function coreProtected( string $path, bool $directory ) : bool
    {
        $absolute = $this->normalize( $path );
        if ( ! preg_match( '~^(?:/|[A-Za-z]:/)~', $absolute ) )
            $absolute = rtrim( $this->root, '/' ) . '/' . $absolute;
        $relative = $this->relative( $absolute );
        return $relative !== null && $this->protected( $relative, $directory );
    }

    public function excludedCandidate( string $path ) : bool
    {
        return $this->protected( $path, false ) || ! preg_match( '/\.php$/D', $path ) || preg_match( '/\.blade\.php$/iD', $path );
    }

    private function normalize( string $path ) : string
    {
        if ( DIRECTORY_SEPARATOR === '\\' )
            $path = str_replace( '\\', '/', $path );
        return rtrim( $path, '/' ) ?: '/';
    }

    // POSIX permits literal backslashes in names. The strict selector and
    // downstream tools must never reinterpret them as directory separators.
    // Fail closed rather than silently omit a potentially selected PHP file.
    private function requireUnambiguous( string $path ) : void
    {
        if ( DIRECTORY_SEPARATOR !== '\\' && strpos( $path, '\\' ) !== false )
            throw new RuntimeException( 'Invalid, protected or missing full-mode path: ' . $path );
    }

    private function key( string $path ) : string
    {
        return DIRECTORY_SEPARATOR === '\\' ? strtolower( $path ) : $path;
    }

    private function relative( string $path ) : ?string
    {
        $root = rtrim( $this->root, '/' );
        if ( $this->key( $path ) === $this->key( $this->root ) )
            return '';
        $prefix = $root . '/';
        if ( strpos( $this->key( $path ), $this->key( $prefix ) ) !== 0 )
            return null;
        return substr( $path, strlen( $prefix ) );
    }

    private function protected( string $relative, bool $directory ) : bool
    {
        $path = strtolower( $relative );
        if ( preg_match( '~(?:^|/)(?:\.git|vendor|node_modules|storage)(?:/|$)|(?:^|/)bootstrap/cache(?:/|$)~', $path ) )
            return true;
        $candidate = $relative . ( $directory ? '/' : '' );
        foreach ( $this->exclude as $pattern )
            if ( strpos( $candidate, str_replace( '\\', '/', $pattern ) ) !== false )
                return true;
        return false;
    }

    private function visit( string $path, bool $explicit ) : void
    {
        if ( $explicit )
            $this->requireUnambiguous( $path );
        clearstatcache( true );
        $real = realpath( $path );
        $canonical = $real === false ? null : $this->normalize( $real );
        $relative = $canonical === null ? null : $this->relative( $canonical );
        $directory = is_dir( $path );
        if ( $canonical === null || $relative === null || $this->hasLink( $path, $canonical )
            || $this->protected( $relative, $directory )
            || ( ! $directory && ( ! is_file( $path ) || ! preg_match( '/\.php$/D', $path ) || preg_match( '/\.blade\.php$/iD', $path ) ) ) ) {
            if ( $explicit )
                throw new RuntimeException( 'Invalid, protected or missing full-mode path: ' . $path );
            return;
        }
        // Never deduplicate or stage an eligible but ambiguous entry.
        $this->requireUnambiguous( $path );
        $this->requireUnambiguous( $canonical );
        if ( $directory ) {
            $iterator = new FilesystemIterator( $path, FilesystemIterator::SKIP_DOTS );
            foreach ( $iterator as $item )
                $this->visit( $item->getPathname(), false );
            return;
        }
        $stat = @stat( $real );
        if ( $stat === false || $stat[ 'nlink' ] > 1 )
            throw new RuntimeException( 'Cannot select file or file has multiple hard links: ' . $path );
        $this->selected[ $this->key( $canonical ) ] = [ 'path' => $real, 'relative' => $relative ];
    }

    // Check every lexical component, not just the final entry. A junction whose
    // resolved target differs from the lexical path is rejected as well.
    private function hasLink( string $path, string $canonical ) : bool
    {
        $absolute = $this->normalize( $path );
        if ( ! preg_match( '~^(?:/|[A-Za-z]:/)~', $absolute ) )
            $absolute = rtrim( $this->root, '/' ) . '/' . $absolute;
        $parts = explode( '/', $absolute );
        $walk = [];
        foreach ( $parts as $part ) {
            if ( $part === '.' )
                continue;
            if ( $part === '..' ) {
                if ( count( $walk ) <= 1 )
                    return true;
                array_pop( $walk );
                continue;
            }
            $walk[] = $part;
            $prefix = implode( '/', $walk );
            if ( $prefix !== '' && is_link( $prefix ) )
                return true;
        }
        return $this->key( $this->normalize( implode( '/', $walk ) ) ) !== $this->key( $canonical );
    }
}
