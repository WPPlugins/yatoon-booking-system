# Running the included regression tests

These tests use the standard WordPress PHPUnit test library. The ZIP contains
the plugin tests and configuration, but not WordPress core, a database server,
or PHPUnit itself.

1. Prepare the WordPress plugin test library and PHPUnit as described by the
   WordPress developer handbook.
2. Set `WP_TESTS_DIR` to the library directory.
3. From the plugin root, run `phpunit -c phpunit.xml.dist`.

The release checklist in `docs/release-regression-checklist.md` contains the
required integration scenarios that need a disposable WordPress site and
provider sandboxes in addition to these focused unit tests.
