# Incremental formatting and convergence cache

The CLI defaults and PHP facade are unchanged. These features are opt-in and
are not configuration-file keys.

## Git selection (Core or Full)

Run from the canonical root of a non-bare Git working tree:

```sh
bracketsmith --dirty --check --output=json
bracketsmith --full --changed-since=main --diff src/ tests/
bracketsmith --dirty app/Models/
```

`--dirty` selects the union of staged and unstaged tracked changes and untracked
files not ignored by Git. `--changed-since=REF` adds paths committed between the
unique merge base of the resolved commit and HEAD. A branch, commit-pointing
tag, or commit SHA is accepted; empty refs, ranges, option-like refs and missing
or ambiguous merge bases fail without falling back to a whole-project format.
An unborn HEAD supports dirty selection, not changed-since.

Both strategies are mutually exclusive. The selected paths intersect the normal
configured includes (or the supplied positional paths), exclusions, and strict
Full filesystem policy in both modes. Only existing PHP files, excluding Blade,
within the working tree can be selected. Deletions, protected directories,
nested repositories and submodules are not formatted. Present rename destinations
are selected. A conflict in scope is an error. A valid empty set processes zero
files; Full still probes the engine and its rules. On POSIX, literal backslashes
in strict project roots and explicitly selected scopes are rejected rather
than interpreted as separators. Ambiguous Git candidate paths also fail closed.
The same strict selector is used for Full outside incremental mode.

Formatting operates on current working-tree bytes, **not** staged blobs. No
checkout, staging, commit, fetch, or index update is performed. Git is optional
for all invocations without these flags. Git configuration is conservatively
preflighted: external filters (including LFS), includes, fsmonitor, redirected
metadata, and unsupported local/worktree configuration may cause rejection.
System/global Git configuration and environment redirection are suppressed, and
external diff and text conversion are disabled. This is a local read-only
selection mechanism, not a sandbox for an adversarial operating system or
concurrent same-account edits.

## Full convergence cache

```sh
bracketsmith --full --cache src/ tests/       # format and store a proof
bracketsmith --full --cache --check src/ tests/
bracketsmith --full --no-cache src/ tests/
bracketsmith --clear-cache --output=json
```

The persistent cache is disabled by default. `--cache` and `--no-cache`
require effective Full mode and cannot be combined. Neither implicitly selects
Full. A warm hit means the *entire ordered selected set* is known to be
convergent and syntax-validated; actual source bytes, paths, selection context,
resolved rules, risk, target, package/engine and PHP runtime fingerprints must
match. The engine's actual version and file identity are still checked.
There is no per-file persistent cache, stored formatted source, replay of
output, or promise that independently formatted subsets converge identically.
A single byte change (even with preserved size and mtime), rename, scope change,
or context change invalidates the entire proof.

Normal successful formatting can replace its project's last proof. Check,
dry-run and diff can read an existing proof but never create a cache directory
or store a proof. Empty Full selections always validate the engine. Explicit
rule overrides and unproven runtime contexts bypass caching; the complete
formatting pipeline remains authoritative. `--no-cache` and invocations without
a cache flag do not inspect persistent storage.

Unix uses absolute `XDG_CACHE_HOME` or `$HOME/.cache`; Windows uses absolute
`LOCALAPPDATA`. The versioned `bracketsmith/v1` namespace contains one JSON proof
per canonical project root, named by a SHA-256 digest, limited to 64 KiB.
There are no source bytes, credentials, raw environment values, commands or
PHP configuration in a proof. Unix verifies ownership, no redirected path
components, private 0700 namespace directories, regular 0600 single-link files;
Windows requires native NTFS ACL, reparse and hard-link checks using installed
Windows PowerShell and Win32 file-handle metadata. If native proof cannot be obtained
the cache is bypassed; no weaker fallback is trusted. An unsafe location
(including within the project) is rejected.

The trust boundary is the local account. Do not restore proofs from shared or
untrusted CI caches, PR artifacts or other accounts. A valid-looking proof is
not a cryptographic signature or protection against the same user, administrators,
or a compromised OS. No global project lock or filesystem transaction is
promised. Concurrent writes use exclusive same-directory temporaries and
replacement; readers treat unverified states as misses. There is no automatic
TTL or global eviction. Use `--clear-cache` (only optional `--full` and
`--output=text|json`) to remove the current root's verified record. Missing
records are success; unsafe locations fail. It does not need Git, the shim,
or a valid project configuration, and never recursively deletes directories.

## JSON and diagnostics

The JSON schema stays at version 1. New optional result fields appear only
when explicitly requested:

```json
{
  "selection": {"strategy": "dirty", "selected": 2},
  "cache": {"status": "hit", "write": "not_requested"}
}
```

Selection strategies: `dirty`, `changed-since`. Cache statuses:
`hit`, `miss`, `bypassed`, `disabled`; write statuses:
`stored`, `not_requested`, `skipped`, `failed`.
`--clear-cache` has command `clear-cache` and result `{"cleared": true}`
when it removes a record, false when absent. Operational errors can have null
results. Existing statistics count actual selected files even on a hit.
Exit 0 succeeds; exit 1 is an operational/configuration error; exit 2 is
reserved for check differences with no errors.

Git errors: `GIT_UNAVAILABLE`, `GIT_REPOSITORY`, `GIT_REFERENCE`,
`GIT_FAILURE`, `GIT_CONFLICT`. Cache warnings:
`CACHE_UNAVAILABLE`, `CACHE_INVALID`, `CACHE_WRITE_FAILED`.
Clear failure: `CACHE_CLEAR_FAILED`. Cache warnings do not conceal formatting
errors or differences. JSON output remains a single document; textual warnings
are emitted on STDERR. New flags cannot be combined with help, version,
initialization, catalog inspection or import actions.

## Internal performance and measurement

Full remains sequential with at most four whole-set engine passes. Isolated
syntax checks use the runtime's `php -n -l`; PHP 7.4 and runtimes without
demonstrated multi-argument support use single-file lint. A valid/valid and
valid/invalid-last probe establishes batch capability on PHP 8.3 and newer.
Batches contain at most 32 files and use a conservative 12,000-unit argument
budget; incomplete output falls back to single-file validation. A successful
exact-byte memo is scoped to the invocation, limited to 4,096 entries and
8 MiB of source bytes. Failures are never memoized.

Run `python3 tools/benchmark.py --help` for the paired benchmark harness.
It uses isolated copies of a corpus's src/tests, verifies source hashes and
output equivalence, alternates baseline and candidate runs, records raw times
and responses, and includes cache-cold and cache-warm runs on Unix. Use at least
seven repetitions; report medians and dispersion and distinguish cold Full
convergence from a warm cache hit and from the single-engine pass performed
by other formatters. Timing thresholds are not enforced on shared CI runners.
