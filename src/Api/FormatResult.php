<?php

namespace BracketSmith\Api;

/** Immutable formatting result. Output is returned separately as exact bytes. */
final class FormatResult
{
    private string $status;
    private ?string $output;
    private ?bool $written;
    private array $diagnostics;

    /** @internal Results are constructed by Formatter. */
    public function __construct(string $status, ?string $output, ?bool $written, array $diagnostics = [])
    {
        $this->status = $status;
        $this->output = $output;
        $this->written = $written;
        $this->diagnostics = $diagnostics;
    }

    public function getStatus(): string { return $this->status; }
    public function getOutput(): ?string { return $this->output; }
    public function getChanged(): ?bool { return $this->status === 'failure' ? null : $this->status === 'changed'; }
    public function getWritten(): ?bool { return $this->written; }
    public function getExitCode(): int { return $this->status === 'failure' ? 1 : 0; }
    public function getDiagnostics(): array { return $this->diagnostics; }

    public function toArray(): array
    {
        return [ 'schemaVersion' => 1, 'status' => $this->status, 'changed' => $this->getChanged(),
            'written' => $this->written, 'exitCode' => $this->getExitCode(), 'diagnostics' => $this->diagnostics ];
    }
}
