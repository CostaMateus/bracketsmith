# Declarative extensions (v0.8)

Core remains the default. Full still requires the explicitly installed, pinned
PHP-CS-Fixer shim (3.95.33). Installing BracketSmith does not discover or enable
extensions. An extension is a local, versioned data file, not a PHP plugin.

## Bundle schema 1

Save a portable bundle as `bracketsmith/extensions/team.json`:

```json
{
    "schemaVersion": 1,
    "namespace": "team",
    "presets": {
        "standard": {
            "extends": ["bracketsmith"],
            "rules": {"array_syntax": {"syntax": "short"}},
            "customRules": {"team:comma": true}
        },
        "backend": {
            "extends": ["team:standard"]
        }
    },
    "customRules": {
        "comma": {"operation": "space_after_comma", "spaces": 1},
        "semicolon": {"operation": "space_before_semicolon", "spaces": 0}
    }
}
```

The schema root accepts exactly `schemaVersion` (integer 1), `namespace`, and
optional object maps `presets` and `customRules`. At least one declaration is
required. Namespace and local names match ASCII `[a-z][a-z0-9-]{0,63}`;
public external IDs use `namespace:name`. Namespaces `bracketsmith` and
`php-cs-fixer` are reserved. Each file has a unique namespace. A preset has
exactly the required nonempty `extends` list and optional object maps `rules`
(engine rule names mapped to bool or complete option object) and `customRules`
(external IDs mapped to bool). A rule has exactly `operation` and integer
`spaces` (0 or 1). No unknown keys, duplicate JSON members, nonrepresentable
numbers, invalid UTF-8, executable data or coercions.

The consumer explicitly lists bundle paths in `bracketsmith.json`:

```json
{
    "format": {
        "mode": "full",
        "extensions": ["bracketsmith/extensions/team.json"],
        "preset": "team:backend",
        "customRules": {"team:semicolon": false}
    }
}
```

Share a bundle by copying and versioning this JSON file in each project; paths
are relative to the consumer root. No URL, registry, Composer discovery,
automatic activation or nested file references are supported.

## Resolution

Each external preset graph must lead to exactly one distinct official base:
`bracketsmith` (Safe) or `bracketsmith-legacy` (Legacy). Visit parents in their
declared order using depth-first post-order; apply an external ancestor once,
after its parents. Cycles, repeated parents, missing references, incompatible
bases and conflicting active operations fail closed. All declared bundles and
graphs are structurally validated, including inactive declarations.

Apply the official base first, then each external preset in the resolved order,
then the project/API overrides. A later value replaces the entire previous
value for that ID (no deep merge). The CLI `--preset=namespace:name` selects a
preset in the explicitly declared catalog; CLI mode, risk and target flags
retain precedence. A definition alone never activates a custom rule. A false
value disables it. Engine rule aliases accepted by an importer do not become
new catalog identities.

A bundle cannot authorize risky rules or choose target PHP, mode, scope or
cache. Full validates the final engine rules against the existing risk and
runtime policy. Legacy requires explicit risk authorization and target even
when inherited risky rules are disabled. Offline catalog inspection never
authorizes risk or starts the engine.

Core does not inherit Full preset rules or custom activations. To use a native
custom rule in Core, activate it explicitly:

```json
{
    "format": {
        "mode": "core",
        "extensions": ["bracketsmith/extensions/team.json"],
        "customRules": {"team:comma": true}
    }
}
```

## Native operation vocabulary

Only horizontal ASCII SP/TAB intervals may change. Operations execute in this
fixed order, independent of JSON member order:

1. `space_after_comma`: set the immediate interval after literal comma to zero
   or one ASCII space, except before closing delimiters, semicolon, comma,
   comments, attributes and protected PHP boundaries.
2. `space_before_semicolon`: set the immediate interval before literal semicolon
   to zero or one ASCII space, except after comma, semicolon, opening
   delimiters, comments, attributes and protected PHP boundaries.

Neither operation crosses line breaks, changes FF/VT/other whitespace, edits
strings, interpolation, backticks, heredoc/nowdoc, attributes, comments, PHP
tags, inline HTML or protected bytes. A complete string token may neighbor an
eligible external interval. Ambiguous context is skipped. Retokenization
checks non-whitespace tokens and protected bytes. Identical enabled operations
coalesce; enabled operations with the same name and different spaces are an
error.

Core with custom operations lints the input, applies the native formatter then
custom operations, lints the result and proves convergence within four complete
passes. Full applies PHP-CS-Fixer, native formatting, custom operations and lint
on isolated staged files, with the same four-pass bound. A final state equal
to the preceding state is convergence even if intermediate stages differ.
Cycles, invalid syntax and invariant failures are errors; Full does not write
any file if preparation fails. Legacy Core without custom operations retains
its prior behavior.

## Catalog and CLI

```sh
vendor/bin/bracketsmith --list-presets --with-extensions
vendor/bin/bracketsmith --list-rules --with-extensions --output=json
vendor/bin/bracketsmith --full --preset=team:backend --check --diff --output=json
```

Without `--with-extensions`, list commands remain offline and do not read project
configuration. The new flag is allowed only with `--list-presets` or
`--list-rules` and optional `--output=text|json`; the extended listing reads
only configuration and declared bundles. Built-in entries keep their existing
order and shape; extensions are appended in ASCII ID order.

JSON schemaVersion 1 is preserved. Extended preset entries in
`result.extensionPresets` have `name`, ordered `extends`, official `base`,
`requiresRisk`, `requiresTarget`. Extended rule entries in `result.customRules`
have `name`, `operation`, `spaces`, `risky: false`, `enabledByDefault: false`.
In text extended preset lines use
`ID base=BASE extends=PARENT1,PARENT2 requiresRisk=yes/no requiresTarget=yes/no`;
rule lines use `ID operation=OP spaces=0/1 risky=no enabledByDefault=no`.
All lines terminate with LF. Formatting reports add `result.extensions` only
when an extension context is explicitly selected and resolved, with `preset`
(Full ID, or null in Core) and sorted `customRules` (enabled IDs).
Ordinary list, help, version, init and import do not discover bundles.

## Safety and limits

| Constraint | Limit |
|---|---:|
| Individual bundle / opt-in configuration | 256 KiB |
| Total bundle bytes | 1 MiB |
| Bundle files | 16 |
| Presets / custom rules | 128 each |
| Direct parents | 8 |
| Graph depth (including base) / JSON depth | 16 / 32 |
| Source/output per file in custom/API flow | 16 MiB |
| Complete convergence passes | 4 |

Bundle paths are local relative lowercase `.json` paths with slash
separators, not absolute paths, wrappers, globs, traversal, alternate data
streams or Windows reserved names. Files must be regular, unique and inside
the canonical root; symlinks, reparse points, hardlinks and protected paths
(`.git`, `vendor`, `node_modules`, `storage`, `bootstrap/cache`) are rejected.
Windows proves file identity on local NTFS using package-owned PowerShell
and Win32 handle metadata; unavailable proof is a failure, not a fallback.
Only verified, bounded snapshots are loaded before any source, cache, Git or
engine access. No plugin executes. Checks detect observable identity changes,
not malicious races by another process with the same privileges, administrator
or compromised OS. The legacy config parser additionally rejects ambiguous
duplicate JSON members; other valid legacy configurations retain their prior
size contract.

The cache is **not eligible** for any explicitly extended context, including
inactive definitions and empty explicit extension lists: with `--cache`,
`bypassed/skipped` and no storage reads or writes; `--no-cache` remains
`disabled/not_requested`. The built-in cache proof is unchanged in scope.
Git selection retains its intersection semantics and does not modify refs or
index. Existing PHP child memory limits (engine 512M, lint 128M) remain PHP
allocator limits, not a guarantee about OS RSS or parent process exhaustion.

Stable diagnostic codes include `EXTENSION_INVALID`, `EXTENSION_UNSAFE_PATH`,
`PRESET_CYCLE`, `PRESET_CONFLICT`, `RULE_INVARIANT_FAILED`, `RESOURCE_LIMIT`,
and existing operational codes; no source or bundle contents appear in the
diagnostic message.

## Portable contracts

The schema, graph traversal, precedence, operation order, limits, byte
invariants, result shape and codes above define portable behavior, independent
of PHP class layout or numeric tokenizer IDs. The
`tests/fixtures/portable-v1/manifest.json` fixtures include exact input/output
bytes, SHA-256 digests, minimum PHP versions, operations, expected status,
exit code and diagnostics. The manifest also records portable graph-resolution and unsafe-path cases, including cycles, inheritance order and Windows path forms. Source fixtures are stored as raw files rather than assuming
UTF-8 source. Full still uses PHP-CS-Fixer; this specification is not a Rust
implementation or a guarantee of future engine equivalence.
