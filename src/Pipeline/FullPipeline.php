<?php

namespace BracketSmith\Pipeline;

use BracketSmith\AtomicFileWriter;
use BracketSmith\Command\RunContext;
use BracketSmith\Filesystem\FullFileFinder;
use BracketSmith\Formatter\BracketFormatter;
use BracketSmith\Formatter\PhpCsFixerFormatter;
use BracketSmith\Preset\Presets;
use RuntimeException;
use BracketSmith\Extension\Whitespace;
use BracketSmith\Extension\SafePath;
use BracketSmith\Extension\Catalog;

/** @internal */
final class FullPipeline
{
    public function prepare( array $paths, bool $optional, array $exclude, array $format, callable $selected ) : array
    {
        $rules = Presets::resolve( $format );
        $engine = new PhpCsFixerFormatter();
        $finder = new FullFileFinder( getcwd(), $exclude );
        $files = $finder->select( $paths, $optional );
        $selected( count( $files ) );
        $directory = sys_get_temp_dir() . '/bracketsmith-full-' . bin2hex( random_bytes( 16 ) );
        if ( ! @mkdir( $directory, 0700 ) )
            throw new RuntimeException( 'Cannot create isolated formatting directory.' );
        try {
            if ( ! @mkdir( $directory . '/files', 0700 ) )
                throw new RuntimeException( 'Cannot create isolated file directory.' );
            $engine->prepare( $directory, $rules, $format[ 'allowRisky' ], $format[ 'targetPhp' ] ?? null, isset($format[ '_extensionMeta' ]) );
            $operations = $format[ '_customOperations' ] ?? [];
            $writer = new AtomicFileWriter();
            foreach ( $files as $index => &$file ) {
                $path = $file[ 'path' ];
                $finder->select( [ $path ] );
                $snapshot = null;
                if ($operations) {
                    $path = SafePath::file(SafePath::root(getcwd()), $path, '.php');
                    [ $content, $snapshot ] = SafePath::read($path, Catalog::MAX_SOURCE, 'RESOURCE_LIMIT');
                } else
                    $content = @file_get_contents($path);
                if ( $content === false )
                    throw new RuntimeException( 'Cannot read file: ' . $path );
                $file[ 'stat' ] = $writer->verify( $path, $path, $content, $snapshot );
                if ( $file[ 'stat' ][ 'nlink' ] > 1 )
                    throw new RuntimeException( 'File has multiple hard links: ' . $path );
                $file[ 'original' ] = $content;
            }
            unset( $file );
            $context = RunContext::$active;
            if ( $context && $context->hit( $files, $format, $rules, $engine ) ) {
                foreach ( $files as &$file )
                    $file[ 'output' ] = $file[ 'original' ];
                unset( $file );
                return $files;
            }
            if ( $files === [] ) {
                // Force engine rule validation even with no selected PHP files.
                $this->write( $directory . '/files/probe.php', "<?php\n" );
                $engine->format( $directory );
                return [];
            }
            return $this->formatStaged($directory, $engine, $files, $operations, (bool) $operations, isset($format[ '_extensionMeta' ]));
        } finally {
            $this->remove( $directory );
        }
    }

    public function formatSource(string $source, string $filename, array $format): string
    {
        Whitespace::limit($source);
        $rules = Presets::resolve($format);
        $engine = new PhpCsFixerFormatter();
        $directory = sys_get_temp_dir() . '/bracketsmith-full-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700))
            throw new RuntimeException('Cannot create isolated formatting directory.');
        try {
            if (!@mkdir($directory . '/files', 0700))
                throw new RuntimeException('Cannot create isolated file directory.');
            $engine->prepare($directory, $rules, $format[ 'allowRisky' ], $format[ 'targetPhp' ] ?? null, true);
            $plan = $this->formatStaged($directory, $engine, [ [ 'path' => $filename, 'original' => $source ] ], $format[ '_customOperations' ] ?? [], true, true);
            return $plan[ 0 ][ 'output' ];
        } finally {
            $this->remove($directory);
        }
    }

    private function formatStaged(string $directory, PhpCsFixerFormatter $engine, array $files, array $operations, bool $bounded, bool $matchRuntime): array
    {
        $initial = array_column($files, 'original');
        $staged = [];
        $lint = new SyntaxValidator( $directory, $matchRuntime );
        foreach ( $files as $index => &$file ) {
            // Unique directories preserve basenames without collisions.
            $folder = $directory . '/files/' . $index;
            if ( ! @mkdir( $folder, 0700 ) )
                throw new RuntimeException( 'Cannot prepare staged file.' );
            $file[ 'staged' ] = $folder . '/' . basename( $file[ 'path' ] );
            $this->write( $file[ 'staged' ], $file[ 'original' ] );
            $staged[ $file[ 'staged' ] ] = $file[ 'original' ];
        }
        unset( $file );
        $lint->validate( $staged );
        $native = new BracketFormatter();
        $final = Convergence::stabilize( $initial, function () use ( $files, $directory, $engine, $native, $lint, $operations, $bounded ) {
            $engine->format( $directory );
            $next = [];
            $staged = [];
            foreach ( $files as $index => $file ) {
                $content = $bounded ? @file_get_contents($file[ 'staged' ], false, null, 0, Catalog::MAX_SOURCE + 1) : @file_get_contents( $file[ 'staged' ] );
                if ($bounded && is_string($content))
                    Whitespace::limit($content);
                if ( $content === false )
                    throw new RuntimeException( 'Cannot read staged output.' );
                $content = $native->format( $content );
                if ($bounded)
                    Whitespace::limit($content);
                if ($operations)
                    $content = Whitespace::format($content, $operations);
                $this->write( $file[ 'staged' ], $content );
                $staged[ $file[ 'staged' ] ] = $content;
                $next[ $index ] = $content;
            }
            $lint->validate( $staged );
            return $next;
        } );
        $plan = [];
        foreach ( $files as $index => $file ) {
            unset( $file[ 'staged' ] );
            $file[ 'output' ] = $final[ $index ];
            $plan[] = $file;
        }
        return $plan;
    }

    private function write( string $path, string $content ) : void
    {
        if ( @file_put_contents( $path, $content ) !== strlen( $content ) )
            throw new RuntimeException( 'Cannot write staged file.' );
    }

    private function remove( string $directory ) : void
    {
        foreach ( new \FilesystemIterator( $directory, \FilesystemIterator::SKIP_DOTS ) as $file ) {
            if ( $file->isDir() && ! $file->isLink() )
                $this->remove( $file->getPathname() );
            else
                @unlink( $file->getPathname() );
        }
        if ( ! @rmdir( $directory ) )
            throw new RuntimeException( 'Cannot clean isolated formatting directory.' );
    }
}
