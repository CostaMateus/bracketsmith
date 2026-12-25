# Contributing

## Commit messages

BracketSmith uses [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/) for new commits. Write messages in English and use a concise, imperative description.

```text
type(scope): description
```

The scope is optional. Use a body or footers when they help explain the change.

| Type | Purpose |
| --- | --- |
| `feat` | Introduce functionality |
| `fix` | Correct a defect |
| `docs` | Update documentation |
| `test` | Add or change tests |
| `refactor` | Restructure code without changing behavior |
| `perf` | Improve performance |
| `style` | Make formatting-only changes |
| `build` | Change build tools or dependencies |
| `ci` | Change continuous integration |
| `chore` | Perform other maintenance |
| `revert` | Revert a previous change |

Examples:

```text
feat(cli): add a formatting report
fix(import): reject unsupported rule options
docs: update configuration examples
test(core): cover nested array formatting
ci: expand the compatibility matrix
```

Identify breaking changes with an exclamation mark before the colon or a
`BREAKING CHANGE:` footer. Explain the impact and migration path.

```text
feat(config)!: replace a configuration key

BREAKING CHANGE: update existing configuration files to the new key.
```

Keep commits focused and preserve existing published history. When creating
a merge commit manually, use a conventional message such as
`chore(merge): integrate formatting improvements` while retaining the
individual commits. Automatically generated merge commits are exempt when
their messages cannot be customized.

## Changelog and releases

Document user-visible changes in [CHANGELOG.md](CHANGELOG.md). Conventional
commit types communicate release intent; they do not automatically publish
a package or determine the exact next version on their own, especially while
BracketSmith is in the 0.x series. Tag and release decisions remain explicit.

Before publishing an approved version, replace its unreleased heading with
the release date (YYYY-MM-DD). Never move or rewrite published tags just to
correct documentation.
