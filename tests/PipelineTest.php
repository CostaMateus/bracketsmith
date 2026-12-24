<?php

namespace BracketSmith\Tests;

use BracketSmith\BracketSmith;
use BracketSmith\Pipeline\Convergence;
use BracketSmith\Preset\Presets;
use BracketSmith\Configuration\Configuration;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use InvalidArgumentException;

final class PipelineTest extends TestCase
{
    public function test_convergence_counts_confirmation_and_rejects_cycles(): void
    {
        $passes = 0;
        $final = Convergence::stabilize( [ 'a' ], function ( array $state ) use ( &$passes ) {
            $passes++;
            return $passes === 1 ? [ 'b' ] : ( $passes === 2 ? [ 'c' ] : $state );
        } );
        $this->assertSame( [ 'c' ], $final );
        $this->assertSame( 3, $passes );
        $this->expectExceptionMessage( 'cycle detected' );
        Convergence::stabilize( [ 'a' ], static fn( array $state ) => $state === [ 'a' ] ? [ 'b' ] : [ 'a' ] );
    }

    public function test_convergence_fails_when_confirmation_exceeds_limit(): void
    {
        $passes = 0;
        try {
            Convergence::stabilize( [ 0 ], static function ( array $state ) use ( &$passes ) {
                $passes++;
                return [ $state[ 0 ] + 1 ];
            } );
            $this->fail( 'Non-convergence was accepted.' );
        } catch ( RuntimeException $error ) {
            $this->assertStringContainsString( 'four passes', $error->getMessage() );
            $this->assertSame( 4, $passes );
        }
    }

    public function test_conservative_risk_overrides_and_target_gates(): void
    {
        $options = [ 'preset' => 'bracketsmith', 'allowRisky' => false, 'rules' => (object) [] ];
        $rules = Presets::resolve( $options );
        foreach ( json_decode( file_get_contents( dirname( __DIR__ ) . '/resources/risky-rules.json' ), true ) as $rule )
            $this->assertFalse( $rules[ $rule ], $rule );
        $options[ 'allowRisky' ] = true;
        $options[ 'targetPhp' ] = '7.4';
        $options[ 'rules' ] = (object) [ 'strict_comparison' => true ];
        $rules = Presets::resolve( $options );
        $this->assertTrue( $rules[ 'strict_comparison' ] );
        $this->assertFalse( $rules[ 'mb_str_functions' ] );
        $options[ 'rules' ] = (object) [ 'modernize_strpos' => true ];
        $this->expectException( InvalidArgumentException::class );
        Presets::resolve( $options );
    }

    public function test_statistics_reset_for_run_and_accumulate_for_direct_calls(): void
    {
        $file = tempnam( sys_get_temp_dir(), 'bsm-stats' );
        try {
            file_put_contents( $file, '<?php return [1];' );
            $smith = new BracketSmith( true );
            ob_start();
            try {
                $this->assertTrue( $smith->run( [ $file ] ) );
                $this->assertSame( [ 'processed' => 1, 'changed' => 1 ], $smith->getStats() );
                $this->assertTrue( $smith->check( [ $file ] ) );
                $this->assertSame( [ 'processed' => 1, 'changed' => 1 ], $smith->getStats() );
                $this->assertTrue( $smith->processFile( $file ) );
                $this->assertSame( [ 'processed' => 2, 'changed' => 2 ], $smith->getStats() );
            } finally {
                ob_end_clean();
            }
        } finally {
            unlink( $file );
        }
    }
}
