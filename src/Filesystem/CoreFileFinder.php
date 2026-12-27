<?php

namespace BracketSmith\Filesystem;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** @internal */
final class CoreFileFinder
{
    public function traverse( string $directory, array $exclude, callable $process ) : bool
    {
        $iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, RecursiveDirectoryIterator::SKIP_DOTS ) );
        $success = true;
        foreach ( $iterator as $file ) {
            if ( ! $file->isFile() || $file->getExtension() !== 'php' )
                continue;
            $path = $file->getPathname();
            if ( $this->excluded( $path, $exclude ) )
                continue;
            if ( ! $process( $path ) )
                $success = false;
        }
        return $success;
    }

    /** Preflight the entire implicit selection without reading source bytes. */
    public function scoped( FullFileFinder $finder, array $paths, array $exclude, bool $optional ) : array
    {
        $selected = [];
        foreach ( $paths as $path ) {
            if ( $optional && !file_exists( $path ) && !is_link( $path ) )
                continue;
            $this->collect( $finder, $path, $exclude, $selected );
        }
        return $selected;
    }

    private function collect( FullFileFinder $finder, string $path, array $exclude, array &$selected ) : void
    {
        $target = $finder->coreTarget( $path );
        if ( !is_dir( $target ) ) {
            $selected[] = $path;
            return;
        }
        $iterator = new \FilesystemIterator( $path, \FilesystemIterator::SKIP_DOTS );
        foreach ( $iterator as $file ) {
            $entry = $file->getPathname();
            $directory = $file->isDir();
            if ( $this->excluded( $entry . ( $directory ? '/' : '' ), $exclude ) || $finder->coreProtected( $entry, $directory ) )
                continue;
            if ( $directory || ( $file->getExtension() === 'php' && ( $file->isFile() || $file->isLink() ) ) )
                $this->collect( $finder, $entry, $exclude, $selected );
        }
    }

    private function excluded( string $path, array $exclude ) : bool
    {
        $path = str_replace( '\\', '/', $path );
        foreach ( $exclude as $pattern )
            if ( strpos( $path, str_replace( '\\', '/', $pattern ) ) !== false )
                return true;
        return false;
    }
}
