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
        foreach ( array_keys( $this->env ) as $key ) {
            if ( in_array( strtoupper( $key ), [ 'GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR',
                'GIT_OBJECT_DIRECTORY', 'GIT_ALTERNATE_OBJECT_DIRECTORIES', 'GIT_CONFIG', 'GIT_CONFIG_COUNT',
                'GIT_CONFIG_PARAMETERS', 'GIT_EXEC_PATH', 'GIT_NAMESPACE', 'GIT_ATTR_SOURCE' ], true ) )
                $this->fail( 'GIT_REPOSITORY' );
            if ( stripos( $key, 'GIT_' ) === 0 )
                unset( $this->env[ $key ] );
        }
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
            !$this->samePath( $this->normalize( rtrim( $this->run( [ 'rev-parse', '--show-toplevel' ], 'GIT_REPOSITORY' ), "\r\n" ) ), $this->root ) )
            $this->fail( 'GIT_REPOSITORY' );
    }

    private function normalize( string $path ) : string
    {
        return rtrim( str_replace( DIRECTORY_SEPARATOR, '/', $path ), '/' );
    }

    private function samePath( string $a, string $b ) : bool
    {
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp( $a, $b ) === 0 : $a === $b;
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
        $linked = is_file( $gitdir );
        if ( $linked ) {
            $pointer = file_get_contents( $gitdir, false, null, 0, 4096 );
            if ( ! preg_match( '/^gitdir: ([^\r\n]+)\r?\n?$/D', $pointer, $matches ) )
                $this->fail( 'GIT_REPOSITORY' );
            $gitdir = $matches[ 1 ];
            if ( ! preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $gitdir ) )
                $gitdir = $this->root . '/' . $gitdir;
        }
        if ( is_link( $gitdir ) )
            $this->fail( 'GIT_REPOSITORY' );
        $gitdir = $this->safeMetadataPath( $gitdir );
        if ( $gitdir === false || ! is_dir( $gitdir ) )
            $this->fail( 'GIT_REPOSITORY' );
        $common = $gitdir;
        if ( is_link( $gitdir . '/commondir' ) )
            $this->fail( 'GIT_REPOSITORY' );
        if ( is_file( $gitdir . '/commondir' ) ) {
            $pointer = trim( file_get_contents( $gitdir . '/commondir', false, null, 0, 4096 ) );
            $common = $this->safeMetadataPath( preg_match( '~^(?:/|[A-Za-z]:[\\\\/])~', $pointer ) ? $pointer : $gitdir . '/' . $pointer );
            if ( $common === false )
                $this->fail( 'GIT_REPOSITORY' );
        }
        if ( $linked ) {
            $back = $gitdir . '/gitdir';
            if ( is_link( $back ) || !is_file( $back ) || filesize( $back ) > 4096 ||
                !$this->samePath( $this->normalize( dirname( $gitdir ) ), $this->normalize( $common . '/worktrees' ) ) ||
                !$this->samePath( $this->normalize( trim( file_get_contents( $back ) ) ), $this->root . '/.git' ) )
                $this->fail( 'GIT_REPOSITORY' );
        } elseif ( !$this->samePath( $this->normalize( $gitdir ), $this->root . '/.git' ) )
            $this->fail( 'GIT_REPOSITORY' );
        foreach ( [ $gitdir . '/index', $gitdir . '/HEAD', $common . '/objects', $common . '/refs', $common . '/info',
            $common . '/packed-refs', $common . '/info/attributes', $common . '/objects/info' ] as $metadata )
            if ( is_link( $metadata ) || ( file_exists( $metadata ) && $this->safeMetadataPath( $metadata ) === false ) )
                $this->fail( 'GIT_REPOSITORY' );
        foreach ( [ $common . '/objects/info/alternates', $common . '/objects/info/http-alternates' ] as $alternate )
            if ( file_exists( $alternate ) || is_link( $alternate ) )
                $this->fail( 'GIT_REPOSITORY' );
        foreach ( array_unique( [ $common . '/config', $gitdir . '/config.worktree' ] ) as $file ) {
            if ( is_link( $file ) )
                $this->fail( 'GIT_REPOSITORY' );
            if ( ! file_exists( $file ) )
                continue;
            if ( is_link( $file ) || ! is_file( $file ) || filesize( $file ) > 1048576 )
                $this->fail( 'GIT_REPOSITORY' );
            // Parse the explicit file without loading repository or included config.
            try {
                $records = $this->records( Process::run( [ $this->git, '--no-pager', 'config', '--file', $file, '--no-includes', '--null', '--list' ], dirname( $this->git ), 30, $this->env, true ) );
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

    /** Resolve lexical components while refusing redirected existing metadata paths. */
    private function safeMetadataPath( string $path )
    {
        $path = $this->normalize( $path );
        $walk = [];
        foreach ( explode( '/', $path ) as $part ) {
            if ( $part === '.' )
                continue;
            if ( $part === '..' ) {
                if ( count( $walk ) <= 1 )
                    return false;
                array_pop( $walk );
                continue;
            }
            $walk[] = $part;
            $current = implode( '/', $walk );
            if ( $current === '' || preg_match( '/^[A-Za-z]:$/D', $current ) )
                continue;
            if ( is_link( $current ) )
                return false;
            $real = realpath( $current );
            if ( $real === false || !$this->samePath( $this->normalize( $real ), $current ) )
                return false;
        }
        return realpath( $path );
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
            if ( ! preg_match( '/^[ MADRCU?!T]{2} /D', $record ) )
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
                if ( $scope === '' || $this->samePath( $path, $scope ) || $this->samePath( substr( $path, 0, strlen( $scope ) + 1 ), $scope . '/' ) )
                    $inScope = true;
            if ( ! $inScope )
                continue;
            if ( isset( $conflicts[ $path ] ) )
                $this->fail( 'GIT_CONFLICT' );
            $absolute = $this->root . '/' . $path;
            if ( ! file_exists( $absolute ) && ! is_link( $absolute ) )
                continue;
            if ( is_dir( $absolute ) && !is_link( $absolute ) )
                continue;
            $parent = dirname( $absolute );
            while ( !$this->samePath( $this->normalize( $parent ), $this->root ) ) {
                if ( file_exists( $parent . '/.git' ) || is_link( $parent . '/.git' ) )
                    continue 2;
                $next = dirname( $parent );
                if ( $next === $parent )
                    $this->fail( 'GIT_FAILURE' );
                $parent = $next;
            }
            $file = $finder->select( [ $absolute ] )[ 0 ];
            if ( !$this->samePath( $file[ 'relative' ], $path ) || isset( $selected[ $file[ 'relative' ] ] ) )
                $this->fail( 'GIT_FAILURE' );
            $selected[ $file[ 'relative' ] ] = true;
        }
        $result = array_keys( $selected );
        sort( $result, SORT_STRING );
        return $result;
    }

    public static function validReference( string $ref ) : bool
    {
        return $ref !== '' && strlen( $ref ) <= 1024 && $ref[ 0 ] !== '-' && ! preg_match( '/[\x00-\x20\x7f~^:?*\[\\\\]|\.\.|@\{|\/\//', $ref );
    }

    private static function hash( string $hash ) : bool
    {
        return (bool) preg_match( '/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $hash );
    }
}
