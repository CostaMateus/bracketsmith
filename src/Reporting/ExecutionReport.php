<?php

namespace BracketSmith\Reporting;

/** @internal */
final class ExecutionReport
{
    private static ?self $active = null;
    public bool $json;
    public string $mode = 'core';
    public bool $diff;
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
        if (!preg_match('//u', $path) || preg_match('/[\x00-\x1f\x7f]|\p{Cf}/u', $path))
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
        $message = strtolower($error->getMessage());
        $code = 'ENGINE_FAILURE';
        if ($error instanceof \InvalidArgumentException || $error instanceof \JsonException)
            $code = 'INVALID_CONFIG';
        elseif ($error instanceof \ParseError || strpos($message, 'parse error') !== false || strpos($message, 'syntax error') !== false)
            $code = 'INVALID_SYNTAX';
        elseif (strpos($message, 'requires php-cs-fixer/shim') !== false)
            $code = strpos(\BracketSmith\Formatter\PhpCsFixerFormatter::availability(), 'unsupported') !== false ? 'ENGINE_INCOMPATIBLE' : 'ENGINE_UNAVAILABLE';
        elseif (strpos($message, 'executable version') !== false)
            $code = 'ENGINE_INCOMPATIBLE';
        elseif (strpos($message, 'executable is unavailable') !== false)
            $code = 'ENGINE_UNAVAILABLE';
        elseif (strpos($message, 'cycle detected') !== false || strpos($message, 'four passes') !== false)
            $code = 'NOT_CONVERGENT';
        elseif (strpos($message, 'write') !== false || strpos($message, 'replace') !== false || strpos($message, 'rename') !== false)
            $code = 'FILE_WRITE_FAILED';
        elseif (strpos($message, 'read') !== false)
            $code = 'FILE_READ_FAILED';
        elseif (preg_match('/path|link|outside|protected|regular file|directory|concurrent/', $message))
            $code = 'PATH_REJECTED';
        $this->diagnostic('error', $code, str_replace('_', ' ', ucfirst(strtolower($code))) . '.', $path);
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
        return [ 'mode' => $mode, 'operation' => $operation, 'stats' => $stats, 'files' => $files ];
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
                fwrite(STDERR, $diagnostic[ 'code' ] . ': ' . $diagnostic[ 'message' ] . "\n");
        }
        return $code;
    }
}
