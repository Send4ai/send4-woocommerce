# Contributing

Bug reports and fixes are welcome. The [README](README.md) says what the plugin does, how it is
laid out and how to run it locally; this file is how the repository works.

- **A bug or an idea:** [open an issue](https://github.com/Send4ai/send4-woocommerce/issues/new/choose).
- **A security problem:** see [SECURITY.md](SECURITY.md). Please do not open a public issue.

## Pull requests

`main` only changes through pull requests. Branch from `main`, and say in the pull request why the
change exists and what a store owner would notice: the maintainers write the changelog entry from
that when the release is cut.

CI runs PHPCS and PHPStan, PHPUnit on the five legs below, builds the distributable zip and runs
WordPress.org's Plugin Check on it. `All checks` sums them up in one status. A pull request that
only touches documentation (Markdown at the root, the issue and pull request templates,
`.wordpress-org/`) skips everything but the zip.

| PHP | WordPress | WooCommerce | Why |
|---|---|---|---|
| 7.4 | 6.5 | 8.2 | the floor the plugin header promises |
| 7.4 | latest | latest | |
| 8.3 | latest | latest | |
| 8.3 | latest, multisite | latest | the installer's network branch |
| 8.5 | latest | latest | the newest PHP hosts offer |

"Latest" is whatever `composer.lock` holds, which Dependabot moves once a month. The lint and the
legs on current versions have a `make` target, so a push should not be the first time they run:

```bash
make lint            # PHPCS (WordPress Coding Standards, PHP 7.4 compatibility) + PHPStan
make test            # PHPUnit against a real WordPress and WooCommerce, backed by the MariaDB container
make test-php74      # the same suite on PHP 7.4, the version the plugin header promises
make test-multisite  # the same suite as a multisite network
```

The floor leg swaps packages before it runs. To reproduce it, make the same swap, run the suite,
and put the lock file back:

```bash
composer require --dev 'roots/wordpress:6.5.*' 'wp-phpunit/wp-phpunit:6.5.*' 'wpackagist-plugin/woocommerce:8.2.*'
make test-php74
git checkout composer.json composer.lock && composer install
```

What the code has to hold to:

- **Nothing runs while a buyer waits.** A status change can happen inside a checkout. The order
  hook reads options and writes one queue row; it never calls Send4 and never loads the order's
  details. Anything slower belongs in the queue worker.
- **Only what Send4 asked for leaves the store**, and the queue holds a reference to an order,
  never a copy of it. The README's three rules are the design; a change that bends one needs to
  say so.
- **PHP 7.4 syntax.** The plugin header promises 7.4, and PHPCompatibility checks it.
- **Native types where they can be proven.** Return values and private properties carry a native
  type when every value they can hold is known. Parameters of anything WordPress, WooCommerce or
  another plugin can call keep their type in the docblock only: a hook hands a callback whatever
  the last plugin returned, and a native type there turns a surprise into a fatal error on
  someone's store. Nothing newer than PHP 7.4 allows: no union types, no `mixed`, no `static`
  return type.
- **WordPress Coding Standards**, with every global prefixed `send4wc_` or `Send4WC_` and every
  string in the `send4-for-woocommerce` text domain. Never `Send4_`: the forms plugin's autoloader
  claims that prefix, and the two plugins run side by side.
- **Orders through WooCommerce's own API.** `wc_get_order()` and the order's getters, never the
  posts or order tables directly, so the plugin works with high-performance order storage and
  without it.
- **The WordPress HTTP API only**, with `sslverify` left `true`. No curl. CI checks both as text.
- **No Composer at runtime.** `Send4WC_Autoloader` maps `Send4WC_Foo_Bar` onto
  `includes/class-send4wc-foo-bar.php`; `vendor/` is development tooling and never ships.
- **New behaviour comes with a test.**
- **If a change alters what leaves the store**, update `== External services ==` in `readme.txt`
  in the same pull request. WordPress.org requires that section to match what the plugin does.
- **`readme.txt` has one line per paragraph and per list item.** WordPress.org draws every line
  break inside a paragraph as a `<br>`, so a readme wrapped like code shows on the listing as
  ragged lines that stop mid-sentence. A test checks it.
- **No API keys, client secrets or real order or buyer data** in code, tests, fixtures or
  screenshots.

Contributions are licensed under GPL v2 or later, like the rest of the plugin.

## Tests

The test and lint targets install `vendor/` on the host first: the tests container bind-mounts
this directory, so dependencies installed inside it would not persist. PHPStan needs more than the
default 128 MB, which is why `make lint` passes `-d memory_limit=1G`; CI does not need the flag
because `setup-php` sets `memory_limit=-1`.

The suite runs against a real WordPress and a real WooCommerce (installed by Composer from
WPackagist into `tests/plugins/`), in a container, against the compose file's MariaDB. Send4 is
the only thing doubled: `tests/Support/HttpRecorder.php` answers the plugin's requests and records
them. PHPStan reads WooCommerce from `php-stubs/woocommerce-stubs` rather than from the plugin
itself, and runs at level 8.

`tests/Unit/` covers what needs no database. `tests/Integration/` runs the order hooks, the
queue and its worker, the installer, uninstall and the admin screen against WordPress.
