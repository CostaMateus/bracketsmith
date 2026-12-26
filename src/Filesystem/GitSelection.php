<?php

namespace BracketSmith\Filesystem;

use BracketSmith\Pipeline\Process;
use BracketSmith\Pipeline\ProcessFailure;

/** @internal */
final class GitSelection
{
    private string $root;
    private string $git;
    private array $env;

    public function __construct( string $root )
    {
        $this->root = $this->normalize( realpath( $root ) ?: $root );
        $this->env = getenv();
        foreach ( array_keys( $this->env ) as $key )
            if ( stripos( $key, 'GIT_' ) === 0 )
                unset( $this->env[ $key ] );
        $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $this->env[ 'GIT_CONFIG_NOSYSTEM' ] = '1';
        $this->env[ 'GIT_CONFIG_GLOBAL' ] = $null;
        $this->env[ 'GIT_OPTIONAL_LOCKS' ] = '0';
        $this->env[ 'GIT_NO_LAZY_FETCH' ] = '1';
        $this->env[ 'GIT_TERMINAL_PROMPT' ] = '0';
        $this->env[ 'GIT_ALLOW_PROTOCOL' ] = '';
        $this->env[ 'GIT_PAGER' ] = 'cat';
        $this->env[ 'LC_ALL' ] = 'C';
        $this->git = $this->executable();
        $this->preflight();
        if ( trim( $this->run( [ 'rev-parse', '--is-inside-work-tree' ], 'GIT_REPOSITORY' ) ) !== 'true' ||
            $this->normalize( rtrim( $this->run( [ 'rev-parse', '--show-toplevel' ], 'GIT_REPOSITORY' ), "\r\n" ) ) !== $this->root )
            $this->fail( 'GIT_REPOSITORY' );
    }

    private function normalize( string $path ) : string
    {
        return rtrim( str_replace( DIRECTORY_SEPARATOR, '/', $path ), '/' );
    }

    private function fail( string $code ) : void
    {
        throw new ProcessFailure( str_replace( '_', ' ', $code ), $code );
    }

    private function executable() : string
    {
        foreach ( explode( PATH_SEPARATOR, getenv( 'PATH' ) ?: '' ) as $directory ) {
            if ( ! preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $directory ) )
                continue;
            $candidate = realpath( $directory . ( DIRECTORY_SEPARATOR === '\\' ? '/git.exe' : '/git' ) );
            if ( $candidate !== false && is_file( $candidate ) && is_executable( $candidate ) &&
                strpos( strtolower( $this->normalize( $candidate ) ), strtolower( $this->root . '/' ) ) !== 0 )
                return $candidate;
        }
        $this->fail( 'GIT_UNAVAILABLE' );
        throw new \LogicException();
    }

    private function run( array $args, string $code = 'GIT_FAILURE' ) : string
    {
        try {
            return Process::run( array_merge( [ $this->git, '--no-pager', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=' . ( DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null' ), '-c', 'core.untrackedCache=false' ], $args ), $this->root, 30, $this->env, true );
        } catch ( \Throwable $error ) {
            $this->fail( $code );
            throw new \LogicException();
        }
    }

    private function preflight() : void
    {
        $gitdir = $this->root . '/.git';
        if ( is_link( $gitdir ) )
            $this->fail( 'GIT_REPOSITORY' );
        if ( is_file( $gitdir ) ) {
            $pointer = file_get_contents( $gitdir, false, null, 0, 4096 );
            if ( ! preg_match( '/^gitdir: ([^\r\n]+)\r?\n?$/D', $pointer, $matches ) )
                $this->fail( 'GIT_REPOSITORY' );
            $gitdir = $matches[ 1 ];
            if ( ! preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $gitdir ) )
                $gitdir = $this->root . '/' . $gitdir;
        }
        if ( is_link( $gitdir ) )
            $this->fail( 'GIT_REPOSITORY' );
        $gitdir = realpath( $gitdir );
        if ( $gitdir === false || ! is_dir( $gitdir ) )
            $this->fail( 'GIT_REPOSITORY' );
        $common = $gitdir;
        if ( is_link( $gitdir . '/commondir' ) )
            $this->fail( 'GIT_REPOSITORY' );
        if ( is_file( $gitdir . '/commondir' ) ) {
            $pointer = trim( file_get_contents( $gitdir . '/commondir', false, null, 0, 4096 ) );
            $common = realpath( $gitdir . '/' . $pointer );
            if ( $common === false )
                $this->fail( 'GIT_REPOSITORY' );
        }
        foreach ( array_unique( [ $common . '/config', $gitdir . '/config.worktree' ] ) as $file ) {
            if ( ! file_exists( $file ) )
                continue;
            if ( is_link( $file ) || ! is_file( $file ) || filesize( $file ) > 1048576 )
                $this->fail( 'GIT_REPOSITORY' );
            // Parse the explicit file without loading repository or included config.
            try {
                $records = $this->records( Process::run( [ $this->git, '--no-pager', 'config', '--file', $file, '--no-includes', '--null', '--list' ], sys_get_temp_dir(), 30, $this->env, true ) );
            } catch ( \Throwable $error ) {
                $this->fail( 'GIT_REPOSITORY' );
            }
            foreach ( $records as $record ) {
                $key = strtolower( explode( "\n", $record, 2 )[ 0 ] );
                // Conservative allowlist: no executable helpers, filters, includes, partial clone, or redirection.
                if ( ! preg_match( '/^(?:core\.(?:repositoryformatversion|filemode|bare|logallrefupdates|ignorecase|precomposeunicode|symlinks|autocrlf|eol|safecrlf|protectntfs|protecthfs)|extensions\.(?:worktreeconfig|objectformat)|remote\.[^.]+\.(?:url|fetch|pushurl)|branch\..+\.(?:remote|merge)|user\.(?:name|email))$/D', $key ) )
                    $this->fail( 'GIT_REPOSITORY' );
            }
        }
    }

    private function records( string $bytes ) : array
    {
        if ( $bytes === '' )
            return [];
        if ( strlen( $bytes ) > 16777216 || substr( $bytes, -1 ) !== "\0" )
            $this->fail( 'GIT_FAILURE' );
        $records = explode( "\0", substr( $bytes, 0, -1 ) );
        if ( count( $records ) > 100000 )
            $this->fail( 'GIT_FAILURE' );
        return $records;
    }

    private function path( string $path ) : string
    {
        if ( $path === '' || preg_match( '~(?:^/|^[A-Za-z]:|(?:^|/)\.{1,2}(?:/|$)|//)~', $path ) || strpos( $path, '\\' ) !== false )
            $this->fail( 'GIT_FAILURE' );
        return $path;
    }

    public function select( array $paths, bool $optional, array $exclude, ?string $reference ) : array
    {
        $candidates = $conflicts = $submodules = [];
        foreach ( $this->records( $this->run( [ 'status', '--porcelain=v1', '-z', '--untracked-files=all', '--no-renames', '--ignore-submodules=all' ] ) ) as $record ) {
            if ( ! preg_match( '/^[ MADRCU?!]{2} /D', $record ) )
                $this->fail( 'GIT_FAILURE' );
            $path = $this->path( substr( $record, 3 ) );
            $candidates[ $path ] = true;
            if ( in_array( substr( $record, 0, 2 ), [ 'DD', 'AU', 'UD', 'UA', 'DU', 'AA', 'UU' ], true ) )
                $conflicts[ $path ] = true;
        }
        foreach ( $this->records( $this->run( [ 'ls-files', '--stage', '-z' ] ) ) as $record ) {
            if ( strpos( $record, '160000 ' ) === 0 )
                $submodules[] = $this->path( explode( "\t", $record, 2 )[ 1 ] ?? '' );
        }
        if ( $reference !== null ) {
            if ( ! self::validReference( $reference ) )
                $this->fail( 'GIT_REFERENCE' );
            $ref = trim( $this->run( [ 'rev-parse', '--verify', '--end-of-options', $reference . '^{commit}' ], 'GIT_REFERENCE' ) );
            $head = trim( $this->run( [ 'rev-parse', '--verify', 'HEAD^{commit}' ], 'GIT_REFERENCE' ) );
            if ( ! self::hash( $ref ) || ! self::hash( $head ) )
                $this->fail( 'GIT_REFERENCE' );
            $base = trim( $this->run( [ 'merge-base', '--all', $ref, $head ], 'GIT_REFERENCE' ) );
            if ( ! self::hash( $base ) )
                $this->fail( 'GIT_REFERENCE' );
            foreach ( $this->records( $this->run( [ 'diff', '--name-only', '-z', '--no-renames', '--no-ext-diff', '--no-textconv', $base, $head, '--' ] ) ) as $path )
                $candidates[ $this->path( $path ) ] = true;
        }
        $finder = new FullFileFinder( $this->root, $exclude );
        $scopes = [];
        foreach ( $paths as $scope ) {
            $absolute = preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $scope ) ? $scope : $this->root . '/' . $scope;
            if ( $optional && ! file_exists( $absolute ) && ! is_link( $absolute ) )
                continue;
            $scopes[] = $finder->scope( $absolute );
        }
        $selected = [];
        foreach ( array_keys( $candidates ) as $path ) {
            foreach ( $submodules as $submodule )
                if ( $path === $submodule || strpos( $path, $submodule . '/' ) === 0 )
                    continue 2;
            if ( $finder->excludedCandidate( $path ) )
                continue;
            $inScope = false;
            foreach ( $scopes as $scope )
                if ( $scope === '' || $path === $scope || strpos( $path, $scope . '/' ) === 0 )
                    $inScope = true;
            if ( ! $inScope )
                continue;
            if ( isset( $conflicts[ $path ] ) )
                $this->fail( 'GIT_CONFLICT' );
            $absolute = $this->root . '/' . $path;
            if ( ! file_exists( $absolute ) && ! is_link( $absolute ) )
                continue;
            $file = $finder->select( [ $absolute ] )[ 0 ];
            if ( isset( $selected[ $file[ 'relative' ] ] ) )
                $this->fail( 'GIT_FAILURE' );
            $selected[ $file[ 'relative' ] ] = true;
        }
        $result = array_keys( $selected );
        sort( $result, SORT_STRING );
        return $result;
    }

    public static function validReference( string $ref ) : bool
    {
        return $ref !== '' && strlen( $ref ) <= 1024 && $ref[ 0 ] !== '-' && ! preg_match( '/[\x00-\x20\x7f]|\.\.|\^[@!\-]/', $ref );
    }

    private static function hash( string $hash ) : bool
    {
        return (bool) preg_match( '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $hash );
    }
}
