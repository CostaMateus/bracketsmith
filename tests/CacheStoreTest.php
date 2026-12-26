<?php

namespace BracketSmith\Tests;

use BracketSmith\Cache\CacheStore;
use PHPUnit\Framework\TestCase;

final class CacheStoreTest extends TestCase
{
    public function test_private_record_round_trip_and_clear(): void
    {
        if ( DIRECTORY_SEPARATOR === '\\' || !function_exists( 'posix_geteuid' ) || !getenv( 'HOME' ) )
            $this->markTestSkipped( 'POSIX ownership test.' );
        $base = getenv( 'HOME' ) . '/bsm-cache-test-' . bin2hex( random_bytes( 8 ) );
        $previous = getenv( 'XDG_CACHE_HOME' );
        putenv( 'XDG_CACHE_HOME=' . $base );
        mkdir( $base, 0700 );
        try {
            $store = new CacheStore( getcwd() );
            $fingerprint = hash( 'sha256', 'test' );
            $this->assertNull( $store->read() );
            $this->assertSame( [], glob( $base . '/*' ) );
            $store->write( $fingerprint );
            $this->assertSame( $fingerprint, $store->read() );
            $this->assertTrue( $store->clear() );
            $this->assertFalse( $store->clear() );
        } finally {
            putenv( $previous === false ? 'XDG_CACHE_HOME' : 'XDG_CACHE_HOME=' . $previous );
            foreach ( glob( $base . '/bracketsmith/v1/*' ) ?: [] as $file )
                unlink( $file );
            if ( is_dir( $base . '/bracketsmith/v1' ) ) rmdir( $base . '/bracketsmith/v1' );
            if ( is_dir( $base . '/bracketsmith' ) ) rmdir( $base . '/bracketsmith' );
            rmdir( $base );
        }
    }
}
