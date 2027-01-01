# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.1] - 2027-01-01

### Development

- Temporarily ignored the two `api-platform/core` advisories (`PKSA-y368-ctxy-f5hd`,
  `PKSA-18x2-3py2-6t3d`) already fixed in 4.3.24 (`api-platform/core#9107`) while their metadata
  still lists `<4.4.13`.
- Development dependencies updated: Bolt Core 6.1.11, PHPUnit 12.5.52, ECS 13.4.2 and Rector 2.9.8.

## [1.3.0] - 2026-12-27

### Upgrading

- Does your template loop over a long list with `llms_records()`? Add `in_parts: true`, as the README
  now does: `llms_records('pages', 1000, in_parts: true)`. Without it nothing changes, and all records
  are in memory at the same time. 1,000 pages with ten fields in two languages take about 150 MB, more
  than PHP's default limit.

### Security

- Made-up ports in the Host header no longer fill the cache, and neither do other spellings of the
  path to the front controller. There are at most eight copies of a file next to those for the
  canonical address (HTTP and HTTPS).
- A stranger can no longer keep the site's own address out of the cache. Without `canonical`, eight
  made-up hosts could do that until `max_age` was over.
- A visit to an address with `/index.php/` in it no longer decides which links are in the file that
  everyone gets. Bolt stores links for a minute without looking at that (`caching/canonical`), so the
  file is made without its stored links.

### Added

- `llms_records('pages', 5000, in_parts: true)` loads 100 records at a time and lets them go again. It
  is made for one `for` loop that prints its records.

### Changed

- With `canonical` set, the copies for other addresses are stored too, for example for `www` or a
  local copy of the site. Each request to them was rendered before.

## [1.2.1] - 2026-12-26

### Development

- Tested on PHP 8.6 too.
- Development dependencies updated: PHPStan 2.4.1 and ECS 13.3.28.
- The tests ignore deprecations between other packages, e.g. of Bolt on PHP 8.6. Those of the
  extension still fail them.

## [1.2.0] - 2026-12-24

### Upgrading

- Set `canonical` in `config/bolt/config.yaml`, with its scheme, if you have not yet. The extension
  now logs a warning when it is missing.
- The shipped template prints an excerpt only from fields with a name like `teaser`, `intro`,
  `description`, `content` or `body`. If yours are called something else, copy the template into your
  theme and change `publicFields`.

### Security

- A site in maintenance mode answers with 503 for `/llms.txt` too.
- Made-up Host headers no longer fill the cache: with `canonical` only the copy for that host is
  stored, without it at most eight.
- The shipped template no longer publishes the first text field of a record, whatever it is. That
  could be a note for editors.
- Requires Twig 3.32.1 or newer, which fixes four security vulnerabilities. If your site has an older
  Twig, update with `-W`.

### Added

- `llms_records('pages', 1000)` loads records with their fields in a handful of queries instead of
  about four for each record. The shipped template uses it.
- Template variables `homepageUrl` and `defaultLocale`.

### Fixed

- With a second language as `locale`, the shipped template lists only the ContentTypes that exist in
  it, and links the homepage of that language.
- A record saved while the file is being rendered no longer stays missing until `max_age`.
- `max-age` is what is left of the cached copy's time. A visitor could see a file of twice that age.
- Records that Bolt publishes or depublishes on schedule appear and disappear on time, not when
  `max_age` is over.
- The cache is dropped after a change also when `extensions:configure` has not been run.
- Revalidation gives a 304 behind Apache with `mod_deflate`.
- The cache no longer leaves a file behind every day.
- Words no longer run together around `<details>`, `<summary>`, `<header>`, `<main>` and other
  elements that were missing.
- A backslash or a non-breaking space in a URL no longer breaks the link.

### Development

- The shipped template is tested with Bolt's own query and entities on SQLite, and `/llms.txt` with
  requests through Bolt's kernel.
- CI also tests Bolt 6.0 with the lowest supported versions.

## [1.1.7] - 2026-12-20

### Development

- Removed the `config.policy` exception for api-platform/core: the security fixes are now also in
  4.3.23, which bolt/core 6.1 allows, so the development install no longer needs it.
- PHPUnit 12 is allowed next to PHPUnit 11: Composer installs 12 on PHP 8.3 and newer, and 11 on
  PHP 8.2.

## [1.1.6] - 2026-12-20

### Changed

- Requires Twig 3.32 or newer (was 3.30). This rules out the Twig versions with the sandbox and
  autoescaping vulnerabilities fixed in 3.31.0 and 3.31.1. If your site has an older Twig,
  update with `-W` (`composer update tomvondracek/bolt-llms-txt -W`), otherwise Composer keeps the extension at its current
  version.

### Development

- Development dependencies updated: Rector 2.9.7 and ECS 13.3.27.

## [1.1.5] - 2026-12-11

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.4.0,
  phpstan-deprecation-rules 2.0.7, phpstan-phpunit 2.1.11, phpstan-strict-rules 2.1.3,
  Rector 2.9.4, ECS 13.3.25 and extension-installer 1.4.4.
- Composer 2.11 no longer installs bolt/core 6.1.10 for development: the api-platform/core
  versions it allows have security advisories, and the fix (4.4.11) needs Symfony 7.4.
  `config.policy` lets the development install use them until bolt/core allows the fix;
  `composer audit` still reports them. Sites that install the extension are not affected.

## [1.1.4] - 2026-11-23

### Development

- CI checks that every PHP file parses on each supported PHP version, runs
  `composer audit` and actionlint, and cancels the older run when a newer push
  arrives, like the other extensions.
- `SECURITY.md`, and `support` and `funding` in `composer.json`.

## [1.1.3] - 2026-11-22

### Changed

- The Composer package leaves out the tests, CI and tool configuration (`.gitattributes` with
  `export-ignore`).

### Development

- Dependencies updated. The runtime requirements are unchanged; for development, PHPStan 2.3.7,
  phpstan-phpunit 2.1.2, phpstan-strict-rules 2.1.1 and Rector 2.8.5.
- ECS, PHPStan, PHPUnit and Rector use the same configuration as the other extensions.
- GitHub Actions are pinned to commit SHAs.

## [1.1.2] - 2026-11-21

### Changed

- Dependencies updated. The runtime requirements are unchanged; for
  development, PHPUnit 11.5.58 and ECS 13.3.23.
- Dependabot proposes updates to the Composer dependencies and GitHub Actions
  once a month.

## [1.1.1] - 2026-10-30

### Changed

- Requires `twig/twig` `^3.30` (was `^3.29`) and `symfony/polyfill-php84` `^1.43.0`
  (was `^1.38.1`). Projects on older versions get them updated together with
  this extension.
- Development dependencies updated: `bolt/core` `^6.1.10`, PHPStan 2.3.4,
  phpstan-phpunit 2.1.1, phpstan-strict-rules 2.1.0, Rector 2.8.3, ECS 13.3.12
  and PHPUnit 11.5.57.

## [1.1.0] - 2026-10-06

### Added

- Server-side cache of the rendered file in Bolt's cache (`cache.app`, tag
  `llms_txt`), for `max_age` seconds per template, locale, host and date. It is
  dropped as soon as records, field values or translations, taxonomies,
  relations or media change: in the editor, with bulk actions or through the
  API. Logged-in users and debug mode always get a fresh rendering.
- `markdown_url` turns e-mail addresses into `mailto:` links and accepts
  internationalised domains and ports.
- `X-Content-Type-Options: nosniff` on the response.
- Error messages for unknown config keys, config values of the wrong type and
  an invalid `general/timezone`.

### Changed

- The controller extends Bolt's `ExtensionController` and gets every dependency
  as a service, without project binds or `#[Autowire]`. It is `final` and no
  longer extends `TwigAwareController`, so Bolt's theme asset packages are not
  set up for the rendering.
- The config and route defaults are validated strictly: values that used to be
  read leniently (`enabled: 'no'`, `max_age: 1h`) and unknown keys are errors.
  Empty values still mean the default.
- `max_age` also sets how long the server keeps the rendered file; `0` renders
  on every request.
- `html_to_text` runs in linear time (8,000 paragraphs: 9.6 s → 0.05 s) and,
  with a maximum length, stops reading once it has enough text.
- The shipped template takes a record's excerpt from its first text field with
  content, in the ContentType's field order, instead of joining all of them.

### Fixed

- Bolt's widgets could inject HTML into the text: the controller is no longer in
  Bolt's frontend zone.
- Site-relative links in rich text used the request's host instead of the
  canonical one.
- `markdown_label` kept links inside the label, and a trailing backslash broke
  the Markdown link.
- `markdown_url` turned file names and numbers (`page.html`, `3.14`) into web
  links, and `<` and `>` in URLs were not encoded.
- `html_to_text` printed the content of `<svg>`, form controls, media fallbacks
  and a full document's `<title>`, dropped text after a literal `</body>`, could
  garble text with a `<meta charset>` in the field, and returned nothing for
  very deeply nested HTML.
- `html_to_text(0)` returned `…` instead of an empty string.
- Site locales with spaces (`app_locales: "cs| en"`) did not match.
- The shipped template printed today's date, so the ETag changed every day.
- The shipped template wrote `&amp;` in projects with `twig.autoescape: html`.

## [1.0.0] - 2026-10-05

### Added

- `/llms.txt` route rendering a Twig template of the theme (`template`, default
  `llms.txt.twig`), with a generic template shipped as a fallback.
- `text/plain; charset=UTF-8` response, `public` for `max_age` seconds, with an
  xxh128 ETag and `304 Not Modified`. Works without a firewall entry: the
  response opts out of Symfony's automatic `private` for requests with a session,
  and stays `private` for logged-in users and whenever a cookie is set.
- Rendering in a configurable `locale` (request, translator and Intl), checked
  against the site's locales.
- `html_to_text` (optionally shortened to a maximum length), `markdown_label`
  and `markdown_url` Twig filters.
- `today`, `now`, `baseUrl` (canonical host) and `locale` template variables.
- Route `defaults` (`template`, `locale`, `max_age`) for serving more files,
  e.g. `/llms-full.txt`, from the same controller.
- `enabled` switch.

[Unreleased]: https://github.com/Vondry/bolt-llms-txt/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/Vondry/bolt-llms-txt/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/Vondry/bolt-llms-txt/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/Vondry/bolt-llms-txt/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.7...v1.2.0
[1.1.7]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.6...v1.1.7
[1.1.6]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.5...v1.1.6
[1.1.5]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.4...v1.1.5
[1.1.4]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.3...v1.1.4
[1.1.3]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.2...v1.1.3
[1.1.2]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.1...v1.1.2
[1.1.1]: https://github.com/Vondry/bolt-llms-txt/compare/v1.1.0...v1.1.1
[1.1.0]: https://github.com/Vondry/bolt-llms-txt/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/Vondry/bolt-llms-txt/releases/tag/v1.0.0
