# 🧰 BracketSmith

**BracketSmith** is a lightweight PHP tool for standardizing array spacing — keeping your square brackets `[ ]` clean and consistent.

Non-empty inline arrays, destructuring and index accesses get one space next to
each bracket; empty inline arrays use `[]`. Existing line breaks and indentation
are preserved. Entire attribute groups such as `#[Example([1])]` are left
untouched, including arrays, spaces, strings and comments inside their arguments.

---

## Compatibility

BracketSmith supports PHP **7.4** and **8.1–8.6** and requires the native
`json` and `tokenizer` extensions.

BracketSmith has no Laravel or other runtime package dependency. It can format
files in Laravel 12/13 projects without a service provider or Artisan bootstrap.
The default directories follow common Laravel layouts; the selected CLI PHP
runtime determines which PHP syntax can be understood by its tokenizer.

Development dependencies resolve PHPUnit 9.6, 10.5, 11.5, 12.5 or 13.2+ according to
the PHP version. Tests run on PHP 7.4 and 8.1–8.6 on Linux and Windows in CI.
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
as well as a writable target. File symlinks resolve to their targets; files with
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
Only `include` and `exclude` configuration keys are accepted. If a configuration
file contains unknown keys, invalid JSON, invalid path lists or
cannot be read, processing stops with an error. It does not fall back to default
directories and modify unintended files. Exclusions accept either Windows or Unix
directory separators during directory traversal; explicit file arguments are
processed directly.

Every path explicitly selected through `include`, `setInclude()` or CLI arguments
must exist, otherwise processing reports failure. Missing default directories
remain optional, allowing projects without `lang/` or other standard folders.

Copy `bracketsmith.json.example` to get started.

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
