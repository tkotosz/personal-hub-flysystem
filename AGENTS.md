# tkotosz/personal-hub-flysystem

A Flysystem 3 adapter over personal-hub's files service (`src/FilesServiceAdapter.php`,
namespace `Tkotosz\PersonalHubFlysystem\`): the files service's internal HTTP API as personal-hub's
`contract/files.md` describes it, with the calling service's `SERVICE_TOKEN`, streamed both
ways. Every file is private (no public visibility). At run time: `league/flysystem`,
`symfony/http-client`, `thecodingmachine/safe` (PHP functions that fail by returning `false`
are called as their `Safe\` version; PHPStan reports one that isn't).

- The tests run Flysystem's own adapter test suite (`tests/FilesServiceAdapterTest.php`:
  each test it runs is listed with `#[Test]`, because the suite's `@test` doc comments are not
  read by PHPUnit 13; the ones left out are listed with the reason) against a stand-in for the
  files service, `tests/Fake/files-service.php`, run by PHP's built-in server on the first
  free port from 58200 (`tests/Fake/FakeFilesService.php`). When the contract changes, change
  the stand-in with the adapter.

- Install: `composer install` (`composer.lock` is not committed: CI resolves the dependencies
  fresh, highest and lowest).
- Tests: `vendor/bin/phpunit`. `tests/ReadmeTest.php` runs the README's example: its comments on
  their own lines are what it must print.
- Static analysis: `vendor/bin/phpstan analyse` (level max, `src/` and `tests/`; with the
  deprecation rules, the PHPUnit extension and the strict rules, `?:` allowed).
- Code style: `vendor/bin/phpcs` (PSR-12, and classes imported with `use`, root-namespace ones too),
  `vendor/bin/phpcbf` fixes what it reports.
- Mutation testing: `infection` with pcov or Xdebug (CI: PHP 8.4 with pcov); at least the share
  of covered mutants set in `infection.json5` must be caught. In CI a pull request mutates only
  the lines it changes (`--git-diff-lines --git-diff-base=origin/main
  --ignore-msi-with-no-mutations`, the same locally on a branch); it never mutates all of
  `src/`. Without pcov locally, after
  `composer install`, in a container working on a copy (nothing written back):

  ```sh
  docker run --rm -v "$PWD":/src:ro php:8.4-cli sh -c '
    pecl install pcov >/dev/null 2>&1 && docker-php-ext-enable pcov
    curl -fsSL -o /usr/local/bin/infection https://github.com/infection/infection/releases/latest/download/infection.phar
    chmod +x /usr/local/bin/infection && cp -r /src /work && cd /work
    infection --threads=max --no-progress --show-mutations'
  ```
- CI (`.github/workflows/ci.yml`): its job names are the required checks of the "CI must pass"
  ruleset; renaming a job or changing the matrix means updating the ruleset.
