<?php

namespace BracketSmith\Extension;

/** @internal */
final class ExtensionFailure extends \InvalidArgumentException
{
    public string $diagnostic;

    public function __construct(string $diagnostic = 'EXTENSION_INVALID')
    {
        parent::__construct(str_replace('_', ' ', ucfirst(strtolower($diagnostic))) . '.');
        $this->diagnostic = $diagnostic;
    }
}
