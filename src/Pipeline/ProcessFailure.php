<?php

namespace BracketSmith\Pipeline;

/** @internal */
final class ProcessFailure extends \RuntimeException
{
    public string $diagnostic;

    public function __construct(string $message, string $diagnostic)
    {
        parent::__construct($message);
        $this->diagnostic = $diagnostic;
    }
}
