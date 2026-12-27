<?php

namespace BracketSmith\Import;

use InvalidArgumentException;

/** @internal: parses data only; source is never executed. */
final class StaticPhpConfig
{
    private array $tokens = [];
    private int $position = 0;

    public static function parse(string $source): array
    {
        $parser = new self();
        foreach (\BracketSmith\Formatter\Tokenizer::read($source, TOKEN_PARSE) as $token) {
            if (is_array($token) && in_array($token[ 0 ], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true))
                continue;
            $parser->tokens[] = $token;
        }
        return $parser->configuration();
    }

    private function configuration(): array
    {
        $open = $this->tokens[ $this->position++ ] ?? null;
        if (!is_array($open) || $open[ 0 ] !== T_OPEN_TAG || trim($open[ 1 ]) !== '<?php')
            $this->invalid();
        if ($this->take('declare')) {
            foreach ([ '(', 'strict_types', '=', '1', ')', ';' ] as $token)
                $this->expect($token);
        }
        $import = false;
        if ($this->take('use')) {
            $this->name('PhpCsFixer\\Config', ';');
            $this->expect(';');
            $import = true;
        }
        foreach ([ 'return', '(', 'new' ] as $token)
            $this->expect($token);
        $name = $this->readName('(');
        if ($name !== '\\PhpCsFixer\\Config' && !($import && $name === 'Config'))
            $this->invalid();
        foreach ([ '(', ')', ')' ] as $token)
            $this->expect($token);
        $rules = null;
        $risk = null;
        while ($this->take('->')) {
            $method = $this->text();
            $this->position++;
            $this->expect('(');
            if ($method === 'setRules' && $rules === null) {
                $rules = $this->literal(0);
                if (!is_array($rules))
                    $this->invalid();
            } elseif ($method === 'setRiskyAllowed' && $risk === null) {
                $risk = $this->literal(0);
                if (!is_bool($risk))
                    $this->invalid();
            } else
                $this->invalid();
            $this->expect(')');
        }
        $this->expect(';');
        if ($this->position !== count($this->tokens) || $rules === null)
            $this->invalid();
        foreach ($rules as $name => $value) {
            if (is_array($value))
                $rules[ $name ] = (object) $value;
        }
        return [ (object) $rules, $risk ];
    }

    private function literal(int $depth)
    {
        if ($depth >= 64)
            $this->invalid();
        if ($this->take('['))
            return $this->arrayLiteral(']', $depth + 1);
        if ($this->take('array')) {
            $this->expect('(');
            return $this->arrayLiteral(')', $depth + 1);
        }
        $negative = $this->take('-');
        $token = $this->tokens[ $this->position++ ] ?? null;
        if (!is_array($token))
            $this->invalid();
        [ $type, $text ] = $token;
        if ($type === T_LNUMBER && preg_match('/^(0|[1-9][0-9]*)$/D', $text)) {
            $value = filter_var(($negative ? '-' : '') . $text, FILTER_VALIDATE_INT);
            if ($value === false)
                $this->invalid();
            return $value;
        }
        if ($type === T_DNUMBER && is_numeric($text)) {
            $value = (float) (($negative ? '-' : '') . $text);
            if (!is_finite($value))
                $this->invalid();
            return $value;
        }
        if ($negative)
            $this->invalid();
        if ($type === T_CONSTANT_ENCAPSED_STRING)
            return $this->stringLiteral($text);
        if ($type === T_STRING && in_array(strtolower($text), [ 'true', 'false', 'null' ], true))
            return [ 'true' => true, 'false' => false, 'null' => null ][ strtolower($text) ];
        $this->invalid();
    }

    private function arrayLiteral(string $end, int $depth): array
    {
        $result = [];
        if ($this->take($end))
            return $result;
        do {
            $value = $this->literal($depth);
            if ($this->take('=>')) {
                if ((!is_int($value) && !is_string($value)) || array_key_exists($value, $result))
                    $this->invalid();
                $result[ $value ] = $this->literal($depth);
            } else
                $result[] = $value;
            if ($this->take($end))
                return $result;
            $this->expect(',');
            if ($this->take($end))
                return $result;
        } while (true);
    }

    private function stringLiteral(string $source): string
    {
        $quote = $source[ 0 ];
        if ($quote !== "'" && $quote !== '"')
            $this->invalid();
        $string = substr($source, 1, -1);
        $result = '';
        $map = [ 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'e' => "\x1b", 'f' => "\f", '"' => '"', '$' => '$', '\\' => '\\' ];
        for ($i = 0; $i < strlen($string); $i++) {
            $c = $string[ $i ];
            if ($c !== '\\' || $i + 1 === strlen($string)) {
                $result .= $c;
                continue;
            }
            $next = $string[ $i + 1 ];
            if ($quote === "'") {
                if ($next === "'" || $next === '\\') {
                    $result .= $next;
                    $i++;
                } else
                    $result .= $c;
            } elseif (isset($map[ $next ])) {
                $result .= $map[ $next ];
                $i++;
            } else
                $this->invalid();
        }
        return $result;
    }

    private function readName(string $end): string
    {
        $name = '';
        while ($this->position < count($this->tokens) && $this->text() !== $end) {
            $name .= $this->text();
            $this->position++;
            if (strlen($name) > 64)
                $this->invalid();
        }
        return $name;
    }

    private function name(string $name, string $end): void
    {
        if ($this->readName($end) !== $name)
            $this->invalid();
    }

    private function text(): string
    {
        $token = $this->tokens[ $this->position ] ?? '';
        return is_array($token) ? $token[ 1 ] : $token;
    }

    private function take(string $text): bool
    {
        if ($this->text() !== $text)
            return false;
        $this->position++;
        return true;
    }

    private function expect(string $text): void
    {
        if (!$this->take($text))
            $this->invalid();
    }

    private function invalid(): void
    {
        throw new InvalidArgumentException('Unsupported static PHP configuration; export the explicit rules to declarative JSON.');
    }
}
