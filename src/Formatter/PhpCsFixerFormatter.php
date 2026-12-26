<?php

namespace BracketSmith\Formatter;

use BracketSmith\Pipeline\Process;
use Composer\InstalledVersions;
use RuntimeException;

/** @internal */
final class PhpCsFixerFormatter
{
    public const VERSION = '3.95.33';

    private string $binary;

    private static function installation() : ?array
    {
        if ( ! class_exists( InstalledVersions::class ) || ! method_exists( InstalledVersions::class, 'getAllRawData' ) )
            return null;
        $root = realpath( dirname( __DIR__, 2 ) );
        foreach ( InstalledVersions::getAllRawData() as $data ) {
            $packages = $data[ 'versions' ];
            $native = $packages[ 'costamateus/bracketsmith' ][ 'install_path' ] ?? null;
            if ( $native === null || realpath( $native ) !== $root )
                continue;
            $shim = $packages[ 'php-cs-fixer/shim' ] ?? null;
            if ( isset( $shim[ 'install_path' ], $shim[ 'pretty_version' ] ) )
                return $shim;
        }
        return null;
    }

    public static function availability() : string
    {
        $shim = self::installation();
        if ( $shim === null )
            return 'not installed in this Composer installation';
        $version = ltrim( $shim[ 'pretty_version' ], 'v' );
        if ( ! is_file( $shim[ 'install_path' ] . '/php-cs-fixer' ) || ! is_file( $shim[ 'install_path' ] . '/php-cs-fixer.phar' ) )
            return $version . ' (unavailable executable)';
        return $version . ( $version === self::VERSION ? ' (available)' : ' (unsupported version)' );
    }

    public function __construct()
    {
        $shim = self::installation();
        if ( $shim === null || ltrim( $shim[ 'pretty_version' ], 'v' ) !== self::VERSION )
            throw new RuntimeException( 'Full mode requires php-cs-fixer/shim ' . self::VERSION . ' in the same Composer installation.' );
        $bin = realpath( $shim[ 'install_path' ] . '/php-cs-fixer' );
        if ( $bin === false || ! is_file( $shim[ 'install_path' ] . '/php-cs-fixer.phar' ) )
            throw new RuntimeException( 'PHP-CS-Fixer executable is unavailable.' );
        $this->binary = $bin;
    }

    public function fingerprint() : array
    {
        $launcher = @hash_file( 'sha256', $this->binary );
        $phar = @hash_file( 'sha256', dirname( $this->binary ) . '/php-cs-fixer.phar' );
        if ( $launcher === false || $phar === false )
            throw new RuntimeException( 'Cannot fingerprint PHP-CS-Fixer.' );
        return [ self::VERSION, $this->binary, $launcher, $phar ];
    }

    public function prepare( string $directory, array $rules, bool $risk, ?string $target, bool $preserveShapes = false ) : void
    {
        $rulesJson = json_encode( $rules, JSON_THROW_ON_ERROR | ($preserveShapes ? JSON_PRESERVE_ZERO_FRACTION : 0) );
        $this->write( $directory . '/rules.json', $rulesJson );
        $this->write( $directory . '/composer.json', json_encode( [ 'name' => 'bracketsmith/isolated-format', 'require' => [ 'php' => '>=' . ( $target ?? '7.4' ) ] ], JSON_THROW_ON_ERROR ) );
        $config = '<?php return (new PhpCsFixer\\Config())->setRules(json_decode(file_get_contents(__DIR__ . "/rules.json"), true, 512, JSON_THROW_ON_ERROR))'
            . '->setRiskyAllowed(' . ( $risk ? 'true' : 'false' ) . ')->setUsingCache(false)'
            . '->setFinder(PhpCsFixer\\Finder::create()->in(__DIR__ . "/files")->ignoreDotFiles(false)->ignoreVCS(false));';
        $this->write( $directory . '/fixer.php', $config );
        $version = Process::run( [ PHP_BINARY, '-d', 'auto_prepend_file=', $this->binary, '--version' ], $directory );
        if ( ! preg_match( '/PHP CS Fixer ' . preg_quote( self::VERSION, '/' ) . '(?:\s|$)/', $version ) )
            throw new RuntimeException( 'PHP-CS-Fixer executable version does not match the supported version.' );
    }

    public function format( string $directory ) : void
    {
        // Use one isolated directory, not an unbounded Windows command line.
        Process::run( [ PHP_BINARY, '-d', 'auto_prepend_file=', $this->binary, 'fix', '--config=' . $directory . '/fixer.php',
            '--using-cache=no', '--sequential', '--format=json', '--show-progress=none', '--no-interaction', '--allow-unsupported-php-version=no' ], $directory );
    }

    private function write( string $path, string $data ) : void
    {
        if ( @file_put_contents( $path, $data ) !== strlen( $data ) )
            throw new RuntimeException( 'Cannot prepare isolated PHP-CS-Fixer configuration.' );
    }
}
