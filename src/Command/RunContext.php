<?php

namespace BracketSmith\Command;

use BracketSmith\Cache\CacheStore;
use BracketSmith\Cache\Fingerprint;
use BracketSmith\Formatter\PhpCsFixerFormatter;
use BracketSmith\Reporting\ExecutionReport;
use BracketSmith\Pipeline\ProcessFailure;

/** @internal CLI-scoped options, never enabled by the facade or configuration. */
final class RunContext
{
    public static ?self $active = null;
    public ?string $strategy;
    public ?string $reference;
    public ?array $selection = null;
    public ?array $cache = null;
    private bool $preview;
    private ?CacheStore $store = null;
    private ?string $context = null;
    private array $scope = [];

    public function __construct( array $options, array $values, bool $preview )
    {
        $this->strategy = isset( $options[ 'dirty' ] ) ? 'dirty' : ( isset( $values[ 'changed-since' ] ) ? 'changed-since' : null );
        $this->reference = $values[ 'changed-since' ] ?? null;
        $this->preview = $preview;
        if ( isset( $options[ 'cache' ] ) )
            $this->cache = [ 'status' => 'bypassed', 'write' => $preview ? 'not_requested' : 'skipped' ];
        elseif ( isset( $options[ 'no-cache' ] ) )
            $this->cache = [ 'status' => 'disabled', 'write' => 'not_requested' ];
    }

    public function scope( array $paths, bool $optional, array $exclude ) : void
    {
        $this->scope = [ $this->strategy, $this->reference, $paths, $optional, $exclude ];
    }

    private function warn( string $code ) : void
    {
        $report = ExecutionReport::active();
        if ( $report )
            $report->diagnostic( 'warning', $code, str_replace( '_', ' ', ucfirst( strtolower( $code ) ) ) . '.' );
    }

    public function bypassExtensions(): void
    {
        if ($this->cache !== null && $this->cache[ 'status' ] !== 'disabled') {
            $this->cache = [ 'status' => 'bypassed', 'write' => 'skipped' ];
            $this->warn('CACHE_UNAVAILABLE');
        }
    }

    public function hit( array $plan, array $format, array $rules, PhpCsFixerFormatter $engine ) : bool
    {
        if (isset($format[ '_extensionMeta' ]))
            return false;
        if ( $this->cache === null || $this->cache[ 'status' ] === 'disabled' || !$plan )
            return false;
        try {
            $this->context = Fingerprint::context( $format, $rules, $this->scope, $engine->fingerprint() );
            $this->store = new CacheStore( getcwd() );
            try {
                $proof = $this->store->read();
            } catch ( ProcessFailure $error ) {
                $this->warn( $error->diagnostic );
                if ( $error->diagnostic !== 'CACHE_INVALID' ) {
                    $this->store = null;
                    return false;
                }
                $proof = null;
            }
            $hit = $proof === Fingerprint::files( $this->context, $plan, 'original' );
            $this->cache[ 'status' ] = $hit ? 'hit' : 'miss';
            return $hit;
        } catch ( \Throwable $error ) {
            $this->warn( 'CACHE_UNAVAILABLE' );
            $this->store = null;
            return false;
        }
    }

    public function finish( array $plan, array $format, array $rules, PhpCsFixerFormatter $engine ) : void
    {
        if ( !$this->store || $this->preview || $this->cache[ 'status' ] !== 'miss' || !$plan )
            return;
        try {
            if ( $this->context !== Fingerprint::context( $format, $rules, $this->scope, $engine->fingerprint() ) )
                throw new \RuntimeException( 'Context changed.' );
            $this->store->write( Fingerprint::files( $this->context, $plan, 'output' ) );
            $this->cache[ 'write' ] = 'stored';
        } catch ( \Throwable $error ) {
            $this->cache[ 'write' ] = 'failed';
            $this->warn( 'CACHE_WRITE_FAILED' );
        }
    }

    public function metadata() : array
    {
        $result = [];
        if ( $this->selection !== null )
            $result[ 'selection' ] = $this->selection;
        if ( $this->cache !== null )
            $result[ 'cache' ] = $this->cache;
        return $result;
    }
}
