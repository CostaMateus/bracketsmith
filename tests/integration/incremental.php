<?php

// Consumer-level incremental and exact-set cache contract. No source repository is modified.
if ( $argc !== 3 || !in_array( $argv[ 2 ], [ 'core', 'full' ], true ) )
    throw new InvalidArgumentException( 'Usage: incremental.php proxy core|full' );
$proxy = realpath( $argv[ 1 ] );
$root = sys_get_temp_dir() . '/bsm-incremental-' . bin2hex( random_bytes( 10 ) );
$windows = DIRECTORY_SEPARATOR === '\\';
$variable = $windows ? 'LOCALAPPDATA' : 'XDG_CACHE_HOME';
$previous = getenv( $variable );
$home = getenv( $windows ? 'LOCALAPPDATA' : 'HOME' );
$cache = $home . '/bsm-incremental-cache-' . bin2hex( random_bytes( 10 ) );
$cwd = getcwd();
mkdir( $root, 0700 );
$checks = 0;

function run( array $args ) : array
{
    $out = tmpfile();
    $err = tmpfile();
    $process = proc_open( $args, [ 0 => [ 'pipe', 'r' ], 1 => $out, 2 => $err ], $pipes, null, null, [ 'bypass_shell' => true ] );
    if ( !is_resource( $process ) )
        throw new RuntimeException( 'Process start failed.' );
    fclose( $pipes[ 0 ] );
    $code = proc_close( $process );
    rewind( $out );
    rewind( $err );
    $result = [ $code, stream_get_contents( $out ), stream_get_contents( $err ) ];
    fclose( $out );
    fclose( $err );
    return $result;
}

function expect( $expected, $actual, string $label ) : void
{
    global $checks;
    $checks++;
    if ( $expected !== $actual )
        throw new RuntimeException( $label . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

function cli( array $args, int $expected ) : array
{
    global $proxy;
    [ $code, $out, $err ] = run( array_merge( [ PHP_BINARY, $proxy, '--output=json' ], $args ) );
    expect( $expected, $code, implode( ' ', $args ) . ': ' . $out . $err );
    expect( '', $err, 'JSON stderr' );
    return json_decode( $out, true, 64, JSON_THROW_ON_ERROR );
}

function git( array $args ) : string
{
    [ $code, $out, $err ] = run( array_merge( [ 'git' ], $args ) );
    expect( 0, $code, 'Git fixture: ' . $err );
    return $out;
}

function removeTree( string $path ) : void
{
    if ( !is_dir( $path ) || is_link( $path ) )
        return;
    foreach ( new FilesystemIterator( $path, FilesystemIterator::SKIP_DOTS ) as $item ) {
        if ( $item->isDir() && !$item->isLink() )
            removeTree( $item->getPathname() );
        else {
            if ( DIRECTORY_SEPARATOR === '\\' && !$item->isLink() )
                chmod( $item->getPathname(), 0600 );
            unlink( $item->getPathname() );
        }
    }
    rmdir( $path );
}

try {
    chdir( $root );
    mkdir( 'app' );
    file_put_contents( 'app/a.php', '<?php return [1];' );
    git( [ 'init', '-q' ] );
    git( [ 'add', 'app/a.php' ] );
    file_put_contents( 'app/other file.php', '<?php return [2];' );
    file_put_contents( 'app/view.blade.php', '<?php return [3];' );
    file_put_contents( '.gitignore', 'ignored.php' );
    file_put_contents( 'app/ignored.php', '<?php return [9];' );
    $index = hash_file( 'sha256', '.git/index' );
    $r = cli( [ '--dirty', '--check' ], 2 );
    expect( [ 'strategy' => 'dirty', 'selected' => 2 ], $r[ 'result' ][ 'selection' ], 'Dirty set' );
    expect( $index, hash_file( 'sha256', '.git/index' ), 'Index unchanged' );
    expect( '<?php return [1];', file_get_contents( 'app/a.php' ), 'Check is read-only' );
    $r = cli( [ '--dirty', 'app/a.php' ], 0 );
    expect( 1, $r[ 'result' ][ 'selection' ][ 'selected' ], 'Positional restriction' );
    expect( '<?php return [2];', file_get_contents( 'app/other file.php' ), 'Unselected source untouched' );
    git( [ '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qam', 'fixture' ] );
    git( [ 'tag', 'base' ] );
    file_put_contents( 'app/a.php', '<?php return [5];' );
    git( [ '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qam', 'second' ] );
    $r = cli( [ '--changed-since=base', '--check' ], 2 );
    expect( [ 'strategy' => 'changed-since', 'selected' => 2 ], $r[ 'result' ][ 'selection' ], 'Committed plus dirty' );
    expect( 'GIT_REFERENCE', cli( [ '--changed-since=not-a-real-ref' ], 1 )[ 'diagnostics' ][ 0 ][ 'code' ], 'Unknown ref' );
    git( [ 'config', 'filter.malicious.clean', 'invalid-external-command' ] );
    expect( 'GIT_REPOSITORY', cli( [ '--dirty' ], 1 )[ 'diagnostics' ][ 0 ][ 'code' ], 'External filter rejected' );
    git( [ 'config', '--remove-section', 'filter.malicious' ] );

    if ( $argv[ 2 ] === 'full' && PHP_VERSION_ID < 80600 ) {
        if ( !$home )
            throw new RuntimeException( 'No account storage configured.' );
        putenv( $variable . '=' . $cache );
        // The namespace must not exist after preview or explicit disable.
        $r = cli( [ '--full', '--cache', '--check', 'app/a.php' ], 2 );
        expect( false, file_exists( $cache ), 'Preview creates no cache directory' );
        expect( 'not_requested', $r[ 'result' ][ 'cache' ][ 'write' ], 'Preview cache write' );
        $r = cli( [ '--full', '--no-cache', 'app/a.php' ], 0 );
        expect( [ 'status' => 'disabled', 'write' => 'not_requested' ], $r[ 'result' ][ 'cache' ], 'Disabled cache' );
        expect( false, file_exists( $cache ), 'Disabled cache creates no directory' );
        if ( !is_dir( $cache ) ) mkdir( $cache, 0700 );
        $r = cli( [ '--full', '--cache', 'app/a.php' ], 0 );
        if ( $windows && $r[ 'result' ][ 'cache' ][ 'status' ] !== 'miss' ) {
            // Debug only this isolated CI fixture, never consumer diagnostics.
            $script = dirname( __DIR__, 2 ) . '/resources/cache-trust.ps1';
            [ $nativeCode, $nativeOut, $nativeErr ] = run( [ getenv( 'SystemRoot' ) . '/System32/WindowsPowerShell/v1.0/powershell.exe',
                '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'RemoteSigned', '-File', $script,
                '-Path', $cache . '/bracketsmith/v1', '-Base', $cache, '-Project', getcwd(), '-Operation', 'directory', '-Diagnostic' ] );
            echo 'Native fixture proof: ' . $nativeCode . ' ' . trim( $nativeOut ) . "\n";
            echo 'Cache diagnostics: ' . json_encode( $r[ 'diagnostics' ] ) . "\n";
            require dirname( $proxy, 2 ) . '/autoload.php';
            try {
                $format = [ 'mode' => 'full', 'preset' => 'bracketsmith', 'allowRisky' => false, 'rules' => (object) [] ];
                \BracketSmith\Cache\Fingerprint::context( $format, \BracketSmith\Preset\Presets::resolve( $format ), [], (new \BracketSmith\Formatter\PhpCsFixerFormatter())->fingerprint() );
                echo "Runtime fingerprint: available\n";
            } catch ( \Throwable $error ) {
                echo "Runtime fingerprint: unavailable\n";
            }
        }
        expect( [ 'status' => 'miss', 'write' => 'stored' ], $r[ 'result' ][ 'cache' ], 'Cold exact-set proof' );
        $r = cli( [ '--full', '--cache', '--check', 'app/a.php' ], 0 );
        expect( [ 'status' => 'hit', 'write' => 'not_requested' ], $r[ 'result' ][ 'cache' ], 'Warm proof' );
        $mtime = filemtime( 'app/a.php' );
        $content = file_get_contents( 'app/a.php' );
        file_put_contents( 'app/a.php', str_replace( '5', '6', $content ) );
        touch( 'app/a.php', $mtime );
        $r = cli( [ '--full', '--cache', '--check', 'app/a.php' ], 0 );
        expect( 'miss', $r[ 'result' ][ 'cache' ][ 'status' ], 'Same size and mtime, different bytes' );
        expect( true, cli( [ '--clear-cache' ], 0 )[ 'result' ][ 'cleared' ], 'Clear own record' );
        expect( false, cli( [ '--clear-cache' ], 0 )[ 'result' ][ 'cleared' ], 'Clear idempotent' );
        putenv( $variable . '=' . $root );
        $r = cli( [ '--full', '--cache', 'app/a.php' ], 0 );
        expect( 'bypassed', $r[ 'result' ][ 'cache' ][ 'status' ], 'Project cache path refused' );
        expect( 'CACHE_UNAVAILABLE', $r[ 'diagnostics' ][ 0 ][ 'code' ], 'Unsafe cache warning' );
    }
    // Distinct POSIX names must never alias a directory separator in strict selection.
    if (!$windows) {
        mkdir('identity');
        mkdir('identity/sub');
        $literal = 'identity/sub\\f.php';
        $normal = 'identity/sub/f.php';
        $dirty = '<?php return [9];';
        file_put_contents($literal, '<?php return [ 8 ];');
        file_put_contents($normal, '<?php return [ 9 ];');
        git([ 'add', '--', $literal, $normal ]);
        git([ '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'identity fixture' ]);
        git([ 'tag', 'identity-base' ]);
        file_put_contents($normal, $dirty);
        $index = hash_file('sha256', '.git/index');
        $before = [ hash_file('sha256', $literal), hash_file('sha256', $normal), filemtime($literal), filemtime($normal) ];
        foreach ([ '--dirty', '--changed-since=identity-base' ] as $selection) {
            foreach ([ [], [ '--check' ], [ '--dry-run' ], [ '--diff' ] ] as $operation) {
                $args = array_merge([ $selection, '--' . $argv[ 2 ] ], $operation, [ $literal ]);
                expect('PATH_REJECTED', cli($args, 1)[ 'diagnostics' ][ 0 ][ 'code' ], 'Ambiguous incremental scope refused');
                expect($index, hash_file('sha256', '.git/index'), 'Ambiguous scope preserves index');
            }
        }
        if ($argv[ 2 ] === 'full' && PHP_VERSION_ID < 80600) {
            putenv($variable . '=' . $cache);
            // Establish a successful proof for the unambiguous file.
            cli([ '--full', '--cache', $normal ], 0);
            $proof = glob($cache . '/bracketsmith/v1/*.json');
            expect(1, count($proof), 'Normal cache proof exists');
            $proofHash = hash_file('sha256', $proof[ 0 ]);
            file_put_contents($normal, $dirty);
            $before[ 1 ] = hash_file('sha256', $normal);
            clearstatcache();
            $before[ 3 ] = filemtime($normal);
            foreach ([ [ $literal, $normal ], [ $normal, $literal ], [ 'identity' ] ] as $paths) {
                foreach ([ [], [ '--check' ], [ '--dry-run' ], [ '--diff' ] ] as $operation) {
                    $args = array_merge([ '--full', '--cache' ], $operation, $paths);
                    expect('PATH_REJECTED', cli($args, 1)[ 'diagnostics' ][ 0 ][ 'code' ], 'Ambiguous Full selection rejected');
                    expect($proofHash, hash_file('sha256', $proof[ 0 ]), 'Rejected selection preserves cache proof');
                }
            }
            // The old selector also accepted a symbolic alias for a different path.
            $alias = 'identity/sub\\alias.php';
            $aliasTarget = 'identity/sub/alias.php';
            file_put_contents($aliasTarget, $dirty);
            if (function_exists('symlink') && @symlink('sub/alias.php', $alias)) {
                expect('PATH_REJECTED', cli([ '--full', $alias ], 1)[ 'diagnostics' ][ 0 ][ 'code' ], 'Symbolic alias rejected');
                expect($dirty, file_get_contents($aliasTarget), 'Symbolic target untouched');
            }
            // The physical project root must not alias a separate directory.
            mkdir('boundary');
            mkdir('boundary/root');
            mkdir('boundary\\root');
            $outside = $root . '/boundary/root/external.php';
            file_put_contents($outside, $dirty);
            chdir('boundary\\root');
            foreach ([ [], [ '--check' ], [ '--dry-run' ], [ '--diff' ] ] as $operation) {
                $args = array_merge([ '--full', '--cache' ], $operation, [ $outside ]);
                expect('PATH_REJECTED', cli($args, 1)[ 'diagnostics' ][ 0 ][ 'code' ], 'Ambiguous root rejected');
                expect($dirty, file_get_contents($outside), 'External source untouched');
            }
            chdir($root);
        }
        clearstatcache();
        expect($before, [ hash_file('sha256', $literal), hash_file('sha256', $normal), filemtime($literal), filemtime($normal) ], 'Rejected paths preserve content and mtime');
        expect($index, hash_file('sha256', '.git/index'), 'Rejected paths preserve index');
        // Remove this dedicated fixture before later tests of normal Git status.
        git([ 'rm', '-q', '-f', '--', $literal, $normal ]);
        git([ '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', 'commit', '-qm', 'remove identity fixture' ]);
        // Deleted literal path is no longer a candidate after commit.
        removeTree('identity');
    }

    // Extension resolution must precede Git and never reuse a cache proof.
    file_put_contents('bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"standard":{"extends":["bracketsmith"],"customRules":{"team:comma":true}}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
    $full = $argv[ 2 ] === 'full';
    $format = $full
        ? [ 'mode' => 'full', 'preset' => 'team:standard', 'extensions' => [ 'bundle.json' ] ]
        : [ 'mode' => 'core', 'extensions' => [ 'bundle.json' ], 'customRules' => [ 'team:comma' => true ] ];
    file_put_contents('bracketsmith.json', json_encode([ 'format' => $format ], JSON_THROW_ON_ERROR));
    file_put_contents('app/a.php', '<?php return [1,2];');
    $index = hash_file('sha256', '.git/index');
    if ($full)
        putenv($variable . '=' . $root . '/extension-cache');
    $arguments = [ '--dirty', '--check', 'app/a.php' ];
    if ($full)
        $arguments[] = '--cache';
    $r = cli($arguments, 2);
    expect([ 'strategy' => 'dirty', 'selected' => 1 ], $r[ 'result' ][ 'selection' ], 'Extension incremental intersection');
    expect([ 'team:comma' ], $r[ 'result' ][ 'extensions' ][ 'customRules' ], 'Extension selection metadata');
    expect($index, hash_file('sha256', '.git/index'), 'Extension preserves index');
    expect('<?php return [1,2];', file_get_contents('app/a.php'), 'Extension preview preserves source');
    if ($full) {
        expect([ 'status' => 'bypassed', 'write' => 'skipped' ], $r[ 'result' ][ 'cache' ], 'Extension cache bypass');
        expect(false, file_exists($root . '/extension-cache'), 'Extension creates no cache path');
        $r = cli([ '--dirty', '--check', '--no-cache', 'app/a.php' ], 2);
        expect([ 'status' => 'disabled', 'write' => 'not_requested' ], $r[ 'result' ][ 'cache' ], 'Extension no-cache');
    }
    echo "Incremental consumer: $checks checks passed.\n";
} finally {
    chdir( $cwd );
    putenv( $previous === false ? $variable : $variable . '=' . $previous );
    removeTree( $root );
    removeTree( $cache );
}
