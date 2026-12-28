# Migrating from 0.9.2 to 1.0.0

No intentional breaking change is planned. Keep the existing configuration,
CLI invocations, API calls, presets, extension bundles and cache opt-in.
Use the same PHP runtime and optional engine version when comparing outputs.

After the stable release is available, update the local Composer constraint
to ^1.0 (or the global installation with composer global require).
The Core installation needs no engine. For Full, keep
php-cs-fixer/shim:3.95.33 in the same installation. Check
vendor/bin/bracketsmith --version before invoking Full.

For a local project, review vendor/bin/bracketsmith --check first.
Use --dry-run or --diff for read-only preview; diff may contain source and
must not be published without review. Apply explicitly after reviewing the
result, then run --check again. Check exit 2 means changes are required,
while exit 1 is an operational error. The explicit PHP API returns 0/1,
not the CLI check code. Existing schema version 1 consumers remain valid.

When migrating from earlier 0.9.x versions, retain the 0.9.1 fix for ambiguous
POSIX paths and the 0.9.2 confinement of implicit Core selections, sanitization
of diagnostics and rejection of malformed tokenizer input. Explicit trusted
legacy paths still retain their documented scope; do not use them with
untrusted input. If a configuration now fails, check its canonical root,
protected paths, links and traversal; do not bypass the stricter boundary.

If Full is unavailable, ensure the shim version and PHP runtime are compatible
and the engine was installed alongside BracketSmith. Run Composer diagnostics
and audit in the relevant installation. See [support](support.md),
[contracts](contracts.md), and [developer experience](developer-experience.md).
