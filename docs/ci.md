# Compatibility and release checks

Pull requests and manual dispatches run the full 45-job compatibility
matrix (43 mandatory, two experimental Full PHP 8.6 jobs). The aggregate
**Compatibility gate** requires every mandatory group to succeed and
experimental jobs to execute; their existing non-blocking treatment is
retained. **Validate commit messages** remains required independently.
Only obsolete runs of the same PR and workflow can be cancelled.

The reduced CI policy is staged. Until the maintainer verifies required
checks on main (including the aggregate gate, Conventional Commits and
the up-to-date requirement), leave the repository variable
`BRACKETSMITH_REDUCED_CI` unset. Once that protection is active and tested,
set the variable to `true`: pushes to main run nine smoke matrix jobs
and tags run four. Manual dispatch always runs the full matrix. The
plan and gate jobs and tag identity proof are additional to matrix counts.

Before tagging, require the successful post-merge workflow runs and, for
the first stable release, a full dispatch on the exact merge commit. Use a
lightweight tag. The tag workflow verifies the tag's identity, main
ancestry and successful main push checks for the same commit. Publish
the release manually after tag CI; verify Packagist independently.

Actions use full commit SHAs matching the versions verified by the 0.9.2 CI.
Consumer installations and development dependencies are audited. Review any
unexpected experimental failure; only the known upstream restriction is
non-blocking. For 1.0.0, confirm every mandatory pre-merge criterion and the
independent security review before tagging. Do not automate release creation.
