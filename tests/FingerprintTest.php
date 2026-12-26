<?php

namespace BracketSmith\Tests;

use BracketSmith\Cache\Fingerprint;
use PHPUnit\Framework\TestCase;

final class FingerprintTest extends TestCase
{
    public function test_fingerprint_tracks_bytes_paths_order_and_context(): void
    {
        $first = [ 'path' => '/project/a.php', 'relative' => 'a.php', 'original' => '<?php return 1;' ];
        $second = [ 'path' => '/project/b.php', 'relative' => 'b.php', 'original' => '<?php return 2;' ];
        $proof = Fingerprint::files( 'context', [ $first, $second ], 'original' );
        $this->assertSame( $proof, Fingerprint::files( 'context', [ $first, $second ], 'original' ) );
        $this->assertNotSame( $proof, Fingerprint::files( 'context', [ $second, $first ], 'original' ) );
        $this->assertNotSame( $proof, Fingerprint::files( 'other', [ $first, $second ], 'original' ) );
        $this->assertNotSame( $proof, Fingerprint::files( 'context', [ $first ], 'original' ) );
        $changed = $second;
        $changed[ 'original' ] = '<?php return 3;';
        $this->assertNotSame( $proof, Fingerprint::files( 'context', [ $first, $changed ], 'original' ) );
        $changed = $second;
        $changed[ 'relative' ] = 'c.php';
        $changed[ 'path' ] = '/project/c.php';
        $this->assertNotSame( $proof, Fingerprint::files( 'context', [ $first, $changed ], 'original' ) );
    }
}
