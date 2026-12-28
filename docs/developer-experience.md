# Developer experience

The CLI provides opt-in reporting and auxiliary commands. Core remains the
default; Full requires the separately installed shim 3.95.33. The existing PHP
facade, configuration schema and exit codes are unchanged.

| Command or option | Effect |
| --- | --- |
| `--diff` | Read-only preview; final net unified diff |
| `--check --diff` | Read-only check; exit 2 for changes |
| `--output=text\|json` | Select output (default text) |
| `--init [--core\|--full]` | Exclusively create bracketsmith.json |
| `--list-presets` | List the two incorporated presets |
| `--list-rules` | List all incorporated rules and metadata |
| `--import-pint=FILE` | Read explicit Pint JSON rules |
| `--import-php-cs-fixer=FILE` | Read declarative PHP or JSON rules |

Use `--` to stop parsing options. Auxiliary commands are mutually exclusive,
reject positional paths, and do not run formatting. List commands accept only
output selection. Init accepts Core or Full and optional target PHP in Full.
Imports accept output selection, explicit risk authorization and target PHP.
Help and version retain their textual behavior. Check and dry-run are mutually
exclusive. Exit 0 denotes success (including a preview finding changes),
1 operational error, and 2 formatting required in check mode only.

## Diff

Diff is implicitly dry-run unless check was selected. It compares the original
with final validated output, not an intermediate Full pass. Unified text
includes three lines of context, CRLF and missing final newline indications;
it is a review representation, not a universal patch application guarantee.
Unicode line and paragraph separators are unsafe in visual logs. Text diagnostics
escape them as bytes, and diffs reject them in paths and content rather than
rewrite the represented source.
An unrepresentable path/content or exceeded bound returns error 1, without
rewriting originals. Bounds: 2 MiB per input/output file, 100,000 combined
lines, 16 MiB aggregate patches and 2,000,000 bounded comparison work units.
Diff can contain source code, potentially secrets; do not enable it in public
CI logs without review. Formatting without diff has no new diff limits.

## JSON version 1

STDOUT contains one UTF-8 JSON document for handled results, including errors
when a valid JSON output selection is recognizable before `--`. Invalid or
conflicting output selections report an error on STDERR. Process termination
or OS-level failures cannot guarantee a document.

Envelope:
- `schemaVersion` integer 1, `command` string, `status` = ok,
  changes_required or error, `exitCode` integer 0/2/1, `complete` boolean.
- `result` command-specific object, or null for errors before processing.
- `diagnostics` list of severity (info/warning/error), code, message and
  optional path. Unknown/unavailable details are not synthesized.

Formatting uses command "format" with result fields mode (core/full),
operation (format/dry-run/check), stats (processed/changed) and files.
Each known file has path, status (unchanged/would_change/changed/failed/
not_processed), attempt (1-based for the serialized path) and optional diff.
Paths are relative when possible; paths not safely representable in UTF-8
(including control characters and Unicode line/paragraph separators)
are encoded as reversible hexadecimal bytes with pathEncoding=escaped-bytes.
Core counts retain legacy semantics and Full counts canonical selections.
A Full preparation error may have a selected count but no per-file plan.
Partial writes are not rolled back. Reports contain no timing, timestamps,
raw engine output or source contents unless diff was explicitly requested.

Auxiliary results:
- init: path, created.
- list-presets: presets (name, default, requiresRisk, requiresTarget).
- list-rules: rules (name, safe, legacy, risky, minimumTarget,
  requiresMatchingRuntime, requiresExtensions, aliases).
- imports: candidate (configuration object or null), source, validation
  (structural/pending_engine_validation/failed), omissions,
  disabledRiskyRules (map).

Stable codes include INVALID_ARGUMENT, INVALID_CONFIG, ENGINE_UNAVAILABLE,
ENGINE_INCOMPATIBLE, ENGINE_FAILURE, INVALID_SYNTAX, NOT_CONVERGENT,
FILE_READ_FAILED, FILE_WRITE_FAILED, PATH_REJECTED, DIFF_UNAVAILABLE,
CONFIG_EXISTS, IMPORT_INVALID, IMPORT_UNSUPPORTED, IMPORT_RISK_DISABLED,
IMPORT_SELECTION_OMITTED, IMPORT_ENGINE_VALIDATION_REQUIRED and
IMPORT_SELECT_FILES. Use codes, not human messages, in automation.

## Initialization and catalog

Init writes a new bracketsmith.json exclusively; an existing file,
directory or link is never replaced. Default mode is Core. Full creates
the safe preset with allowRisky false, and the optional explicit target.
No directories, Composer dependencies, CI files or Git state are created.
The normal defaults apply when include/exclude are omitted.

List commands work offline even with invalid project configuration or
missing shim. Catalog entries include currently disabled rules. They are
not an assurance of semantic equivalence or runtime compatibility.

## Import

Imports are preview-only; text output is the candidate JSON, diagnostics
go to STDERR. With --output=json, result.candidate contains the candidate.
The source must be a regular file inside the project root; protected paths,
symlinks, parent traversal, inputs over 1 MiB, duplicates and depth over
64 are refused.

Pint accepts the versioned Laravel preset from Pint 1.32.4 (default when
omitted), plus explicit rule overrides. The upstream snapshot is distributed
under MIT (see resources/PINT-LICENSE.md). Other preset names, unknown
properties, rules and sets are refused. File selectors (exclude, notName,
notPath, name, path) are reported as omitted, not automatically translated.

PHP CS Fixer accepts JSON with an explicit rules object and optional
riskyAllowed boolean, or an exact declarative PHP subset:

```php
<?php
declare(strict_types=1);
use PhpCsFixer\Config;
return (new Config())
    ->setRules(['array_syntax' => ['syntax' => 'short']])
    ->setRiskyAllowed(false);
```

The optional use is required for the short class name; the fully qualified
\PhpCsFixer\Config is also accepted. Literal arrays, strings without
interpolation, decimal numbers, booleans and null are supported. Only
setRules (exactly once) and setRiskyAllowed (optional) are allowed, in either
order; comments are accepted. Other statements, Finder calls, dynamic
expressions, arbitrary aliases and @rulesets are refused. Export unsupported
configurations manually as declarative JSON. PHP source is parsed, never
required, evaluated, loaded or executed.

Known deprecated boolean aliases are normalized to incorporated replacements.
Conflicting names in the same configuration layer are refused. Source
values do not grant risk authorization; risky rules are disabled and reported
by default. Explicit --allow-risky requires --target-php and all existing
compatibility policy; source riskyAllowed=false may not be contradicted by
enabling its risky rules.

A candidate explicitly represents all catalog rules, applies the native
Core stage as part of Full, and contains include=[] to prevent implicit
selection. Review scope manually. Offline validation is structural, not
proof that engine-specific option objects are valid; pending_engine_validation
requires running Full --check with the pinned shim in a disposable copy.
Selection omissions and intentionally disabled risky rules are warnings,
not failure of the explicit rules migration. Unsupported or invalid input
returns 1 and candidate null. Neither migration modifies project files.
