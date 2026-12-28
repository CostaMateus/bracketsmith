# 🧰 BracketSmith

**BracketSmith** is an opinionated and extensible PHP code formatter with optional PHP CS Fixer integration. Its default core mode standardizes square bracket spacing; opt into full mode for the broader opinionated style.

Non-empty inline arrays, destructuring and index accesses get one space next to
each bracket; empty inline arrays use `[]`. Existing line breaks and indentation
are preserved. Entire attribute groups such as `#[Example([1])]` are left
untouched, including arrays, spaces, strings and comments inside their arguments.

---

## Compatibility

See [public contracts](docs/contracts.md), [formatting architecture](docs/architecture.md), [support and maintenance](docs/support.md), [security](SECURITY.md), and the [0.9.2 migration guide](docs/migration-1.0.md).

BracketSmith supports PHP **7.4** and **8.1–8.6** and requires the native
`json` and `tokenizer` extensions.

The core has no Laravel, Symfony or PHP CS Fixer runtime package dependency. Full mode requires the separately installed, exactly versioned shim. It can format
files in Laravel 12/13 projects without a service provider or Artisan bootstrap.
The default directories follow common Laravel layouts; the selected CLI PHP
runtime determines which PHP syntax can be understood by its tokenizer.

Development dependencies resolve PHPUnit 9.6, 10.5, 11.5, 12.5 or 13.2+ according to
the PHP version. The core CI matrix covers PHP 7.4 and 8.1–8.6 on Linux and Windows. Full mode targets PHP 7.4 and 8.1–8.5 on both platforms; PHP 8.6 is experimental for the integrated engine. PHP 8.0 is a possible target, not a supported BracketSmith runtime.
See [CHANGELOG.md](CHANGELOG.md) for the compatibility findings and validation.

---

## 🚀 Installations

```bash
composer require costamateus/bracketsmith
```

Or for global use:

```bash
composer global require costamateus/bracketsmith
```

To enable optional full formatting, install the pinned engine into the same Composer installation:

```bash
composer require --dev costamateus/bracketsmith php-cs-fixer/shim:3.95.33
# Or globally:
composer global require costamateus/bracketsmith php-cs-fixer/shim:3.95.33
```

Installing the shim does not activate full mode; it remains opt-in. No engine is downloaded, no PATH lookup is performed, and other shim releases are refused in full mode.

---

## 💡 CLI usage

```bash
vendor/bin/bracketsmith --dry-run
```

Optional parameters:

- `--dry-run` → previews changes without writing files.
- `--check` → checks formatting and returns 2 when files would change.
- `--verbose` → shows processed files.
- `--help` → displays help information.
- `--version` → displays the package version and optional engine availability.
- `--core` / `--full` → explicitly select one mode, overriding configuration.
- `--preset=bracketsmith` / `--preset=bracketsmith-legacy` → select a full-mode preset.
- `--allow-risky` / `--no-risky` → authorize or prohibit risky rules in full mode.
- `--target-php=8.4` → declare the minimum target PHP version in full mode.
- `--dirty` / `--changed-since=REF` → restrict processing to eligible changes in a Git working tree.
- `--cache` / `--no-cache` → enable or explicitly disable the Full exact-set convergence cache.
- `--clear-cache` → remove the current project's verified cache record.
- See [Incremental formatting and cache](docs/incremental-formatting.md) for the contracts, security boundaries and examples.
- It is possible to pass specific files or directories:
  ```bash
  vendor/bin/bracketsmith app/Models/User.php    # Process single file
  vendor/bin/bracketsmith app/Models/            # Process directory
  ```

Exit status is `0` on successful processing (including a dry-run that finds
changes), and `1` for configuration or processing failures. Dry-run never rewrites
files. Unknown options (including misspelled flags) fail before processing any
file. Options may appear before or after paths; use `--` to end option parsing
when a file name starts with a dash, for example `bracketsmith -- --file.php`.

Before accepting a change, BracketSmith parses the proposed output with the CLI
PHP runtime. If parsing fails, the original file is left untouched and the
operation fails, including in dry-run mode. Use a PHP runtime that supports the
source syntax. Unmodified files are not linted by this check.

Changed files are written completely to a temporary file in the same directory
and then replaced with `rename`. A temporary-write or replacement failure leaves
the original intact and returns an error. This requires directory write access
as well as a writable target. Explicit legacy Core file symlinks resolve to their targets; files with
multiple hard links are refused to avoid breaking their shared-file semantics.
Basic permission bits, owner and group are preserved where supported; extended
ACLs and other filesystem attributes are not copied by native PHP replacement.

Content is checked again before replacement to detect intervening edits. This
is not a lock against simultaneous writers, a transaction across multiple files,
or a guarantee of durability through power loss. Coordinate concurrent writers
externally; earlier successful file changes are not rolled back if another fails.

---


### Formatting checks in CI

| Mode | Writes files | Exit status |
| --- | --- | --- |
| Default | Yes | 0 on success, 1 on error |
| `--dry-run` | No | 0 on success, even when files would change, or 1 on error |
| `--check` | No | 0 when clean, 1 on error, or 2 when formatting is required |

Use `--check` to report every file that would change and fail the job when
formatting is required. Operational errors go to STDERR and take priority over
formatting differences. Add `--verbose` to list files that need no changes.
Options may appear before or after paths. Use `--` for dash-prefixed filenames.
Choose either `--check` or `--dry-run` for each invocation.

Projects using BracketSmith as a Composer development dependency can use:

~~~json
{
    "scripts": {
        "format": "@php vendor/bin/bracketsmith",
        "format:check": "@php vendor/bin/bracketsmith --check"
    }
}
~~~

Composer propagates the exit status to GitHub Actions:

~~~yaml
- name: Check PHP array formatting
  run: composer format:check
~~~

## Developer experience

Preview the final changes without writing, inspect the catalog offline, or
prepare a new configuration:

```bash
vendor/bin/bracketsmith --full --check --diff
vendor/bin/bracketsmith --check --output=json
vendor/bin/bracketsmith --init --full --target-php=8.2
vendor/bin/bracketsmith --list-presets
vendor/bin/bracketsmith --list-rules --output=json
vendor/bin/bracketsmith --import-pint=pint.json
vendor/bin/bracketsmith --import-php-cs-fixer=.php-cs-fixer.dist.php
```

Diff is always read-only. JSON output is opt-in, versioned and suitable for
automation. Initialization never overwrites an existing configuration.
Imports produce a candidate without executing source configurations or
changing project files. Review the file selection, disabled risky rules
and engine-validation warnings before adoption. See the [developer
experience contracts](docs/developer-experience.md) for supported options,
report schema, import grammar and limits.

## ⚙️ Configuration

You can customize which directories and files to process by creating a `bracketsmith.json` file in your project root.

Example `bracketsmith.json`:

```json
{
	"include": ["app/", "routes/"],
	"exclude": ["vendor/", "storage/", "node_modules/"]
}
```

- `include`: List of directory/file paths to process. Glob patterns are not supported.
- `exclude`: Array of patterns to skip (substrings in file paths).

If no config file is found, default include and exclude patterns are used.
Only `include`, `exclude` and the optional `format` object are accepted. If a configuration
file contains unknown keys, invalid JSON, invalid path lists or
cannot be read, processing stops with an error. It does not fall back to default
directories and modify unintended files. Exclusions accept either Windows or Unix
directory separators during directory traversal; explicit file arguments are
processed directly in core mode.

Every path explicitly selected through `include`, `setInclude()` or CLI arguments
must exist, otherwise processing reports failure. Missing default directories
remain optional, allowing projects without `lang/` or other standard folders.

Since 0.9.2, implicit Core discovery and repository configuration paths are
confined to the canonical project root. The complete selection is checked
before source content is read or changed; unsafe, ambiguous, protected or
multiply linked paths in the selection fail with `PATH_REJECTED`. Symlinked
selected paths are rejected. Trusted explicit CLI arguments, direct facade
calls and programmatic `setInclude()` retain legacy Core path semantics,
including intentionally selected paths outside the root. Do not run the
formatter on untrusted code as a substitute for process isolation. Full,
incremental, custom and explicit API restrictions remain unchanged.
Human-readable diagnostics escape terminal control characters; JSON and
safe diff output retain their existing contracts.

Copy `bracketsmith.json.example` to get started. Existing configurations without
`format` remain in core mode. For example, enable the conservative full preset:

```json
{
    "include": ["src/", "tests/"],
    "format": {
        "mode": "full",
        "preset": "bracketsmith",
        "allowRisky": false,
        "targetPhp": "8.2",
        "rules": {
            "group_import": false,
            "single_import_per_statement": false
        }
    }
}
```

Defaults are `mode: core`, `preset: bracketsmith`, `allowRisky: false`, no
target and no rule overrides. Precedence is defaults, selected preset, project
configuration, then explicit CLI flags. All configuration is structurally
validated even in core mode; engine-dependent validation occurs only in full
mode. Preset, risk and target flags are rejected in core mode. Rule overrides
are booleans or rule-option objects from the incorporated catalog only.

## Full formatting

```bash
vendor/bin/bracketsmith --full --check src/ tests/
vendor/bin/bracketsmith --full --dry-run
vendor/bin/bracketsmith --full --preset=bracketsmith-legacy --allow-risky --target-php=8.4
```

The conservative preset disables potentially behavior-changing rules; granting
risk permission alone does not enable them. The legacy preset requires explicit
risk authorization and a compatible target. See [presets and risk policy](docs/presets.md).

The working directory is the project root. Full mode selects regular lowercase
`.php` files, not `.blade.php` files, and protects `.git`, `vendor`,
`node_modules`, `storage` and `bootstrap/cache`, even if explicitly included.
It skips excluded or symlinked entries during traversal and rejects invalid or
protected explicit paths, paths outside the root and multiply linked files.
Canonical paths are deduplicated. On POSIX, strict selection rejects a
project root, explicit path or eligible traversed entry containing a literal
backslash instead of treating it as a directory separator. This also applies
to incremental selection and custom Core flows that use the strict selector.
Windows directory separators and legacy non-incremental Core behavior remain
unchanged.

Full mode stages all files in a private temporary directory, validates every
input with the execution runtime, runs PHP CS Fixer followed by the native
formatter, and validates each resulting state. It stops after at most four
complete passes including confirmation of stability; cycles or failure to
converge return error 1. It uses an isolated generated configuration, no
project Pint/PHP CS Fixer config, no cache, no parallel engine and bounded
subprocess execution. PHP CS Fixer version checks and formatting use an explicit
PHP memory limit of 512 MiB (`memory_limit=512M`), and isolated syntax checks
use 128 MiB (`memory_limit=128M`), independent of inherited PHP settings.
Memory exhaustion is an operational error (exit 1), not invalid syntax.
These are PHP-managed allocation limits, not OS-level process or total RSS
limits. Only final net differences count. Before any write it
revalidates the originals, then replaces changed files atomically one at a
time, stopping on the first failure. There is no multi-file rollback.
Preview modes preserve content, modification time and permissions.
Temporary data is cleaned after handled failures.

Core preserves complete attribute groups and non-whitespace tokens in its
native transformation; full mode may alter attributes, imports, comments,
PHPDoc and other syntax as a result of its additional rules. Neither lint nor
the conservative profile is an absolute semantic-equivalence guarantee.
The declared target is a compatibility guard for known rule requirements,
not a transpiler or a substitute for testing on the actual deployment runtime.

### PHP API

The public `BracketSmith\BracketSmith` facade and existing signatures remain
unchanged. The existing methods honor the project's configured mode. Each
`run()` or `check()` resets statistics; direct `processFile()` and
`processDirectory()` calls accumulate them within that session. In full mode
each selected canonical file is counted once per invocation, and changes
reflect only final differences in previews or successful replacements in
write mode. Failures return false; invalid construction configuration throws.

---

## 🧪 Tests

```bash
composer install
composer test
```

Tests exercise formatting, token preservation, CLI exit codes, dry-run,
idempotence, configuration validation, directory errors, failed atomic writes,
complete attribute preservation and cross-platform
exclusions using disposable files. They never format an existing application.

---

## 📄 License

MIT © [Mateus Costa](https://github.com/costamateus)

## Declarative extensions and PHP API

Version 0.8 introduces explicit shared JSON presets, narrowly scoped native custom rules and a public PHP formatting API. Core stays the default, and extensions are never discovered automatically. See the [extension contract](docs/extensibility.md) and [public API](docs/api.md).
