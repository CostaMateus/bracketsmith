<?php

namespace BracketSmith;

use Exception;
use RuntimeException;
use InvalidArgumentException;
use BracketSmith\Filesystem\CoreFileFinder;
use BracketSmith\Reporting\ConsoleReporter;
use BracketSmith\Reporting\ExecutionReport;
use BracketSmith\Pipeline\FullPipeline;
use BracketSmith\Filesystem\FullFileFinder;
use BracketSmith\Filesystem\GitSelection;
use BracketSmith\Command\RunContext;
use BracketSmith\Preset\Presets;
use BracketSmith\Formatter\PhpCsFixerFormatter;

class BracketSmith
{
    /**
     * Directories/files to process
     *
     * @var array
     */
    private array $include = [
        "app/",
        "config/",
        "database/",
        "lang/",
        "routes/",
    ];

    private bool $custom_include = false;
    private bool $trusted_include = false;
    private ?FullFileFinder $scopedCore = null;

    /**
     * Patterns of directories/files to skip
     *
     * @var array
     */
    private array $exclude = [
        "vendor/",
        "storage/",
        "bootstrap/cache/",
        "node_modules/",
        ".git/",
    ];

    /**
     * Counter of processed files
     *
     * @var int
     */
    private int $processed_count = 0;

    /**
     * Counter of changed files
     *
     * @var int
     */
    private int $changed_count = 0;

    private bool $dry_run;
    private bool $verbose;
    private bool $checking = false;

    /**
     * Constructor
     *
     * @param bool $dry_run
     * @param bool $verbose
     */
    public function __construct(
        bool $dry_run = false,
        bool $verbose = false
    ) {
        $this->dry_run = $dry_run;
        $this->verbose = $verbose;
        $this->loadConfig();
    }

    private array $format;

    private function loadConfig() : void
    {
        $config = \BracketSmith\Configuration\Configuration::load();
        $this->include = $config[ 'include' ];
        $this->exclude = $config[ 'exclude' ];
        $this->custom_include = $config[ 'customInclude' ];
        $this->format = $config[ 'format' ];
        if ( ( RunContext::$active->cache ?? null ) !== null && $this->format[ 'mode' ] !== 'full' )
            throw new InvalidArgumentException( 'Cache options require full mode.' );
        if (isset($this->format[ '_extensionMeta' ]) && RunContext::$active)
            RunContext::$active->bypassExtensions();
        if ( $report = ExecutionReport::active() ) {
            $report->mode = $this->format[ 'mode' ];
            $report->extensions = $this->format[ '_extensionMeta' ] ?? null;
        }
    }

    /**
     * Executes processing on all configured directories
     *
     * @param array $files_from_cli
     *
     * @return bool Success or general failure
     */
    public function run( array $files_from_cli = [] ) : bool
    {
        $this->processed_count = 0;
        $this->changed_count = 0;
        $full = $this->format[ 'mode' ] === 'full';
        $this->log( $this->checking ? ( $full ? "Checking PHP formatting..." : "Checking PHP array formatting..." ) : ( $full ? "Processing PHP formatting..." : "🔧 Processing array spacing..." ) );

        $context = RunContext::$active;
        $incremental = $context && $context->strategy !== null;
        $paths = $files_from_cli ?: $this->include;
        $optional = $files_from_cli === [] && !$this->custom_include;
        if (isset($this->format[ '_extensionMeta' ]))
            try {
                foreach ($paths as $path)
                    \BracketSmith\Extension\SafePath::localInput($path);
            } catch (\Throwable $error) {
                if ($report = ExecutionReport::active())
                    $report->failure($error);
                $this->reportError(ExecutionReport::failureCode($error));
                return false;
            }
        if ( $context )
            $context->scope( $paths, $optional, $this->exclude );
        if ( $incremental ) {
            try {
                if ( $full )
                    Presets::resolve( $this->format );
                $files_from_cli = ( new GitSelection( getcwd() ) )->select( $paths, $optional, $this->exclude, $context->reference );
                $context->selection = [ 'strategy' => $context->strategy, 'selected' => count( $files_from_cli ) ];
            } catch ( \Throwable $error ) {
                if ( $report = ExecutionReport::active() )
                    $report->failure( $error );
                return false;
            }
        }
        if ( $full )
            $success = $this->processFull( $incremental ? $files_from_cli : $paths, !$incremental && $optional );
        elseif ( !$incremental && !$files_from_cli && !$this->trusted_include )
        {
            $success = true;
            try {
                $finder = new FullFileFinder( getcwd(), $this->exclude );
                $operations = $this->format[ '_customOperations' ] ?? [];
                $selected = $operations
                    ? array_column( $finder->select( $paths, $optional ), 'path' )
                    : ( new CoreFileFinder() )->scoped( $finder, $paths, $this->exclude, $optional );
                $this->scopedCore = $finder;
                foreach ( $selected as $path )
                    if ( !$this->processFile( $path ) )
                        $success = false;
            } catch ( \Throwable $error ) {
                if ( $report = ExecutionReport::active() )
                    $report->diagnostic( 'error', 'PATH_REJECTED', 'Path rejected.' );
                $this->reportError( 'PATH_REJECTED' );
                $success = false;
            } finally {
                $this->scopedCore = null;
            }
        }
        else
        {
            $success = true;

            // If files were passed via CLI, only process them
            if ( $incremental || ! empty( $files_from_cli ) )
            {
                foreach ( $files_from_cli as $file ) {
                    if ( $incremental ) {
                        try {
                            ( new FullFileFinder( getcwd(), $this->exclude ) )->select( [ $file ] );
                        } catch ( \Throwable $error ) {
                            if ( $report = ExecutionReport::active() )
                                $report->failure( $error, $file );
                            $success = false;
                            continue;
                        }
                    }
                    if ( ! $this->processFile( $file ) )
                        $success = false;
                }
            }
            else
            {
                foreach ( $this->include as $directory )
                {
                    if ( ! $this->custom_include && ! file_exists( $directory ) )
                    {
                        $this->log( "⚠️ Directory not found: " . $directory );
                        continue;
                    }

                    if ( ! $this->processFile( $directory ) )
                        $success = false;
                }
            }

        }
        if ( $this->checking )
        {
            $this->log( sprintf( "%d files checked.", $this->processed_count ) );
            $this->log( $this->changed_count
                ? sprintf( "%d files require formatting. Run bracketsmith to fix formatting issues.", $this->changed_count )
                : ( $success ? "All files are correctly formatted." : "Check did not complete successfully." ) );
        }
        else
            $this->log( $this->getSummary() );

        return $success;
    }

    public function check( array $files_from_cli = [] ) : bool
    {
        $this->checking = true;
        try
        {
            return $this->run( $files_from_cli );
        }
        finally
        {
            $this->checking = false;
        }
    }

    /**
     * Process a specific directory
     *
     * @param string $dir_path
     *
     * @return bool
     */
    public function processDirectory( string $dir_path ) : bool
    {
        if (!$this->localExtensionPath($dir_path))
            return false;
        if ( $this->format[ 'mode' ] === 'full' )
        {
            if ( ! is_dir( $dir_path ) )
            {
                $this->reportError( 'Directory not found: ' . $dir_path );
                return false;
            }
            return $this->processFull( [ $dir_path ] );
        }
        if (!empty($this->format[ '_customOperations' ])) {
            try {
                $files = (new FullFileFinder(getcwd(), $this->exclude))->select([ $dir_path ]);
                $success = true;
                foreach ($files as $file)
                    if (!$this->processFile($file[ 'path' ]))
                        $success = false;
                return $success;
            } catch (\Throwable $error) {
                if ($report = ExecutionReport::active())
                    $report->failure($error);
                $this->reportError(ExecutionReport::failureCode($error));
                return false;
            }
        }
        if ( ! is_dir( $dir_path ) )
        {
            $this->reportError( "⚠️ Directory not found: " . $dir_path );

            return false;
        }

        try
        {
            return ( new CoreFileFinder() )->traverse( $dir_path, $this->exclude, function ( string $file ) {
                return $this->processFile( $file );
            } );
        }
        catch ( Exception $e )
        {
            $this->reportError( sprintf( "❌ Error processing directory %s: ", $dir_path ) . $e->getMessage() );
            if ( $report = ExecutionReport::active() )
                $report->failure( $e, $dir_path );

            return false;
        }
    }

    /**
     * Process a specific file or directory
     *
     * @param string $path
     *
     * @return bool
     */
    public function processFile( string $path ) : bool
    {
        if (!$this->localExtensionPath($path))
            return false;
        if ( $this->format[ 'mode' ] === 'full' )
            return $this->processFull( [ $path ] );
        if ( ! file_exists( $path ) )
        {
            $this->reportError(isset($this->format[ '_extensionMeta' ]) ? 'Path not found.' : "❌ Path not found: " . $path );
            if ( $report = ExecutionReport::active() )
                $report->diagnostic( 'error', 'PATH_REJECTED', 'Path not found.', $path );

            return false;
        }

        // If it's a directory, process it recursively
        if ( is_dir( $path ) ) {
            if ( $this->scopedCore !== null ) {
                if ( $report = ExecutionReport::active() )
                    $report->diagnostic( 'error', 'PATH_REJECTED', 'Path rejected.', $path );
                $this->reportError( 'PATH_REJECTED' );
                return false;
            }
            return $this->processDirectory( $path );
        }

        // Process single file
        $this->processed_count++;
        $report = ExecutionReport::active();
        $entry = $report ? $report->begin( $path ) : null;

        try
        {
            $operations = $this->format[ '_customOperations' ] ?? [];
            $strict = ( RunContext::$active->strategy ?? null ) !== null || (bool) $operations || $this->scopedCore !== null;
            if (isset($this->format[ '_extensionMeta' ]) && preg_match('/\.json$/iD', $path))
                throw new \BracketSmith\Extension\ExtensionFailure('PATH_REJECTED');
            $finder = $this->scopedCore ?? ( $strict ? new FullFileFinder( getcwd(), $this->exclude ) : null );
            $target = $this->scopedCore !== null && !$operations
                ? $finder->coreTarget( $path )
                : ( $strict ? $finder->select( [ $path ] )[ 0 ][ 'path' ] : realpath( $path ) );
            if ( $target === false || ! is_file( $target ) )
                throw new RuntimeException( "Not a local file: " . $path );

            if ($operations)
                $target = \BracketSmith\Extension\SafePath::file(\BracketSmith\Extension\SafePath::cwd(), $target, '.php');
            $snapshot = null;
            if ($operations)
                [ $content, $snapshot ] = \BracketSmith\Extension\SafePath::read($target, \BracketSmith\Extension\Catalog::MAX_SOURCE, 'RESOURCE_LIMIT');
            else
                $content = @file_get_contents( $target );

            if ( $content === false )
                throw new RuntimeException( "Cannot read file: " . $path );

            $writer = new AtomicFileWriter();
            $snapshot = $strict ? $writer->verify( $target, $path, $content, $snapshot ) : null;
            if ( $strict && $snapshot[ 'nlink' ] !== 1 )
                throw new RuntimeException( 'File has multiple hard links: ' . $path );
            $new_content = $operations
                ? (new \BracketSmith\Pipeline\CorePipeline())->format($content, $operations)
                : ( new \BracketSmith\Formatter\BracketFormatter() )->format( $content );

            if ( $strict ) {
                $checked = $this->scopedCore !== null && !$operations ? $finder->coreTarget( $path ) : $finder->select( [ $path ] )[ 0 ][ 'path' ];
                if ( $checked !== $target )
                    throw new RuntimeException( 'File identity changed during processing: ' . $path );
                $writer->verify( $target, $path, $content, $snapshot );
            }

            if ( $content !== $new_content )
            {
                \BracketSmith\Formatter\Tokenizer::read( $new_content, TOKEN_PARSE );
                if ( ! $this->dry_run && ! $this->checking )
                {
                    $writer->replace( $target, $path, $content, $new_content, $snapshot );

                    $this->verboseLog( "✅ Processed: " . $path );
                }
                elseif ( $this->checking )
                    $this->log( "Would reformat: " . $path );
                else
                {
                    $this->verboseLog( "🔍 Would be processed: " . $path );
                }

                $this->changed_count++;
                if ( $report )
                    $report->finish( $entry, ( $this->dry_run || $this->checking ) ? 'would_change' : 'changed', $content, $new_content );

                return true;
            }

            $this->verboseLog( "⏭️ No changes needed: " . $path );
            if ( $report )
                $report->finish( $entry, 'unchanged' );

            return true;
        }
        catch ( Exception | \ParseError $e )
        {
            $this->reportError(isset($this->format[ '_extensionMeta' ]) ? ExecutionReport::failureCode($e) : sprintf("❌ Error processing file %s: ", $path) . $e->getMessage());
            if ( $report ) {
                $report->finish( $entry, 'failed' );
                $report->failure($e, isset($this->format[ '_extensionMeta' ]) ? null : $path);
            }

            return false;
        }
    }

    private function localExtensionPath(string $path): bool
    {
        if (!isset($this->format[ '_extensionMeta' ]))
            return true;
        try {
            \BracketSmith\Extension\SafePath::localInput($path);
            return true;
        } catch (\Throwable $error) {
            if ($report = ExecutionReport::active())
                $report->failure($error);
            $this->reportError(ExecutionReport::failureCode($error));
            return false;
        }
    }

    private function processFull( array $paths, bool $optional = false ) : bool
    {
        $report = ExecutionReport::active();
        $entries = [];
        $activeEntry = null;
        $activePath = null;
        try
        {
            $plan = ( new FullPipeline() )->prepare( $paths, $optional, $this->exclude, $this->format, function ( int $count ) {
                $this->processed_count += $count;
            } );
            if ( $report )
                foreach ( $plan as $index => $file )
                    $entries[ $index ] = $report->begin( $file[ 'relative' ] );
            $writer = new AtomicFileWriter();
            $finder = new FullFileFinder( getcwd(), $this->exclude );
            // Validate every snapshot before the first replacement.
            foreach ( $plan as $index => $file )
            {
                $activeEntry = $entries[ $index ] ?? null;
                $activePath = $file[ 'relative' ];
                $finder->select( [ $file[ 'path' ] ] );
                $writer->verify( $file[ 'path' ], $file[ 'relative' ], $file[ 'original' ], $file[ 'stat' ] );
            }
            foreach ( $plan as $index => $file )
            {
                $path = $file[ 'relative' ];
                $activeEntry = $entries[ $index ] ?? null;
                $activePath = $path;
                if ( $file[ 'original' ] === $file[ 'output' ] )
                {
                    $this->verboseLog( "No changes needed: " . $path );
                    if ( $report )
                        $report->finish( $activeEntry, 'unchanged' );
                    continue;
                }
                if ( ! $this->dry_run && ! $this->checking )
                {
                    $finder->select( [ $file[ 'path' ] ] );
                    $writer->replace( $file[ 'path' ], $path, $file[ 'original' ], $file[ 'output' ], $file[ 'stat' ] );
                    $this->verboseLog( "Processed: " . $path );
                }
                elseif ( $this->checking )
                    $this->log( "Would reformat: " . $path );
                else
                    $this->verboseLog( "Would be processed: " . $path );
                $this->changed_count++;
                if ( $report )
                    $report->finish( $activeEntry, ( $this->dry_run || $this->checking ) ? 'would_change' : 'changed', $file[ 'original' ], $file[ 'output' ] );
            }
            $context = RunContext::$active;
            if ( $context && ( $context->cache[ 'status' ] ?? null ) === 'miss' && !$this->checking && !$this->dry_run ) {
                // Verify the final selected set and its bytes before publishing any proof.
                $selected = $finder->select( $paths, $optional );
                if ( array_column( $selected, 'path' ) === array_column( $plan, 'path' ) ) {
                    foreach ( $plan as $file )
                        $writer->verify( $file[ 'path' ], $file[ 'relative' ], $file[ 'output' ], $file[ 'original' ] === $file[ 'output' ] ? $file[ 'stat' ] : null );
                    $context->finish( $plan, $this->format, Presets::resolve( $this->format ), new PhpCsFixerFormatter() );
                }
            }
            return true;
        }
        catch ( \Throwable $error )
        {
            if ( $report ) {
                if ( $activeEntry !== null )
                    $report->finish( $activeEntry, 'failed' );
                $report->failure($error, isset($this->format[ '_extensionMeta' ]) ? null : $activePath);
            }
            if ( ! $report || ( ! $report->json && ! $report->diff && RunContext::$active === null ) )
                fwrite( STDERR, 'BracketSmith: ' . ConsoleReporter::safe(isset($this->format[ '_extensionMeta' ]) ? ExecutionReport::failureCode($error) : $error->getMessage()) . "\n" );
            return false;
        }
    }

    /**
     * Configure custom include paths
     *
     * @param array $include
     *
     * @return self
     */
    public function setInclude( array $include ) : self
    {
        if ( array_keys( $include ) !== array_keys( array_values( $include ) ) )
            throw new InvalidArgumentException( "include must be a list of paths." );
        foreach ( $include as $path )
            if ( ! is_string( $path ) || trim( $path ) === '' )
                throw new InvalidArgumentException( "include paths must be non-empty strings." );

        $this->include = $include;
        $this->custom_include = true;
        $this->trusted_include = true;

        return $this;
    }

    /**
     * Get execution statistics
     *
     * @return array
     */
    public function getStats() : array
    {
        return [
            "processed" => $this->processed_count,
            "changed"   => $this->changed_count,
        ];
    }

    /**
     * Get execution summary
     *
     * @return string
     */
    private function getSummary() : string
    {
        return ConsoleReporter::summary( $this->dry_run, $this->changed_count, $this->processed_count );
    }

    private function reportError( string $message ) : void
    {
        ConsoleReporter::error( $message, $this->checking );
    }

    /**
     * Normal log
     *
     * @param string $message
     *
     * @return void
     */
    private function log( string $message ) : void
    {
        ConsoleReporter::log( $message );
    }

    /**
     * Verbose log (only if verbose is active)
     *
     * @param string $message
     *
     * @return void
     */
    private function verboseLog( string $message ) : void
    {
        if ( $this->verbose )
            ConsoleReporter::log( $message );
    }
}
