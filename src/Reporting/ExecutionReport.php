<?php

namespace BracketSmith\Reporting;

/** @internal */
final class ExecutionReport
{
    private static ?self $active = null;
    public bool $json;
    public string $mode = 'core';
    public bool $diff;
    public ?array $extensions = null;
    private array $files = [];
    private array $attempts = [];
    private array $diagnostics = [];
    private int $patchBytes = 0;

    public function __construct(bool $json, bool $diff)
    {
        $this->json = $json;
        $this->diff = $diff;
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    public static function set(?self $report): void
    {
        self::$active = $report;
    }

    public static function path(string $path): array
    {
        $root = getcwd();
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('\\', '/', $path);
            $root = str_replace('\\', '/', $root);
        }
        $root = rtrim($root, '/') . '/';
        $prefix = DIRECTORY_SEPARATOR === '\\' ? strncasecmp($path, $root, strlen($root)) : strncmp($path, $root, strlen($root));
        if ($prefix === 0)
            $path = substr($path, strlen($root));
        while (substr($path, 0, 2) === './')
            $path = substr($path, 2);
        if (!preg_match('//u', $path) || preg_match('/\p{Cc}|\p{Cf}|\p{Zl}|\p{Zp}/u', $path))
            return [ 'path' => implode('', array_map(static fn($c) => sprintf('\\x%02X', ord($c)), str_split($path))), 'pathEncoding' => 'escaped-bytes' ];
        return [ 'path' => $path ];
    }

    public function begin(string $path): int
    {
        $entry = self::path($path);
        $key = ($entry[ 'pathEncoding' ] ?? 'utf8') . ':' . $entry[ 'path' ];
        $attempt = ($this->attempts[ $key ] ?? 0) + 1;
        $this->attempts[ $key ] = $attempt;
        $this->files[] = $entry + [ 'status' => 'not_processed', 'attempt' => $attempt ];
        return count($this->files) - 1;
    }

    public function finish(int $index, string $status, ?string $original = null, ?string $output = null): void
    {
        $this->files[ $index ][ 'status' ] = $status;
        if (!$this->diff || $status !== 'would_change' || $original === null || $output === null)
            return;
        try {
            if (isset($this->files[ $index ][ 'pathEncoding' ]))
                throw new \RuntimeException('Unrepresentable diff path.');
            $patch = DiffRenderer::render($this->files[ $index ][ 'path' ], $original, $output);
            if ($this->patchBytes + strlen($patch) > DiffRenderer::MAX_TOTAL)
                throw new \RuntimeException('Aggregate diff size limit exceeded.');
            $this->patchBytes += strlen($patch);
            $this->files[ $index ][ 'diff' ] = $patch;
        } catch (\Throwable $e) {
            $this->diagnostic('error', 'DIFF_UNAVAILABLE', 'Diff could not be safely generated within the supported limits.', $this->files[ $index ][ 'path' ]);
        }
    }

    public function diagnostic(string $severity, string $code, string $message, ?string $path = null): void
    {
        $this->diagnostics[] = [ 'severity' => $severity, 'code' => $code, 'message' => $message ] + ($path === null ? [] : self::path($path));
    }

    public function failure(\Throwable $error, ?string $path = null): void
    {
        $code = self::failureCode($error);
        $this->diagnostic('error', $code, str_replace('_', ' ', ucfirst(strtolower($code))) . '.', $path);
    }

    public static function failureCode(\Throwable $error): string
    {
        $message = strtolower($error->getMessage());
        $code = 'ENGINE_FAILURE';
        if ($error instanceof \BracketSmith\Pipeline\ProcessFailure || $error instanceof \BracketSmith\Extension\ExtensionFailure)
            $code = $error->diagnostic;
        elseif ($error instanceof \InvalidArgumentException || $error instanceof \JsonException)
            $code = 'INVALID_CONFIG';
        elseif ($error instanceof \ParseError)
            $code = 'INVALID_SYNTAX';
        elseif (strpos($message, 'full mode requires php-cs-fixer/shim ') === 0)
            $code = strpos(\BracketSmith\Formatter\PhpCsFixerFormatter::availability(), 'unsupported') !== false ? 'ENGINE_INCOMPATIBLE' : 'ENGINE_UNAVAILABLE';
        elseif ($message === 'php-cs-fixer executable version does not match the supported version.')
            $code = 'ENGINE_INCOMPATIBLE';
        elseif ($message === 'php-cs-fixer executable is unavailable.')
            $code = 'ENGINE_UNAVAILABLE';
        elseif ($message === 'formatting cycle detected.' || $message === 'formatting did not converge within four passes.')
            $code = 'NOT_CONVERGENT';
        elseif (preg_match('/^(invalid, protected or missing full-mode path:|cannot select file or file has multiple hard links:|file has multiple hard links:|refusing to replace a file with multiple hard links:|file identity changed during processing:|file changed during processing:|not a local file:)/', $message))
            $code = 'PATH_REJECTED';
        elseif (preg_match('/^(cannot replace file:|cannot replace original file:|cannot create a temporary file beside:|cannot write complete temporary file for:|cannot preserve file (?:owner|group|permissions):|cannot write staged file\.)/', $message))
            $code = 'FILE_WRITE_FAILED';
        elseif (preg_match('/^(cannot read file:|cannot read staged output\.)/', $message))
            $code = 'FILE_READ_FAILED';
        return $code;
    }

    public function hasErrors(): bool
    {
        foreach ($this->diagnostics as $item)
            if ($item[ 'severity' ] === 'error')
                return true;
        return false;
    }

    public function formatting(string $mode, string $operation, array $stats): array
    {
        $files = $this->files;
        usort($files, static fn($a, $b) => strcmp($a[ 'path' ], $b[ 'path' ]) ?: $a[ 'attempt' ] <=> $b[ 'attempt' ]);
        return [ 'mode' => $mode, 'operation' => $operation, 'stats' => $stats, 'files' => $files ] + ($this->extensions === null ? [] : [ 'extensions' => $this->extensions ]);
    }

    public function emit(string $command, int $code, ?array $result): int
    {
        if ($this->hasErrors())
            $code = 1;
        if ($this->json) {
            echo json_encode([ 'schemaVersion' => 1, 'command' => $command,
                'status' => $code === 0 ? 'ok' : ($code === 2 ? 'changes_required' : 'error'),
                'exitCode' => $code, 'complete' => $code !== 1, 'result' => $result,
                'diagnostics' => $this->diagnostics ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        } else {
            foreach ($result[ 'files' ] ?? [] as $file)
                if (isset($file[ 'diff' ]))
                    echo $file[ 'diff' ];
            if ($this->diff && isset($result[ 'stats' ]))
                echo sprintf("%d files processed; %d would change.\n", $result[ 'stats' ][ 'processed' ], $result[ 'stats' ][ 'changed' ]);
            foreach ($this->diagnostics as $diagnostic)
                fwrite(STDERR, ConsoleReporter::safe($diagnostic[ 'code' ] . ': ' . $diagnostic[ 'message' ]) . "\n");
        }
        return $code;
    }
}
