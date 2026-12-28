<?php

// Real consumer-level contract checks. Invoke with an installed Composer proxy.
if ( $argc !== 3 || ! in_array( $argv[ 2 ], [ 'core', 'full' ], true ) )
    throw new InvalidArgumentException( 'Usage: verify.php proxy core|full' );
$binary = realpath( $argv[ 1 ] );
if ( $binary === false )
    throw new RuntimeException( 'Composer proxy is missing.' );
$mode = $argv[ 2 ];
$root = sys_get_temp_dir() . '/bracketsmith-consumer-' . bin2hex( random_bytes( 10 ) );
mkdir( $root, 0700 );
$cwd = getcwd();
$checks = 0;

function verify( $expected, $actual, string $label ) : void
{
    global $checks;
    $checks++;
    if ( $expected !== $actual )
        throw new RuntimeException( $label . ': expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

function cli( array $args, int $expected, array $phpOptions = [] ) : string
{
    global $binary;
    $output = tmpfile();
    $error = tmpfile();
    $process = proc_open( array_merge( [ PHP_BINARY ], $phpOptions, [ $binary ], $args ), [ 0 => [ 'pipe', 'r' ], 1 => $output, 2 => $error ], $pipes, null, null, [ 'bypass_shell' => true ] );
    if ( ! is_resource( $process ) )
        throw new RuntimeException( 'Cannot start consumer CLI.' );
    fclose( $pipes[ 0 ] );
    $exit = proc_close( $process );
    rewind( $output );
    rewind( $error );
    $out = stream_get_contents( $output );
    $err = stream_get_contents( $error );
    fclose( $output );
    fclose( $error );
    verify( $expected, $exit, implode( ' ', $args ) . "\n" . $out . $err );
    return $out . $err;
}

function removeTree( string $dir ) : void
{
    foreach ( new FilesystemIterator( $dir, FilesystemIterator::SKIP_DOTS ) as $item )
        $item->isDir() && ! $item->isLink() ? removeTree( $item->getPathname() ) : unlink( $item->getPathname() );
    rmdir( $dir );
}

try {
    chdir( $root );
    $original = '<?php return [1,2];';
    mkdir( 'app' );
    file_put_contents( 'app/file.php', $original );
    cli( [ '--version' ], 0 );
    cli( [ '--help' ], 0 );
    cli( [ '--check' ], 2 );
    cli( [ '--dry-run' ], 0 );
    $dx = json_decode( cli( [ '--check', '--diff', '--output=json' ], 2 ), true, 512, JSON_THROW_ON_ERROR );
    verify( 1, $dx[ 'schemaVersion' ], 'JSON schema' );
    verify( 'would_change', $dx[ 'result' ][ 'files' ][ 0 ][ 'status' ], 'Core preview status' );
    verify( true, strpos( $dx[ 'result' ][ 'files' ][ 0 ][ 'diff' ], '+<?php return [ 1,2 ];' ) !== false, 'Core diff' );
    verify( $original, file_get_contents( 'app/file.php' ), 'Native preview unchanged' );

    // Exact native bytes must survive the installed CLI on both platforms.
    $fixtureRoot = dirname(__DIR__) . '/fixtures/portable-v1/';
    $manifest = json_decode(file_get_contents($fixtureRoot . 'manifest.json'), true, 32, JSON_THROW_ON_ERROR);
    foreach ($manifest[ 'coreFixtures' ] as $fixture) {
        if (version_compare(PHP_VERSION, $fixture[ 'minimumPhp' ], '<'))
            continue;
        $input = file_get_contents($fixtureRoot . $fixture[ 'input' ]);
        $expected = file_get_contents($fixtureRoot . $fixture[ 'output' ]);
        $name = $fixture[ 'name' ];
        verify($fixture[ 'inputSha256' ], hash('sha256', $input), $name . ' input digest');
        verify($fixture[ 'outputSha256' ], hash('sha256', $expected), $name . ' output digest');
        file_put_contents('conformance.php', $input);
        $check = json_decode(cli([ '--core', '--check', '--output=json', 'conformance.php' ], $input === $expected ? 0 : 2), true, 32, JSON_THROW_ON_ERROR);
        verify(1, $check[ 'schemaVersion' ], $name . ' JSON version');
        verify($input === $expected ? 'ok' : 'changes_required', $check[ 'status' ], $name . ' JSON status');
        verify($input === $expected ? 0 : 2, $check[ 'exitCode' ], $name . ' JSON exit');
        verify([ 'processed' => 1, 'changed' => $input === $expected ? 0 : 1 ], $check[ 'result' ][ 'stats' ], $name . ' JSON counts');
        verify($fixture[ 'diagnostics' ], $check[ 'diagnostics' ], $name . ' diagnostics');
        verify($input, file_get_contents('conformance.php'), $name . ' check preserves source');
        cli([ '--core', '--dry-run', 'conformance.php' ], 0);
        verify($input, file_get_contents('conformance.php'), $name . ' dry-run preserves source');
        cli([ '--core', 'conformance.php' ], 0);
        verify($expected, file_get_contents('conformance.php'), $name . ' exact output');
        cli([ '--core', '--check', 'conformance.php' ], 0);
    }
    unlink('conformance.php');

    if ( $mode === 'core' ) {
        cli( [ '--full' ], 1 );
        verify( $original, file_get_contents( 'app/file.php' ), 'Missing engine leaves file intact' );
        cli( [], 0 );
        verify( '<?php return [ 1,2 ];', file_get_contents( 'app/file.php' ), 'Native without shim' );
        cli( [ '--check' ], 0 );
    } else {
        $target = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $tempBefore = glob( sys_get_temp_dir() . '/bracketsmith-full-*' ) ?: [];
        foreach ( [
            [ '--core', '--full' ], [ '--full', '--check', '--dry-run' ], [ '--allow-risky', '--no-risky' ],
            [ '--preset=bracketsmith' ], [ '--full', '--preset=unknown' ], [ '--full', '--target-php=9.0' ],
            [ '--full', '--preset=bracketsmith-legacy' ], [ '--full', '--preset=bracketsmith-legacy', '--allow-risky' ],
        ] as $args ) {
            cli( $args, 1 );
            verify( $original, file_get_contents( 'app/file.php' ), 'Invalid options never write' );
        }
        foreach ( [
            '{"format":[]}',
            '{"format":{"mode":"full","allowRisky":"false"}}',
            '{"format":{"mode":"full","rules":{"strict_comparison":true}}}',
            '{"format":{"mode":"full","allowRisky":true,"targetPhp":"7.4","rules":{"modernize_strpos":true}}}',
            '{"format":{"mode":"full","rules":{"unknown_rule":true}}}',
            '{"format":{"mode":"full","rules":{"array_syntax":{"nonexistent":true}}}}',
        ] as $json ) {
            file_put_contents( 'bracketsmith.json', $json );
            cli( [], 1 );
            verify( $original, file_get_contents( 'app/file.php' ), 'Invalid configuration never writes' );
        }
        file_put_contents( 'bracketsmith.json', '{"format":{"mode":"full"}}' );
        touch( 'app/file.php', 1000000000 );
        clearstatcache();
        $permissions = fileperms( 'app/file.php' );
        cli( [ '--dry-run' ], 0 );
        cli( [ '--check' ], 2 );
        $dx = json_decode( cli( [ '--check', '--diff', '--output=json' ], 2 ), true, 512, JSON_THROW_ON_ERROR );
        verify( 'full', $dx[ 'result' ][ 'mode' ], 'Full JSON mode' );
        verify( 'would_change', $dx[ 'result' ][ 'files' ][ 0 ][ 'status' ], 'Full preview status' );
        verify( true, strpos( $dx[ 'result' ][ 'files' ][ 0 ][ 'diff' ], '+return [ 1, 2 ];' ) !== false, 'Final converged Full diff' );
        clearstatcache();
        verify( $original, file_get_contents( 'app/file.php' ), 'Full preview preserves content' );
        verify( 1000000000, filemtime( 'app/file.php' ), 'Full preview preserves timestamp' );
        verify( $permissions, fileperms( 'app/file.php' ), 'Full preview preserves permissions' );
        cli( [ '--core', '--dry-run' ], 0 );
        cli( [], 0 );
        verify( "<?php\n\nreturn [ 1, 2 ];\n", str_replace( "\r\n", "\n", file_get_contents( 'app/file.php' ) ), 'Full output' );
        cli( [ '--check' ], 0 );

        file_put_contents( 'app/bad.php', '<?php function broken( {' );
        file_put_contents( 'app/file.php', $original );
        cli( [], 1 );
        verify( $original, file_get_contents( 'app/file.php' ), 'Invalid input aborts entire preparation' );
        unlink( 'app/bad.php' );
        mkdir( 'app/vendor' );
        mkdir( 'storage' );
        foreach ( [ 'app/vendor/a.php', 'storage/a.php', 'app/a.blade.php' ] as $excluded ) {
            file_put_contents( $excluded, $original );
            cli( [ $excluded ], 1 );
        }
        file_put_contents( 'app/second.php', $original );
        $out = cli( [ '--check', 'app', 'app/file.php', './app/second.php' ], 2 );
        verify( true, strpos( $out, '2 files checked.' ) !== false, 'Canonical deduplication' );
        foreach ( [ 'app/vendor/a.php', 'storage/a.php', 'app/a.blade.php' ] as $excluded )
            verify( $original, file_get_contents( $excluded ), 'Protected original' );
        cli( [ '../' ], 1 );
        cli( [ 'app/missing.php' ], 1 );
        if ( @link( 'app/file.php', 'app/link.php' ) ) {
            clearstatcache();
            if ( stat( 'app/file.php' )[ 'nlink' ] > 1 )
                cli( [ 'app/file.php' ], 1 );
            unlink( 'app/link.php' );
        }
        if ( @symlink( 'file.php', 'app/symlink.php' ) ) {
            cli( [ 'app/symlink.php' ], 1 );
            unlink( 'app/symlink.php' );
        }
        file_put_contents( '-name with spaces.php', $original );
        cli( [ '--check', '--', '-name with spaces.php' ], 2 );
        cli( [ '--', '-name with spaces.php' ], 0 );
        cli( [ '--check', '--', '-name with spaces.php' ], 0 );
        file_put_contents( '.hidden.php', $original );
        cli( [ '.hidden.php' ], 0 );
        verify( "<?php\n\nreturn [ 1, 2 ];\n", str_replace( "\r\n", "\n", file_get_contents( '.hidden.php' ) ), 'Hidden file processed by both motors' );

        // Project formatter configurations are never executed.
        file_put_contents( '.php-cs-fixer.php', '<?php throw new RuntimeException("ambient config executed");' );
        file_put_contents( 'pint.json', 'invalid' );
        cli( [ 'app/file.php' ], 0 );
        cli( [ '--check', 'app/file.php' ], 0 );

        // Preserve the real PHP subprocess boundary and replace only the engine
        // fix payload with a controlled allocation exceeding the configured budget.
        file_put_contents( 'app/file.php', $original );
        touch( 'app/file.php', 1000000000 );
        clearstatcache();
        $permissions = fileperms( 'app/file.php' );
        file_put_contents( 'inject.php', <<<'PHP'
<?php
namespace BracketSmith\Pipeline;
function proc_open($command, $descriptors, &$pipes, $cwd = null, $env = null, $options = null) {
    $fix = array_search('fix', $command, true);
    if ($command[0] === PHP_BINARY && $fix !== false) {
        $command = array_merge(array_slice($command, 0, $fix - 1), [
            '-r', 'if (ini_get("memory_limit") !== "512M") exit(0); str_repeat("x", 536870912);'
        ]);
    }
    return \proc_open($command, $descriptors, $pipes, $cwd, $env, $options);
}
PHP
        );
        $memoryFailure = json_decode( cli( [ '--output=json', 'app/file.php' ], 1, [ '-d', 'auto_prepend_file=./inject.php' ] ), true, 512, JSON_THROW_ON_ERROR );
        verify( 'ENGINE_FAILURE', $memoryFailure[ 'diagnostics' ][ 0 ][ 'code' ], 'Engine memory exhaustion diagnostic' );
        clearstatcache();
        verify( $original, file_get_contents( 'app/file.php' ), 'Engine memory exhaustion preserves original' );
        verify( 1000000000, filemtime( 'app/file.php' ), 'Engine memory exhaustion preserves timestamp' );
        verify( $permissions, fileperms( 'app/file.php' ), 'Engine memory exhaustion preserves permissions' );
        unlink( 'inject.php' );

        // Exercise replacement failure and observed concurrent edits at commit time.
        file_put_contents( 'app/file.php', $original );
        file_put_contents( 'inject.php', '<?php namespace BracketSmith; function rename($from,$to) { return false; }' );
        cli( [ 'app/file.php' ], 1, [ '-d', 'auto_prepend_file=./inject.php' ] );
        verify( $original, file_get_contents( 'app/file.php' ), 'Replacement failure preserves original' );
        verify( [], glob( 'app/bsm*' ) ?: [], 'Temporary sibling cleaned' );
        file_put_contents( 'inject.php', '<?php namespace BracketSmith; function file_put_contents($p,$d,$f=0) { $r=\\file_put_contents($p,$d,$f); if (strncmp(basename($p),"bsm",3)===0) \\file_put_contents(dirname($p)."/file.php","<?php return [9];"); return $r; }' );
        cli( [ 'app/file.php' ], 1, [ '-d', 'auto_prepend_file=./inject.php' ] );
        verify( '<?php return [9];', file_get_contents( 'app/file.php' ), 'Concurrent edit retained' );
        verify( [], glob( 'app/bsm*' ) ?: [], 'Concurrent failure cleanup' );
        unlink( 'inject.php' );

        // A later replacement failure is not a multi-file transaction.
        file_put_contents('app/file.php', $original);
        file_put_contents('app/second.php', $original);
        file_put_contents('inject.php', '<?php namespace BracketSmith; function rename($from,$to) { return basename($to) === "second.php" ? false : \\rename($from,$to); }');
        $partial = json_decode(cli([ '--output=json', 'app/file.php', 'app/second.php' ], 1, [ '-d', 'auto_prepend_file=./inject.php' ]), true, 32, JSON_THROW_ON_ERROR);
        verify('error', $partial[ 'status' ], 'Partial replacement error status');
        verify("<?php\n\nreturn [ 1, 2 ];\n", str_replace("\r\n", "\n", file_get_contents('app/file.php')), 'Earlier confirmed replacement remains');
        verify($original, file_get_contents('app/second.php'), 'Later failed replacement preserves source');
        verify([], glob('app/bsm*') ?: [], 'Partial replacement cleanup');
        unlink('inject.php');

        // Controlled regression: unsafe byte-count and PHP upgrade rules are not
        // silently applied by the default preset.
        file_put_contents( 'bytes.php', '<?php return [strlen("ação"), strpos("abc","b") !== false];' );
        cli( [ 'bytes.php' ], 0 );
        verify( true, strpos( file_get_contents( 'bytes.php' ), 'strlen(' ) !== false, 'Byte count retained' );
        verify( false, strpos( file_get_contents( 'bytes.php' ), 'str_contains(' ) !== false, 'No PHP version upgrade' );

        $corpus = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/formatting.json' ), true, 512, JSON_THROW_ON_ERROR );
        mkdir( 'corpus' );
        foreach ( $corpus as $name => $fixture )
            if ( PHP_VERSION_ID >= $fixture[ 'minimumPhp' ] )
                file_put_contents( 'corpus/' . $name, $fixture[ 'input' ] );
        cli( [ 'corpus' ], 0 );
        foreach ( $corpus as $name => $fixture )
            if ( PHP_VERSION_ID >= $fixture[ 'minimumPhp' ] )
                verify( $fixture[ 'safe' ], file_get_contents( 'corpus/' . $name ), 'Conservative corpus: ' . $name );
        cli( [ '--check', 'corpus' ], 0 );
        if ( PHP_VERSION_ID >= 80400 ) {
            foreach ( $corpus as $name => $fixture )
                if ( PHP_VERSION_ID >= $fixture[ 'minimumPhp' ] )
                    file_put_contents( 'corpus/' . $name, $fixture[ 'input' ] );
            $args = [ '--preset=bracketsmith-legacy', '--allow-risky', '--target-php=' . $target, 'corpus' ];
            cli( $args, 0 );
            foreach ( $corpus as $name => $fixture )
                if ( PHP_VERSION_ID >= $fixture[ 'minimumPhp' ] )
                    verify( $fixture[ 'legacy' ], file_get_contents( 'corpus/' . $name ), 'Legacy corpus: ' . $name );
            cli( array_merge( [ '--check' ], $args ), 0 );
        }
        verify( $tempBefore, glob( sys_get_temp_dir() . '/bracketsmith-full-*' ) ?: [], 'All isolated work directories removed' );
    }
    // New contracts through the installed package and its Composer autoloader.
    require_once dirname($binary, 2) . '/autoload.php';
    file_put_contents('bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"standard":{"extends":["bracketsmith"],"customRules":{"team:comma":true}}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
    file_put_contents('app/file.php', $original);
    $options = [ 'extensions' => [ 'bundle.json' ] ];
    if ($mode === 'full')
        $options += [ 'mode' => 'full', 'preset' => 'team:standard' ];
    else
        $options[ 'customRules' ] = (object) [ 'team:comma' => true ];
    file_put_contents('bracketsmith.json', json_encode([ 'format' => $options ], JSON_THROW_ON_ERROR));
    $formatter = new \BracketSmith\Api\Formatter(realpath($root));
    $catalog = $formatter->listPresets([ 'bundle.json' ]);
    verify('team:standard', $catalog[ 'extensionPresets' ][ 0 ][ 'name' ], 'Installed API catalog');
    $preview = $formatter->formatFile('app/file.php', $options);
    verify(0, $preview->getExitCode(), 'Installed API preview ' . json_encode($preview->getDiagnostics()));
    verify(false, $preview->getWritten(), 'Installed API preview no write');
    verify($original, file_get_contents('app/file.php'), 'Installed API preview original retained');
    $direct = $formatter->formatString($original, $options, 'file.php');
    verify($preview->getOutput(), $direct->getOutput(), 'API string/file bytes');
    $listed = json_decode(cli([ '--list-presets', '--with-extensions', '--output=json' ], 0), true, 32, JSON_THROW_ON_ERROR);
    verify($catalog, $listed[ 'result' ], 'CLI and API catalogs agree');
    $r = json_decode(cli([ '--output=json', 'app/file.php' ], 0), true, 32, JSON_THROW_ON_ERROR);
    verify([ 'team:comma' ], $r[ 'result' ][ 'extensions' ][ 'customRules' ], 'CLI extension report');
    verify($preview->getOutput(), file_get_contents('app/file.php'), 'CLI and API final bytes');
    cli([ '--check', 'app/file.php' ], 0);
    verify('unchanged', $formatter->formatFile('app/file.php', $options)->getStatus(), 'API is idempotent');
    file_put_contents('app/file.php', $original);
    verify(true, $formatter->applyFile('app/file.php', $options)->getWritten(), 'Explicit API write');
    verify($preview->getOutput(), file_get_contents('app/file.php'), 'API final write bytes');
    if ($mode === 'full') {
        // Engine-only presets and empty / inactive extension options must be bounded too.
        file_put_contents('bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"engine":{"extends":["bracketsmith"],"rules":{"array_syntax":{"syntax":"short"}}}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
        $limit = \BracketSmith\Extension\Catalog::MAX_SOURCE;
        $large = '<?php /*' . str_repeat('x', $limit - 10) . '*/ ';
        verify($limit + 1, strlen($large), 'Oversized fixture length');
        file_put_contents('oversized.php', $large);
        foreach ([
            [ 'extensions' => [] ],
            [ 'extensions' => [ 'bundle.json' ], 'preset' => 'team:engine' ],
            [ 'extensions' => [ 'bundle.json' ], 'customRules' => (object) [ 'team:comma' => false ] ],
        ] as $context) {
            $configuration = [ 'mode' => 'full' ] + $context;
            file_put_contents('bracketsmith.json', json_encode([ 'format' => $configuration ], JSON_THROW_ON_ERROR));
            file_put_contents('app/file.php', $original);
            foreach ([ [ '--check' ], [ '--dry-run' ], [] ] as $operation) {
                $result = json_decode(cli(array_merge($operation, [ '--output=json', 'app/file.php', 'oversized.php' ]), 1), true, 32, JSON_THROW_ON_ERROR);
                verify('RESOURCE_LIMIT', $result[ 'diagnostics' ][ 0 ][ 'code' ], 'Extended Full rejects oversized source');
                verify(false, $result[ 'complete' ], 'Oversized Full plan incomplete');
                verify($original, file_get_contents('app/file.php'), 'Oversized Full plan preserves earlier file');
                verify(hash('sha256', $large), hash_file('sha256', 'oversized.php'), 'Oversized source unchanged');
            }
        }
        unlink('oversized.php');
        unset($large);
        // An exactly-at-limit source is accepted by preflight but rejected when
        // formatting expands it beyond the per-file staged-output budget.
        $prefix = "<?php\nreturn [1];\n?>";
        $boundary = $prefix . str_repeat('x', $limit - strlen($prefix));
        file_put_contents('boundary.php', $boundary);
        file_put_contents('bracketsmith.json', '{"format":{"mode":"full","extensions":[]}}');
        $result = json_decode(cli([ '--output=json', 'boundary.php' ], 1), true, 32, JSON_THROW_ON_ERROR);
        verify('RESOURCE_LIMIT', $result[ 'diagnostics' ][ 0 ][ 'code' ], 'Extended Full rejects expanded staged output');
        verify(false, $result[ 'complete' ], 'Expanded output plan incomplete');
        verify(hash('sha256', $boundary), hash_file('sha256', 'boundary.php'), 'Expanded output source unchanged');
        unlink('boundary.php');
        unset($boundary);
        file_put_contents('bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"standard":{"extends":["bracketsmith"],"customRules":{"team:comma":true}}},"customRules":{"comma":{"operation":"space_after_comma","spaces":1}}}');
        file_put_contents('bracketsmith.json', json_encode([ 'format' => $options ], JSON_THROW_ON_ERROR));
    }
    // Binary-prefixed interpolation must survive the native pass (including Full).
    $binarySourceLf = <<<'PHP'
<?php

$s = b"$items[0]";
$t = B"{$items[1]}";
$a = [1,2];

PHP;
    $binaryExpectedLf = <<<'PHP'
<?php

$s = b"$items[0]";
$t = B"{$items[1]}";
$a = [ 1, 2 ];

PHP;
    // Nowdocs inherit the checkout's line endings. Make the fixtures platform-independent.
    $binarySourceLf = str_replace("\r\n", "\n", $binarySourceLf);
    $binaryExpectedLf = str_replace("\r\n", "\n", $binaryExpectedLf);
    // Full intentionally normalizes simple interpolation and line endings; Core does not.
    if ($mode === 'full')
        $binaryExpectedLf = str_replace('b"$items[0]"', '"{$items[0]}"', $binaryExpectedLf);
    foreach ([ "\n", "\r\n" ] as $lineEnding) {
        $binarySource = str_replace("\n", $lineEnding, $binarySourceLf);
        $binaryExpected = $mode === 'full' ? $binaryExpectedLf : str_replace("\n", $lineEnding, $binaryExpectedLf);
        file_put_contents('app/file.php', $binarySource);
        $binaryPreview = $formatter->formatFile('app/file.php', $options);
        verify('changed', $binaryPreview->getStatus(), 'Binary interpolation preview');
        verify($binaryExpected, $binaryPreview->getOutput(), 'Binary interpolation exact bytes');
        verify(false, $binaryPreview->getWritten(), 'Binary interpolation read-only preview');
        verify($binarySource, file_get_contents('app/file.php'), 'Binary interpolation original retained');
        verify($binaryExpected, $formatter->formatString($binarySource, $options, 'file.php')->getOutput(), 'Binary interpolation string API');
        cli([ '--check', '--output=json', 'app/file.php' ], 2);
        cli([ 'app/file.php' ], 0);
        verify($binaryExpected, file_get_contents('app/file.php'), 'Binary interpolation CLI bytes');
        cli([ '--check', 'app/file.php' ], 0);
        verify('unchanged', $formatter->formatFile('app/file.php', $options)->getStatus(), 'Binary interpolation idempotent');
        file_put_contents('app/file.php', $binarySource);
        verify(true, $formatter->applyFile('app/file.php', $options)->getWritten(), 'Binary interpolation explicit apply');
        verify($binaryExpected, file_get_contents('app/file.php'), 'Binary interpolation apply bytes');
    }
    file_put_contents('bundle.json', '{"schemaVersion":1,"namespace":"team","presets":{"x":{"extends":["team:x"]}}}');
    cli([ '--list-rules', '--with-extensions', '--output=json' ], 1);
    verify(0, $formatter->listRules()[ 'customRules' ] ? 1 : 0, 'Explicit catalog does not load project configuration');
    echo "Consumer $mode: $checks checks passed.\n";
} finally {
    chdir( $cwd );
    removeTree( $root );
}
