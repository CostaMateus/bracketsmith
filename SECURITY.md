# Security policy

## Supported releases

Report reproducible vulnerabilities in the current stable BracketSmith
release. Earlier releases can be affected; upgrade to a maintained runtime
and the latest applicable package release. See [support](docs/support.md).
There is no promised response or fix deadline.

## Reporting

Use the repository's [private vulnerability reporting facility](https://github.com/CostaMateus/bracketsmith/security/advisories/new) if available.
Do not publish exploit details, credentials, or sensitive source code in
public issues. If private reporting is unavailable, contact the maintainer privately at
[mateus@costamateus.com.br](mailto:mateus@costamateus.com.br).

Provide the package version, PHP version, operating system, mode, relevant
configuration and a minimal sanitized reproducer with expected and observed
effects. The maintainer will review severity, scope, and regression evidence.

## Trust boundaries

Implicit Core discovery and configuration are confined to the canonical root.
The implicit `bracketsmith.json` must be a regular file, not a symbolic link
or special file; valid regular legacy configurations retain their size contract.
Explicit legacy CLI paths, direct facade calls and setInclude are trusted
operator selections, not a sandbox. The explicit API, Full, custom extensions,
incremental selection and cache keep stricter path and identity checks.
Imports are declarative; project PHP configuration is not executed.
Only explicitly selected trusted extension bundles are loaded.

The Full engine runs isolated stages with bounded resources, but neither it
nor PHP is a security sandbox. Use an isolated least-privilege environment for
untrusted projects. Do not share account-local cache proofs or restore them
from untrusted artifacts. Review requested diffs before publishing logs.
Source writes are atomic per file where supported; a hostile OS, concurrent
adversarial file changes, global transactions, ACL/xattr preservation and
absolute process-tree memory limits are not guaranteed.

Compatibility planning and its aggregate gate use the pull request's base
revision, not its candidate checkout. Matrix runner selection is restricted to
literal GitHub-hosted labels. Repository administrators must also keep privileged
or self-hosted runners inaccessible to untrusted pull-request workflows;
repository-controlled workflow files alone cannot enforce that infrastructure
boundary.

See [architecture](docs/architecture.md), [public contracts](docs/contracts.md)
and [incremental formatting](docs/incremental-formatting.md).
