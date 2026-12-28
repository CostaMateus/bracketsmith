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
individual commits. The CI check recognizes GitHub's default `Merge pull request #N from owner/branch`
subject only on two-parent merge commits. This is a message-shape exemption,
not proof of the author or origin. All individual commits introduced by a
merge are still checked.

### Automated validation

The **Conventional Commits / Validate commit messages** GitHub Actions job
checks every new commit in pull requests targeting `main` and pushes to
`main`. It uses the event's base and head commit IDs rather than scanning
published history. Tag pushes do not trigger this workflow.

The validator checks the commit header, the types listed above
(case-insensitively), scope, description, blank line before the body or
footers, and explicit breaking-change trailers. Both `BREAKING CHANGE:`
and `BREAKING-CHANGE:` are accepted; the token must be uppercase.
Free-form prose and ordinary multiline footer values are allowed. The
validator does not infer semantic intent, the language of descriptions,
or whether a change actually requires a breaking-change marker.

Temporary `fixup!` and `squash!` commits must be cleaned up before submitting
a pull request. A failed check does not rewrite any commit or create a
release. To require the check before a merge, configure the corresponding
GitHub branch protection or ruleset separately.

Run the validator tests locally with Python 3 and Git:

```sh
python3 -m unittest discover -s .github/scripts -p 'test_check_commits.py'
```

## Changelog and releases

Document user-visible changes in [CHANGELOG.md](CHANGELOG.md). Conventional
commit types communicate release intent; they do not automatically publish
a package or determine the exact next version on their own, especially while
BracketSmith is in the 0.x series. Tag and release decisions remain explicit.

Before publishing an approved version, replace its unreleased heading with
the release date (YYYY-MM-DD). Never move or rewrite published tags just to
correct documentation.

For public behavior changes, follow [public contracts](docs/contracts.md) and
[maintenance policy](docs/support.md). Report vulnerabilities privately as
described in [SECURITY.md](SECURITY.md).
