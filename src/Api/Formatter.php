<?php

namespace BracketSmith\Api;

use BracketSmith\AtomicFileWriter;
use BracketSmith\Configuration\Configuration;
use BracketSmith\Extension\Catalog;
use BracketSmith\Extension\SafePath;
use BracketSmith\Pipeline\CorePipeline;
use BracketSmith\Pipeline\FullPipeline;
use BracketSmith\Preset\Presets;
use BracketSmith\Reporting\ExecutionReport;

/** Explicit, project-scoped formatting and inspection API. */
final class Formatter
{
    private string $root;

    public function __construct(string $projectRoot)
    {
        $this->root = SafePath::root($projectRoot);
    }

    public function formatString(string $source, array $options = [], string $filename = 'input.php'): FormatResult
    {
        try {
            $format = Configuration::explicit($this->root, $options);
            SafePath::filename($filename);
            return $this->success($source, $this->transform($source, $filename, $format), false);
        } catch (\Throwable $error) {
            return $this->failure($error, false);
        }
    }

    public function formatFile(string $path, array $options = []): FormatResult
    {
        return $this->file($path, $options, false);
    }

    public function applyFile(string $path, array $options = []): FormatResult
    {
        return $this->file($path, $options, true);
    }

    private function file(string $path, array $options, bool $apply): FormatResult
    {
        $attempted = false;
        try {
            $format = Configuration::explicit($this->root, $options);
            $target = SafePath::file($this->root, $path, '.php');
            [ $original, $stat ] = SafePath::read($target, Catalog::MAX_SOURCE, 'RESOURCE_LIMIT');
            $output = $this->transform($original, basename($target), $format);
            $verified = SafePath::file($this->root, $path, '.php');
            if ($target !== $verified)
                throw new \RuntimeException('File identity changed during processing: source');
            $writer = new AtomicFileWriter();
            $writer->verify($target, 'source', $original, $stat);
            if ($apply && $output !== $original) {
                $attempted = true;
                $writer->replace($target, 'source', $original, $output, $stat);
                return $this->success($original, $output, true);
            }
            return $this->success($original, $output, false);
        } catch (\Throwable $error) {
            $written = false;
            if ($attempted) {
                try {
                    $writer->verify($target, 'source', $original, $stat);
                } catch (\Throwable $unconfirmed) {
                    $written = null;
                }
            }
            return $this->failure($error, $written);
        }
    }

    private function transform(string $source, string $filename, array $format): string
    {
        return $format[ 'mode' ] === 'full'
            ? (new FullPipeline())->formatSource($source, $filename, $format)
            : (new CorePipeline())->format($source, $format[ '_customOperations' ]);
    }

    private function success(string $source, string $output, bool $written): FormatResult
    {
        return new FormatResult($source === $output ? 'unchanged' : 'changed', $output, $written);
    }

    private function failure(\Throwable $error, ?bool $written): FormatResult
    {
        $code = ExecutionReport::failureCode($error);
        return new FormatResult('failure', null, $written, [
            [ 'severity' => 'error', 'code' => $code, 'message' => str_replace('_', ' ', ucfirst(strtolower($code))) . '.' ],
        ]);
    }

    public function listPresets(array $extensions = []): array
    {
        $catalog = new Catalog($this->root, $extensions);
        return [ 'presets' => Catalog::officialPresets(), 'extensionPresets' => $catalog->presets() ];
    }

    public function listRules(array $extensions = []): array
    {
        $catalog = new Catalog($this->root, $extensions);
        return [ 'rules' => Presets::metadata(), 'customRules' => $catalog->rules() ];
    }
}
