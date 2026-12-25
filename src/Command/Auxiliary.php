<?php

namespace BracketSmith\Command;

use BracketSmith\Formatter\PhpCsFixerFormatter;
use BracketSmith\Preset\Presets;
use BracketSmith\Reporting\ExecutionReport;
use BracketSmith\Import\Importer;

/** @internal */
final class Auxiliary
{
    public static function execute(string $command, array $options, array $values, ExecutionReport $report): array
    {
        switch ($command) {
            case 'init':
                return self::initialize($options, $values, $report);
            case 'list-presets':
                $presets = [
                    [ 'name' => 'bracketsmith', 'default' => true, 'requiresRisk' => false, 'requiresTarget' => false ],
                    [ 'name' => 'bracketsmith-legacy', 'default' => false, 'requiresRisk' => true, 'requiresTarget' => true ],
                ];
                if (!$report->json)
                    foreach ($presets as $preset)
                        echo $preset[ 'name' ] . ($preset[ 'default' ] ? ' (safe default)' : ' (requires risk authorization and target PHP)') . "\n";
                return [ 'presets' => $presets ];
            case 'list-rules':
                $rules = Presets::metadata();
                if (!$report->json)
                    foreach ($rules as $rule)
                        echo $rule[ 'name' ] . ' safe=' . json_encode($rule[ 'safe' ]) . ' legacy=' . json_encode($rule[ 'legacy' ]) .
                            ' risky=' . ($rule[ 'risky' ] ? 'yes (target >= ' . $rule[ 'minimumTarget' ] . ')' : 'no') .
                            ($rule[ 'requiresMatchingRuntime' ] ? ' matching runtime; mbstring required' : '') .
                            ($rule[ 'aliases' ] ? ' aliases=' . implode(',', $rule[ 'aliases' ]) : '') . "\n";
                return [ 'rules' => $rules ];
            default:
                return Importer::execute($command, $values[ $command ], isset($options[ 'allow-risky' ]), $values[ 'target-php' ] ?? null, $report);
        }
    }

    private static function initialize(array $options, array $values, ExecutionReport $report): array
    {
        $path = 'bracketsmith.json';
        $result = [ 'path' => $path, 'created' => false ];
        if (file_exists($path) || is_link($path)) {
            $report->diagnostic('error', 'CONFIG_EXISTS', 'Configuration already exists; refusing to overwrite.', $path);
            return $result;
        }
        $full = isset($options[ 'full' ]);
        $format = [ 'mode' => $full ? 'full' : 'core' ];
        if ($full) {
            $format += [ 'preset' => 'bracketsmith', 'allowRisky' => false ];
            if (isset($values[ 'target-php' ]))
                $format[ 'targetPhp' ] = $values[ 'target-php' ];
        }
        $content = json_encode([ 'format' => $format ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            $report->diagnostic('error', file_exists($path) || is_link($path) ? 'CONFIG_EXISTS' : 'FILE_WRITE_FAILED', 'Cannot exclusively create configuration.', $path);
            return $result;
        }
        $identity = fstat($handle);
        $written = fwrite($handle, $content);
        $flushed = fflush($handle);
        $closed = fclose($handle);
        if ($written !== strlen($content) || !$flushed || !$closed) {
            clearstatcache(true, $path);
            $current = @lstat($path);
            if ($identity && $current && !is_link($path) && $identity[ 'ino' ] === $current[ 'ino' ] && $identity[ 'dev' ] === $current[ 'dev' ])
                @unlink($path);
            $report->diagnostic('error', 'FILE_WRITE_FAILED', 'Cannot completely write configuration.', $path);
            return $result;
        }
        $result[ 'created' ] = true;
        if (!$report->json)
            echo "Created bracketsmith.json.\n";
        if ($full && PhpCsFixerFormatter::availability() !== PhpCsFixerFormatter::VERSION . ' (available)')
            $report->diagnostic('warning', 'ENGINE_UNAVAILABLE', 'Install the optional engine manually: composer require --dev php-cs-fixer/shim:' . PhpCsFixerFormatter::VERSION);
        return $result;
    }
}
