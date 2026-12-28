# Public contracts

This document defines the stable public interfaces for 1.0.0. Internal
classes, private fields, tokenizer IDs and implementation details do not
constitute a public API. The PHP runtime requirement and optional Full engine
remain unchanged.

## PHP interfaces

| Class | Public methods |
| --- | --- |
| BracketSmith\\BracketSmith | __construct(bool $dry_run=false, bool $verbose=false); run(array $files_from_cli=[]):bool; check(array $files_from_cli=[]):bool; processDirectory(string $dir_path):bool; processFile(string $path):bool; setInclude(array $include):self; getStats():array |
| BracketSmith\\Api\\Formatter | __construct(string $projectRoot); formatString(string $source,array $options=[],string $filename='input.php'):FormatResult; formatFile(string $path,array $options=[]):FormatResult; applyFile(string $path,array $options=[]):FormatResult; listPresets(array $extensions=[]):array; listRules(array $extensions=[]):array |
| BracketSmith\\Api\\FormatResult | getStatus():string; getOutput():?string; getChanged():?bool; getWritten():?bool; getExitCode():int; getDiagnostics():array; toArray():array |

The legacy facade is not final; the explicit API and result are final.
The result constructor is internal. The legacy facade reports boolean success,
not CLI's check exit code. Stats reset for run/check and accumulate for direct
calls. The explicit API operates on its canonical project root, does not discover
configuration or change cwd, and uses explicit options. See [API](api.md).

## CLI and data contracts

- Existing options, defaults, modes and argument combinations remain as
  specified in the [README](../README.md) and [developer experience](developer-experience.md).
  A successful check with differences returns 2; errors take precedence (1).
  Dry run and diff do not rewrite source. Default apply is explicit on the CLI.
- JSON schemaVersion 1, command, status, exitCode, complete, result and
  diagnostics are the machine-readable envelope. File entries include path,
  status and attempt; optional metadata is emitted only for applicable
  opt-in contexts. Consumers should use diagnostic codes rather than
  incidental human text. Source appears only in explicitly requested diffs.
- Declarative configuration, preset/rule names, bundle schema 1,
  resolution order, limits and extension metadata are documented in
  [extensions](extensibility.md) and [presets](presets.md).
- [Git selection and cache](incremental-formatting.md) are opt-in CLI contracts.
  The cache is scoped to an exact selected set and trusted local account;
  neither the cache nor Git selection authorizes an external write.

The Core preserves protected bytes, line endings and indentation. Full uses
the pinned optional engine and may normalize bytes according to its rules.
The execution runtime determines syntax support; target PHP is not the
execution runtime. Legacy Core checks changed output; explicit API/custom
and Full use isolated lint. Preview never changes source; unchanged files
are not rewritten. No multi-file transaction, thread-safety, ACL/xattr
preservation, absolute RSS limit or power-loss durability is guaranteed.
Security boundaries differ by flow. Implicit Core discovery and repository
configuration are confined to the canonical project root and preflighted
before source processing (including preview). Trusted explicit CLI paths,
direct legacy facade calls and programmatic setInclude retain intentional
legacy path semantics. The stricter API, custom, incremental and Full
boundaries are not relaxed. Text diagnostics escape untrusted control bytes;
JSON paths and diff constraints retain their existing contracts.

Public behavior is exercised by explicit signature checks, raw fixtures,
installed CLI checks and integration tests. Any change to documented behavior follows the [maintenance policy](support.md) and requires regression evidence.

## Inventory

The [CLI reference](../README.md), [developer experience](developer-experience.md),
[declarative extensions](extensibility.md), [presets](presets.md) and
[incremental formatting](incremental-formatting.md) jointly define the
supported CLI options, JSON fields, contextual metadata, diagnostic codes
and declared limits. Public configuration keys are include, exclude and format;
format keys are mode, preset, allowRisky, targetPhp, rules, extensions and
customRules. The API accepts the explicit format options, not include/exclude.
The built-in native operation names and preset catalog are stable.

The complete option inventory is positional paths, `--`, `--dry-run`,
`--check`, `--verbose`, `--help`, `--version`, `--core`, `--full`,
`--allow-risky`, `--no-risky`, `--diff`, `--init`, `--list-presets`,
`--list-rules`, `--cache`, `--no-cache`, `--clear-cache`, `--dirty`,
`--with-extensions`, `--preset=NAME`, `--target-php=VERSION`,
`--output=FORMAT`, `--import-pint=FILE`, `--import-php-cs-fixer=FILE`
and `--changed-since=REF`. The referenced command documentation defines
valid combinations and effect boundaries.

The public diagnostic vocabulary is:

- CLI/configuration: INVALID_ARGUMENT, INVALID_CONFIG, CONFIG_EXISTS.
- Engine and validation: ENGINE_UNAVAILABLE, ENGINE_INCOMPATIBLE,
  ENGINE_FAILURE, INVALID_SYNTAX, NOT_CONVERGENT, RESOURCE_LIMIT,
  RULE_INVARIANT_FAILED.
- Files and reports: FILE_READ_FAILED, FILE_WRITE_FAILED, PATH_REJECTED,
  DIFF_UNAVAILABLE.
- Imports: IMPORT_INVALID, IMPORT_UNSUPPORTED, IMPORT_RISK_DISABLED,
  IMPORT_SELECTION_OMITTED, IMPORT_ENGINE_VALIDATION_REQUIRED,
  IMPORT_SELECT_FILES.
- Extensions: EXTENSION_INVALID, EXTENSION_UNSAFE_PATH, PRESET_CYCLE,
  PRESET_CONFLICT.
- Selection: GIT_UNAVAILABLE, GIT_REPOSITORY, GIT_REFERENCE, GIT_FAILURE,
  GIT_CONFLICT.
- Cache: CACHE_UNAVAILABLE, CACHE_INVALID, CACHE_WRITE_FAILED,
  CACHE_CLEAR_FAILED.

The three named PHP classes, their documented methods (including parameter
names/defaults and return types), finality and legacy virtual dispatch are
public. No other symbol is public merely because PHP makes it accessible.
The constructor of FormatResult is internal; consumers obtain results from
Formatter. Diagnostic codes and declared data shapes are stable; incidental
message text, unspecified ordering, implementation details and the physical
cache format are not public contracts. Invalid input and previously documented
security/effect limitations are not compatibility guarantees.
