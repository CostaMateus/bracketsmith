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

    private function excluded( string $path, array $exclude ) : bool
    {
        $path = str_replace( '\\', '/', $path );
        foreach ( $exclude as $pattern )
            if ( strpos( $path, str_replace( '\\', '/', $pattern ) ) !== false )
                return true;
        return false;
    }
}
