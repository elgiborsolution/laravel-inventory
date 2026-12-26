# Supported Versions and CI Matrix

The package declares the following target CI matrix. A configured row is not proof
of a successful run; retain actual CI results before claiming release compatibility.
Core and all nine bundled modules require PHP `^8.3` (since 4.4.0). PHP 8.2 and earlier are
not supported (Composer keeps PHP 8.2 hosts on 4.3.x). Core requires Illuminate `^12.0|^13.0`, so Laravel 11 and
earlier, and Laravel 14 or later, are outside the supported range. All bundled
modules inherit this restriction through Core. Framework and dependency
requirements may impose a higher PHP minimum.

| Laravel | PHP | Orchestra Testbench | Pest | Larastan |
|---|---|---|---|---|
| 12 | 8.3, 8.4 | 10.x | 3.x | 3.x |
| 13 | 8.3, 8.4 | 11.x | 4.x | 3.x |

SQLite is used for the fast package suite. The full suite, including the
multi-process concurrency tests, also runs on MySQL 8.4 and PostgreSQL 16 in CI.

### Development tools and CI audits

Testbench 10/11 covers Laravel 12/13 respectively. Pest 3/4 is used according
to the matrix above. Laravel 11 was dropped in 3.0.0 (every 11.x release carries
security advisories). The coding-standard job uses PHP 8.3 to match the minimum
supported runtime. All matrix rows run `composer audit` with strict blocking.
Consumers do not inherit CI-only framework selections.

See [Composer audit ignore scoping](https://getcomposer.org/doc/06-config.md#ignore)
for the `apply: block` behavior and legacy configuration support.

Package compatibility fixes do not provide upstream Laravel security fixes.
New framework majors are added only after their matrix row is green. Unsupported
rows must be removed from both Composer constraints and this document together.
