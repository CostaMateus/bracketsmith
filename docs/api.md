# Public PHP formatting API (v0.8)

`BracketSmith\Api\Formatter` and `BracketSmith\Api\FormatResult` are the new
public contracts. The existing `BracketSmith\BracketSmith` facade remains
available with its existing signatures. Internal pipeline, configuration,
filesystem, tokenizer and cache classes are not a public API.

```php
use BracketSmith\Api\Formatter;

$formatter = new Formatter(__DIR__);
$result = $formatter->formatString('<?php return [1,2];');

if ($result->getExitCode() === 0) {
    $formatted = $result->getOutput();
}
```

Construct a formatter with an existing, absolute, canonical project root.
An invalid/unsafe root throws `InvalidArgumentException`. Each instance uses
that root without changing the process working directory or reading
`bracketsmith.json` implicitly. Calls are synchronous and instances can be
interleaved; no thread-safety promise.

| Method | Result | Effect |
|---|---|---|
| `formatString(string $source, array $options = [], string $filename = 'input.php')` | FormatResult | No project file writes |
| `formatFile(string $path, array $options = [])` | FormatResult | Preview only |
| `applyFile(string $path, array $options = [])` | FormatResult | Explicit single-file atomic write on change |
| `listPresets(array $extensions = [])` | array | Offline inspection |
| `listRules(array $extensions = [])` | array | Offline inspection |

Options are explicit: `mode` (Core default or Full), `preset`, `allowRisky`,
`targetPhp`, `rules`, `extensions`, `customRules`. The last two are opt-in;
rule maps must be `stdClass` JSON-equivalent objects, not arrays; nested
lists and objects remain distinct until the PHP-CS-Fixer adapter. Core rejects
explicit Full-only options (preset, risk, target, engine rules). Unknown options
or non-JSON values fail. No Git, cache, console output, process exit or
configuration discovery is performed.

```php
$options = [
    'mode' => 'full',
    'preset' => 'team:backend',
    'extensions' => ['bracketsmith/extensions/team.json'],
    'customRules' => (object) ['team:comma' => true],
];

$preview = $formatter->formatFile('app/Example.php', $options);
// Only when the caller explicitly requests a write:
$applied = $formatter->applyFile('app/Example.php', $options);
```

Paths must identify regular local `.php` files (not Blade), relative to the
root or absolute within it; protected locations, traversal and ambiguous links
are refused. The virtual filename for strings is a safe PHP basename only;
Full can be basename-sensitive. Source is complete PHP source with its tags,
which may include inline HTML. Both input and final output are linted in the
execution runtime; lint is not proof of semantic compatibility with target PHP.
Preview never writes source, and apply verifies identity and original bytes
before atomic replacement. Unchanged files are not rewritten. No multi-file
transaction or ACL/xattr guarantee.

## Result

- `getStatus()`: `unchanged`, `changed`, or `failure`.
- `getOutput()`: exact final source bytes on success, null on failure.
- `getChanged()`: boolean on success, null on failure.
- `getWritten()`: false for preview/string/unchanged or a known pre-commit
  failure; true for a confirmed write; null when the write effect cannot be
  determined.
- `getExitCode()`: 0 on success, 1 on failure (not CLI check exit 2).
- `getDiagnostics()`: ordered arrays with severity, code and sanitized message.
- `toArray()`: schemaVersion 1, status, changed, written, exitCode, diagnostics;
  never embeds source/output bytes.

Expected operational errors return failure, not intermediate source. PHP type
errors for invalid signatures and unrecoverable process failures are not
guaranteed to yield a result. The offline catalog methods return the same
built-in and extension lists as the extended CLI JSON result and raise
InvalidArgumentException on invalid or inaccessible bundles. Returned data
does not mutate subsequent calls.

See [declarative extensions](extensibility.md) for safety, limits and portable
contracts. The API does not imply native Rust bindings or a stable internal ABI.
