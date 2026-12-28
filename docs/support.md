# Support and maintenance

BracketSmith 1.0.0 adopts [Semantic Versioning 2.0.0](https://semver.org/).
A patch release corrects defects compatibly; a minor release may add
backward-compatible features and documented deprecations. A major release
is required for incompatible changes to valid public behavior, defaults or
schemas. Deprecations identify a replacement and migration path and are
not removed before a subsequent major release. A localized correction to
incorrect formatting may be a patch when the documented contract remains
intact; publish regression evidence and a release note. Security corrections
that require a contract change need explicit compatibility review, not a
silent exception. No maintenance duration or response SLA is promised.

## Runtime compatibility

| PHP runtime | Core | Full | PHP upstream security support until |
| --- | --- | --- | --- |
| 7.4 | Supported | Supported | End of life |
| 8.0 | Unsupported | Unsupported | End of life |
| 8.1 | Supported | Supported | End of life |
| 8.2 | Supported | Supported | 2026-12-31 |
| 8.3 | Supported | Supported | 2027-12-31 |
| 8.4 | Supported | Supported | 2028-12-31 |
| 8.5 | Supported | Supported | 2029-12-31 |
| 8.6 | Supported | Experimental | 2030-12-31 |

Upstream dates checked on 2026-12-27 against
[PHP supported versions](https://www.php.net/supported-versions.php) and
[unsupported branches](https://www.php.net/eol.php). For production, use
a currently maintained PHP release and current security patch. Runtime
compatibility is not a promise of security fixes for PHP or dependencies.
The Composer constraint is unchanged; future PHP versions are not
automatically homologated. PHP 8.0 remains a possible formatting target,
not a runtime. Linux and Windows are tested; other OS/filesystem combinations
are not guaranteed. Laravel 12/PHP 8.2 and Laravel 13/PHP 8.4 resolution is
tested, but Laravel is not a runtime dependency.

Core does not require an engine. Full requires the separately installed
php-cs-fixer/shim 3.95.33 in the same local or global Composer installation.
An absent or incompatible engine fails explicitly; no automatic download
or fallback to PATH. Experimental Full PHP 8.6 is not supported until
upstream compatibility is independently verified.

See [public contracts](contracts.md), [security](../SECURITY.md) and
[migration](migration-1.0.md).
