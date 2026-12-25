<?php

// Build isolated real Composer consumers; never modify the package manifest.
if ( $argc < 3 || ! in_array( $argv[ 2 ], [ 'core', 'full' ], true ) )
    throw new InvalidArgumentException( 'Usage: prepare.php directory core|full [laravel constraint]' );
$directory = $argv[ 1 ];
if ( ! is_dir( $directory ) && ! mkdir( $directory, 0700, true ) )
    throw new RuntimeException( 'Cannot create test directory.' );
$requirements = [ 'costamateus/bracketsmith' => '0.6.0' ];
if ( $argv[ 2 ] === 'full' )
    $requirements[ 'php-cs-fixer/shim' ] = '3.95.33';
if ( isset( $argv[ 3 ] ) )
    $requirements[ 'laravel/framework' ] = $argv[ 3 ];
$manifest = [
    'name' => 'bracketsmith/integration-consumer',
    'require' => $requirements,
    'repositories' => [
        [
            'type' => 'path',
            'url' => dirname( __DIR__, 2 ),
            'options' => [ 'symlink' => false, 'versions' => [ 'costamateus/bracketsmith' => '0.6.0' ] ],
        ],
    ],
];
file_put_contents( $directory . '/composer.json', json_encode( $manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) );
