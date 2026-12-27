# Formatting architecture and effect boundaries

The package uses four related flows with distinct compatibility contracts:

| Flow | Resolution and transformations | Effects |
| --- | --- | --- |
| Legacy Core | Configuration/CLI overrides, BracketFormatter; TOKEN_PARSE for changed output | CoreFileFinder, AtomicFileWriter, console/report; implicit paths preflighted, trusted explicit legacy paths |
| Explicit or custom Core | Explicit options or opted-in bundle resolution, CorePipeline, BracketFormatter then Whitespace, syntax validation and convergence | Isolated staged lint; API preview is read-only, apply verifies a single file |
| CLI Full | Configuration, preset/risk/target, FullFileFinder, FullPipeline; engine, native and custom steps, lint and whole-set convergence | Isolated staging, verify snapshots before replacement; optional Git and cache |
| API Full | Explicit root/options and virtual filename, FullPipeline::formatSource | Isolated staging, no CLI state or Git/cache; explicit single-file apply |

BracketFormatter buffers trailing horizontal whitespace rather than repeatedly scanning the accumulated output. It tracks attribute groups, interpolation and heredoc contexts
for square-bracket spacing. Whitespace independently tokenizes source for
its distinct interval operations and validates significant tokens/protected
bytes. Combining these without a demonstrated defect would risk changing
legacy behavior; the separate implementations remain covered by exact-byte
regressions. No public tokenizer interface is introduced.

Command Application scopes Configuration overrides, RunContext and
ExecutionReport to an invocation; these are internal. API Formatter is
root-scoped and independent of ambient CLI configuration. GitSelection,
CacheStore/Fingerprint, Process/SyntaxValidator and PhpCsFixerFormatter
are existing boundaries for effects. No new container, plugin contract or
mandatory runtime dependency is needed to describe them.

AtomicFileWriter verifies the observed file identity and source snapshot
and replaces changed files with a same-directory temporary file. Full
prepares all files before the first replacement. A failure after a
successful earlier replacement is not a global transaction. Temporary
staging and cache records have different lifetimes and trust boundaries.
See the [public contracts](contracts.md) for invariants and limitations.
