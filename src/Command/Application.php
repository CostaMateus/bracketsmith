<?php

namespace BracketSmith\Command;

use BracketSmith\BracketSmith;
use BracketSmith\Configuration\Configuration;
use BracketSmith\Formatter\PhpCsFixerFormatter;
use BracketSmith\Reporting\ExecutionReport;
use InvalidArgumentException;

/** @internal */
final class Application
{
    public static function run(array $arguments): int
    {
        $output = [];
        $diffRequested = false;
        foreach ($arguments as $arg) {
            if ($arg === '--')
                break;
            if ($arg === '--diff')
                $diffRequested = true;
            if (strpos($arg, '--output=') === 0 || $arg === '--output')
                $output[] = $arg;
        }
        $output = array_unique($output);
        if (count($output) > 1 || ($output && !in_array(reset($output), [ '--output=json', '--output=text' ], true))) {
            fwrite(STDERR, "BracketSmith: Invalid or conflicting output selection.\n");
            return 1;
        }
        $json = in_array('--output=json', $output, true);
        $report = new ExecutionReport($json, $diffRequested);
        $command = 'format';
        try {
            [ $options, $values, $files ] = self::parse($arguments);
            $actions = array_values(array_intersect([ 'init', 'list-presets', 'list-rules', 'import-pint', 'import-php-cs-fixer', 'clear-cache' ], array_merge(array_keys($options), array_keys($values))));
            if (count($actions) > 1)
                throw new InvalidArgumentException('Conflicting auxiliary commands.');
            if ($actions)
                $command = $actions[ 0 ];
            if (isset($options[ 'with-extensions' ]) && !in_array($command, [ 'list-presets', 'list-rules' ], true))
                throw new InvalidArgumentException('--with-extensions requires a catalog command.');
            $report = new ExecutionReport($json, isset($options[ 'diff' ]));
            if (isset($options[ 'help' ]) || isset($options[ 'version' ])) {
                if ($actions || $json || isset($options[ 'diff' ]) || array_intersect([ 'cache', 'no-cache', 'dirty', 'changed-since' ], array_merge(array_keys($options), array_keys($values))))
                    throw new InvalidArgumentException('Help and version cannot be combined with new commands or JSON output.');
                if (isset($options[ 'version' ])) {
                    $version = class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled('costamateus/bracketsmith')
                        ? \Composer\InstalledVersions::getPrettyVersion('costamateus/bracketsmith') : 'development';
                    echo "BracketSmith $version\nPHP " . PHP_VERSION . "\nPHP-CS-Fixer shim: " . PhpCsFixerFormatter::availability() . "\n";
                } else
                    self::help();
                return 0;
            }
            if ($actions) {
                self::validateAuxiliary($command, $options, $values, $files);
                if ($command === 'clear-cache') {
                    try {
                        $result = [ 'cleared' => (new \BracketSmith\Cache\CacheStore(getcwd()))->clear() ];
                        if (!$json)
                            echo $result[ 'cleared' ] ? "Cache cleared.\n" : "No cache record.\n";
                    } catch (\Throwable $error) {
                        $report->diagnostic('error', 'CACHE_CLEAR_FAILED', 'Cache could not be safely cleared.');
                        $result = null;
                    }
                } else
                    $result = Auxiliary::execute($command, $options, $values, $report);
                return $report->emit($command, $report->hasErrors() ? 1 : 0, $result);
            }
            $overrides = [];
            if (isset($options[ 'core' ]) || isset($options[ 'full' ]))
                $overrides[ 'mode' ] = isset($options[ 'full' ]) ? 'full' : 'core';
            if (isset($options[ 'allow-risky' ]) || isset($options[ 'no-risky' ]))
                $overrides[ 'allowRisky' ] = isset($options[ 'allow-risky' ]);
            foreach ([ 'preset' => 'preset', 'target-php' => 'targetPhp' ] as $key => $name)
                if (isset($values[ $key ]))
                    $overrides[ $name ] = $values[ $key ];
            $check = isset($options[ 'check' ]);
            $dry = isset($options[ 'dry-run' ]) || (isset($options[ 'diff' ]) && !$check);
            $operation = $check ? 'check' : ($dry ? 'dry-run' : 'format');
            $incremental = array_intersect([ 'cache', 'no-cache', 'dirty', 'changed-since' ], array_merge(array_keys($options), array_keys($values)));
            if ($incremental)
                RunContext::$active = new RunContext($options, $values, $check || $dry);
            if ($json || isset($options[ 'diff' ]) || $incremental)
                ExecutionReport::set($report);
            try {
                $smith = Configuration::withOverrides($overrides, static fn() => new BracketSmith($dry, isset($options[ 'verbose' ])));
                $success = $check ? $smith->check($files) : $smith->run($files);
                $stats = $smith->getStats();
                $code = !$success ? 1 : ($check && $stats[ 'changed' ] > 0 ? 2 : 0);
                if (!$success && !$report->hasErrors() && ($json || isset($options[ 'diff' ])))
                    $report->diagnostic('error', 'ENGINE_FAILURE', 'Formatting did not complete successfully.');
                return $report->emit($command, $code, $report->formatting($report->mode, $operation, $stats) + (RunContext::$active ? RunContext::$active->metadata() : []));
            } finally {
                ExecutionReport::set(null);
                RunContext::$active = null;
            }
        } catch (InvalidArgumentException $e) {
            if ($json || $report->diff) {
                if ($e instanceof \BracketSmith\Extension\ExtensionFailure)
                    $report->failure($e);
                else
                    $report->diagnostic('error', isset($operation) ? 'INVALID_CONFIG' : 'INVALID_ARGUMENT', isset($operation) ? 'Invalid configuration.' : 'Invalid arguments or command combination.');
                return $report->emit($command, 1, null);
            }
            fwrite(STDERR, 'BracketSmith: ' . self::safeMessage($e->getMessage()) . "\n");
            return 1;
        } catch (\Throwable $e) {
            if ($json || $report->diff) {
                $report->failure($e);
                return $report->emit($command, 1, null);
            }
            fwrite(STDERR, 'BracketSmith: ' . self::safeMessage($e->getMessage()) . "\n");
            return 1;
        }
    }

    private static function parse(array $arguments): array
    {
        $flags = [ 'dry-run', 'check', 'verbose', 'help', 'version', 'core', 'full', 'allow-risky', 'no-risky', 'diff', 'init', 'list-presets', 'list-rules', 'cache', 'no-cache', 'clear-cache', 'dirty', 'with-extensions' ];
        $scalars = [ 'preset', 'target-php', 'output', 'import-pint', 'import-php-cs-fixer', 'changed-since' ];
        $options = $values = $files = [];
        $end = false;
        foreach ($arguments as $arg) {
            if (!$end && $arg === '--') {
                $end = true;
                continue;
            }
            if ($end || strncmp($arg, '-', 1) !== 0) {
                $files[] = $arg;
                continue;
            }
            $pair = explode('=', $arg, 2);
            $key = substr($pair[ 0 ], 2);
            if (strncmp($arg, '--', 2) === 0 && count($pair) === 2 && in_array($key, $scalars, true)) {
                if (isset($values[ $key ]) && $values[ $key ] !== $pair[ 1 ])
                    throw new InvalidArgumentException('Conflicting option: --' . $key);
                if ($pair[ 1 ] === '' && in_array($key, [ 'import-pint', 'import-php-cs-fixer' ], true))
                    throw new InvalidArgumentException('Import requires a file path.');
                $values[ $key ] = $pair[ 1 ];
            } elseif (strncmp($arg, '--', 2) === 0 && count($pair) === 1 && in_array($key, $flags, true))
                $options[ $key ] = true;
            else
                throw new InvalidArgumentException('Unknown option: ' . $arg);
        }
        foreach ([ [ 'check', 'dry-run' ], [ 'core', 'full' ], [ 'allow-risky', 'no-risky' ], [ 'help', 'version' ], [ 'cache', 'no-cache' ] ] as [ $a, $b ])
            if (isset($options[ $a ], $options[ $b ]))
                throw new InvalidArgumentException('--' . $a . ' and --' . $b . ' are mutually exclusive.');
        if (isset($values[ 'changed-since' ]) && (isset($options[ 'dirty' ]) || !\BracketSmith\Filesystem\GitSelection::validReference($values[ 'changed-since' ])))
            throw new InvalidArgumentException('Invalid or conflicting Git selection.');
        return [ $options, $values, $files ];
    }

    private static function validateAuxiliary(string $command, array $options, array $values, array $files): void
    {
        $allowed = $command === 'init' ? [ 'init', 'core', 'full', 'target-php' ] :
            (strpos($command, 'import-') === 0 ? [ $command, 'allow-risky', 'no-risky', 'target-php' ] : [ $command ]);
        if ($command === 'clear-cache')
            $allowed[] = 'full';
        if (in_array($command, [ 'list-presets', 'list-rules' ], true))
            $allowed[] = 'with-extensions';
        $allowed[] = 'output';
        if ($files || array_diff(array_merge(array_keys($options), array_keys($values)), $allowed))
            throw new InvalidArgumentException('Unsupported argument for --' . $command . '.');
        if ($command === 'init' && isset($values[ 'target-php' ]) && !isset($options[ 'full' ]))
            throw new InvalidArgumentException('Init target requires --full.');
        if (isset($values[ 'target-php' ]) && (!preg_match('/^(7\.4|8\.[0-6])$/D', $values[ 'target-php' ]) ||
            version_compare($values[ 'target-php' ], PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, '>')))
            throw new InvalidArgumentException('Invalid or unsupported target PHP.');
        if (strpos($command, 'import-') === 0 && isset($options[ 'allow-risky' ]) && !isset($values[ 'target-php' ]))
            throw new InvalidArgumentException('Risk authorization requires target PHP.');
    }

    private static function safeMessage(string $message): string
    {
        if (!preg_match('//u', $message) || preg_match('/\p{Cc}|\p{Cf}/u', $message))
            return 'Invalid or unsafe diagnostic text.';
        return $message;
    }

    private static function help(): void
    {
        echo "BracketSmith - PHP Code Formatter\n\nUsage: bracketsmith [options] [files...]\n\nOptions:\n";
        echo "  --dry-run    Check without modifying files\n  --check      Check without writing; exit 2 on formatting differences\n  --verbose    Detailed output\n";
        echo "  --core       Native bracket formatting only\n  --full       PHP-CS-Fixer followed by native formatting\n";
        echo "  --preset=bracketsmith|bracketsmith-legacy|namespace:name\n  --allow-risky / --no-risky\n  --target-php=major.minor\n";
        echo "  --diff       Show final differences without writing\n  --output=text|json\n  --init       Create a new configuration\n";
        echo "  --list-presets / --list-rules [--with-extensions]\n  --import-pint=FILE / --import-php-cs-fixer=FILE\n";
        echo "  --cache / --no-cache  Opt in/out of Full convergence cache\n  --clear-cache  Remove the current project cache\n  --dirty / --changed-since=REF  Restrict formatting to Git changes\n";
        echo "  --version    Show version and optional engine availability\n  --help       Show this help\n\n";
        echo "Use -- before file names that start with a dash.\n\nIf no files are specified, processes: app/, config/, database/, lang/, routes/\n";
    }
}
