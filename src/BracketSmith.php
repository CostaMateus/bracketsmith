<?php

namespace BracketSmith;

use Exception;
use RuntimeException;
use InvalidArgumentException;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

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

    /**
     * Load configuration from bracketsmith.json file in project root
     *
     * @return void
     */
    private function loadConfig() : void
    {
        $config_file = getcwd() . DIRECTORY_SEPARATOR . 'bracketsmith.json';

        if ( ! file_exists( $config_file ) )
            return; // Use defaults

        $json = @file_get_contents( $config_file );

        if ( $json === false )
            throw new InvalidArgumentException( "Cannot read bracketsmith.json." );

        $config = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );

        if ( ! $config instanceof \stdClass )
            throw new InvalidArgumentException( "bracketsmith.json must contain an object." );

        $config = (array) $config;

        $unknown = array_diff( array_keys( $config ), [ 'include', 'exclude' ] );
        if ( $unknown !== [] )
            throw new InvalidArgumentException( "Unknown configuration keys: " . implode( ', ', $unknown ) );

        foreach ( [ 'include', 'exclude' ] as $key )
        {
            if ( ! array_key_exists( $key, $config ) )
                continue;

            if ( ! is_array( $config[ $key ] ) )
                throw new InvalidArgumentException( "$key must be a list of paths." );

            foreach ( $config[ $key ] as $path )
                if ( ! is_string( $path ) || trim( $path ) === '' )
                    throw new InvalidArgumentException( "$key paths must be non-empty strings." );

            $this->{$key} = $config[ $key ];
            if ( $key === 'include' )
                $this->custom_include = true;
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
        $this->log( $this->checking ? "Checking PHP array formatting..." : "🔧 Processing array spacing..." );

        $success = true;

        // If files were passed via CLI, only process them
        if ( ! empty( $files_from_cli ) )
        {
            foreach ( $files_from_cli as $file )
                if ( ! $this->processFile( $file ) )
                    $success = false;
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
        if ( ! is_dir( $dir_path ) )
        {
            $this->reportError( "⚠️ Directory not found: " . $dir_path );

            return false;
        }

        try
        {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dir_path,
                    RecursiveDirectoryIterator::SKIP_DOTS
                )
            );

            $success = true;

            foreach ( $iterator as $file )
            {
                if ( $file->isFile() && $file->getExtension() === "php" )
                {
                    $file_path = $file->getPathname();

                    // Skips files in specific directories
                    if ( $this->shouldSkipFile( $file_path ) )
                        continue;

                    if ( ! $this->processFile( $file_path ) )
                        $success = false;
                }
            }

            return $success;
        }
        catch ( Exception $e )
        {
            $this->reportError( sprintf( "❌ Error processing directory %s: ", $dir_path ) . $e->getMessage() );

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
        if ( ! file_exists( $path ) )
        {
            $this->reportError( "❌ Path not found: " . $path );

            return false;
        }

        // If it's a directory, process it recursively
        if ( is_dir( $path ) )
            return $this->processDirectory( $path );

        // Process single file
        $this->processed_count++;

        try
        {
            $target = realpath( $path );
            if ( $target === false || ! is_file( $target ) )
                throw new RuntimeException( "Not a local file: " . $path );

            $content = @file_get_contents( $target );

            if ( $content === false )
                throw new RuntimeException( "Cannot read file: " . $path );

            $new_content = ( new \BracketSmith\Formatter\BracketFormatter() )->format( $content );

            if ( $content !== $new_content )
            {
                token_get_all( $new_content, TOKEN_PARSE );
                if ( ! $this->dry_run && ! $this->checking )
                {
                    ( new AtomicFileWriter() )->replace( $target, $path, $content, $new_content );

                    $this->verboseLog( "✅ Processed: " . $path );
                }
                elseif ( $this->checking )
                    $this->log( "Would reformat: " . $path );
                else
                {
                    $this->verboseLog( "🔍 Would be processed: " . $path );
                }

                $this->changed_count++;

                return true;
            }

            $this->verboseLog( "⏭️ No changes needed: " . $path );

            return true;
        }
        catch ( Exception | \ParseError $e )
        {
            $this->reportError( sprintf( "❌ Error processing file %s: ", $path ) . $e->getMessage() );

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
     * Checks if a file should be skipped
     *
     * @param string $file_path
     *
     * @return bool
     */
    private function shouldSkipFile( string $file_path ) : bool
    {
        $file_path = str_replace( '\\', '/', $file_path );

        foreach ( $this->exclude as $exclude_pattern )
            if ( strpos( $file_path, str_replace( '\\', '/', $exclude_pattern ) ) !== false )
                return true;

        return false;
    }

    /**
     * Get execution summary
     *
     * @return string
     */
    private function getSummary() : string
    {
        if ( $this->dry_run )
            return sprintf( "🔍 Verification completed: %d of %d files would require changes.", $this->changed_count, $this->processed_count );

        return sprintf( "✅ Processing completed: %d of %d files were changed.", $this->changed_count, $this->processed_count );
    }

    private function reportError( string $message ) : void
    {
        if ( $this->checking )
            fwrite( STDERR, $message . "\n" );
        else
            $this->log( $message );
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
        echo $message . "\n";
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
            echo $message . "\n";
    }
}
