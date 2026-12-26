<?php

namespace BracketSmith;

use RuntimeException;

/** @internal */
final class AtomicFileWriter
{
    public function verify( string $target, string $path, string $content, ?array $expected = null ) : array
    {
        clearstatcache( true, $target );
        $metadata = @stat( $target );
        $canonical = realpath( $target );
        $same_path = $canonical !== false && ( DIRECTORY_SEPARATOR === '\\' ? strcasecmp( $canonical, $target ) === 0 : $canonical === $target );
        if (isset($expected[ '_nativeIdentity' ]) &&
            \BracketSmith\Extension\SafePath::windowsIdentity($target, true) !== $expected[ '_nativeIdentity' ])
            throw new RuntimeException("File identity changed during processing: " . $path);
        if ( $expected !== null && ( ! $same_path || is_link( $target ) ) )
            throw new RuntimeException( "File identity changed during processing: " . $path );
        if ( $metadata === false || @file_get_contents( $target, false, null, 0, strlen($content) + 1 ) !== $content
            || ( $expected !== null && ( $metadata[ 'dev' ] !== $expected[ 'dev' ] || $metadata[ 'ino' ] !== $expected[ 'ino' ]
                || $metadata[ 'nlink' ] !== $expected[ 'nlink' ] || $metadata[ 'mode' ] !== $expected[ 'mode' ]
                || $metadata[ 'uid' ] !== $expected[ 'uid' ] || $metadata[ 'gid' ] !== $expected[ 'gid' ]
                || $metadata[ 'mtime' ] !== $expected[ 'mtime' ] ) ) )
            throw new RuntimeException( "File changed during processing: " . $path );
        if (isset($expected[ '_nativeIdentity' ]))
            $metadata[ '_nativeIdentity' ] = $expected[ '_nativeIdentity' ];
        return $metadata;
    }

    public function replace( string $target, string $path, string $content, string $new_content, ?array $expected = null ) : void
    {
        clearstatcache( true, $target );
        $metadata = $this->verify( $target, $path, $content, $expected );
        if ( $metadata === false || ! is_writable( $target ) )
            throw new RuntimeException( "Cannot replace file: " . $path );
        if ( $metadata[ 'nlink' ] > 1 )
            throw new RuntimeException( "Refusing to replace a file with multiple hard links: " . $path );

        $temporary = null;
        try
        {
            $temporary = @tempnam( dirname( $target ), 'bsm' );
            if ( $temporary === false || realpath( dirname( $temporary ) ) !== dirname( $target ) )
                throw new RuntimeException( "Cannot create a temporary file beside: " . $path );
            if ( @file_put_contents( $temporary, $new_content ) !== strlen( $new_content ) )
                throw new RuntimeException( "Cannot write complete temporary file for: " . $path );
            if ( fileowner( $temporary ) !== $metadata[ 'uid' ] && ! @chown( $temporary, $metadata[ 'uid' ] ) )
                throw new RuntimeException( "Cannot preserve file owner: " . $path );
            if ( filegroup( $temporary ) !== $metadata[ 'gid' ] && ! @chgrp( $temporary, $metadata[ 'gid' ] ) )
                throw new RuntimeException( "Cannot preserve file group: " . $path );
            if ( ! @chmod( $temporary, $metadata[ 'mode' ] & 07777 ) )
                throw new RuntimeException( "Cannot preserve file permissions: " . $path );

            // Detect observed edits; this is not a cross-process lock.
            $this->verify( $target, $path, $content, $expected ?? $metadata );
            if ( ! @rename( $temporary, $target ) )
                throw new RuntimeException( "Cannot replace original file: " . $path );
        }
        finally
        {
            if ( is_string( $temporary ) && file_exists( $temporary ) )
                @unlink( $temporary );
        }

    }
}
