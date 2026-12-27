# llms.txt for Bolt CMS

Serves a dynamic [`/llms.txt`](https://llmstxt.org) from a Bolt 6 site, rendered from your own Twig template on every
request, so it always matches the content. You write the template; the extension takes care of the rest:

- the `/llms.txt` route, rendered in a locale of your choice (records, `__()` / `|trans` and dates)
- a `text/plain; charset=UTF-8` response that proxies and browsers may cache (`public`, `max_age` from the config),
  with an ETag, so clients get a `304 Not Modified` while nothing has changed
- a server-side cache of the rendered file, dropped as soon as content changes, so most requests neither render the
  template nor query the database
- no firewall entry needed: Symfony normally makes every frontend response of Bolt `private`, the extension opts out
  for `/llms.txt`. It stays `private` for logged-in users and whenever a cookie is set
- Twig filters that turn CMS field HTML into single-line Markdown text: `html_to_text`, `markdown_label`,
  `markdown_url`
- blank-line cleanup, so `{% if %}` blocks in the template don't leave gaps
- a generic default template until your theme has its own: site name, payoff and up to 50 records of every ContentType
  with pages (no singletons, no `viewless` types), with an excerpt from a field that pages usually show
- `llms_records()`, which loads many records with a handful of queries, and a long list in parts if you like

## Requirements

- Bolt CMS `^6.0`, PHP `>=8.2` with the `dom` and `libxml` extensions

## Installation

```bash
composer require tomvondracek/bolt-llms-txt
bin/console extensions:configure --with-config
bin/console cache:clear
```

`extensions:configure` copies the route and the `@llms-txt` Twig namespace into the project
(`config/routes/extension_bolt-llms-txt.yaml`, `config/packages/extension_bolt-llms-txt.yaml`), and `--with-config`
the configuration to `config/extensions/tomvondracek-llmstxt.yaml`. The extension's services need no configuration:
Bolt registers them as they are.

Set the address of your site, with its scheme, in `config/bolt/config.yaml`, and the hosts Symfony may answer to in
`config/packages/framework.yaml`:

```yaml
canonical: https://example.com
```

```yaml
framework:
    trusted_hosts: ['^(www\.)?example\.com$']
```

Anyone can send a made-up `Host` header, also the right host with a made-up port, which `trusted_hosts` doesn't look at.
Each address (scheme, host, port and base URL) gets a copy of its own, so a made-up host or port never changes what
others get. The canonical address has a place that no other one can take. All others share eight places for each
file, and a ninth takes the place of the oldest, so they don't fill the disk either.

Without `canonical` the extension logs a warning, and this remains possible:

- The links in an answer have the host and port of its request. A cache in front of the site must therefore tell hosts
  and ports apart, or it could pass on a file with made-up links.
- Your own address is one of those that share the eight places. Someone who keeps sending made-up ones can push its copy
  out again and again. The next visitor gets the right file, but it has to be rendered first.

With or without it, a request for an address that has no copy yet costs a rendering, like any page of Bolt.

Remove a static `public/llms.txt` if there is one: Apache and nginx serve existing files before Symfony gets the
request.

## Writing the template

Create `llms.txt.twig` in your theme (or point `template` in the config at another file). The extension looks it up in
the theme (and its `template_directory`) first and renders it with the usual Bolt Twig environment (`setcontent`,
`config`, `__()`, `|link`, …) plus:

| Variable | Value |
|---|---|
| `today` | Today's date (`Y-m-d`) in the site's timezone (`general/timezone`); printing it changes the ETag daily |
| `now` | The same moment as a `DateTimeImmutable` |
| `baseUrl` | Scheme, host and base path, e.g. `https://example.com` |
| `homepageUrl` | The homepage in the file's language, e.g. `https://example.com/en/` |
| `locale` | The locale the file is rendered in |
| `defaultLocale` | The site's default locale. A ContentType without `locales` exists only in this one |

A minimal template:

```twig
{#- Autoescaping must be off for a text file: pass every CMS value through the filters instead. -#}
{%- autoescape false -%}
{%- set pages = llms_records('pages', 1000, in_parts: true) -%}
# {{ config.get('general/sitename')|html_to_text }}

> {{ config.get('general/payoff')|html_to_text }}

This file is generated from the website's content management system.

## Pages

{% for page in pages %}
- [{{ page.title|markdown_label }}]({{ page|link(true) }}): {{ page.teaser|html_to_text(200) }}
{% endfor %}
{% endautoescape %}
```

Symfony's default `autoescape: name` strategy already switches escaping off for `.txt.twig` files; the tag keeps it
off when a project sets `twig.autoescape: html`, which would turn `&` into `&amp;`.

The [llms.txt format](https://llmstxt.org) in short: an H1, an optional `>` summary, free Markdown **without
headings**, then H2 sections that contain only `- [name](url): notes` lists. An `## Optional` section holds links that
can be skipped.

The file is cached for everyone, so it must not depend on who is viewing it: don't use `app.user`,
`is_granted()` or edit links. (A logged-in user's copy is never stored by shared caches, but browsers and the
ETag still treat it like everyone else's.)

### Many records

`llms_records('pages', 1000)` gives the published records of a ContentType in its own order, like
`{% setcontent pages = 'pages' limit 1000 page 1 %}`, but loads their fields along with them. With `setcontent`, Bolt
runs about four queries for every record that is printed: 4,000 for a list of 1,000. Sets and collections still cost a
query each.

All records of such a list are in memory at the same time: 1,000 pages with ten fields in two languages take about
150 MB, more than PHP's default `memory_limit` of 128 MB. The file is then an error on every request, because nothing
could be stored. For a long list, load it in parts:

```twig
{% for page in llms_records('pages', 5000, in_parts: true) %}
```

This loads 100 records with two queries, prints them, and lets them go before the next 100. The same 1,000 pages take
about 40 MB, and 5,000 not much more. It is made for one `for` loop that prints its records. Don't use it when you

- keep the records and look for them in another list (`page in others`): a record that comes again is another object
- need `loop.length`, `loop.last` or `loop.revindex`, which a list in parts doesn't have
- sort, filter or count the list with a filter: that loads the records all the same

### Filters

| Filter | Does |
|---|---|
| `html_to_text` | Any field value (rich text, plain text, Twig markup) as one line of plain text. Paragraphs and list items are separated with punctuation instead of running together, entities are decoded once, invisible content (`<script>`, `<style>`, `<svg>`, form controls, media fallbacks, a full document's `<title>`) is dropped, image `alt` texts kept, and links stay Markdown links with absolute URLs (site-relative ones on the canonical host). `html_to_text(200)` shortens the text to 200 characters at a word boundary, ending with `…`, and stops reading a long field once it has enough; links then keep only their text, so no link is cut in half. |
| `markdown_label` | The text only (links too keep only their text), safe as the `[label]` of a Markdown link (`[` `]` become `(` `)`). Give it the raw field, not text that already went through `html_to_text`. |
| `markdown_url` | A URL field as an absolute URL for the `(url)` of a Markdown link (`www.example.com` → `https://www.example.com`, `info@example.com` → `mailto:info@example.com`, `/page` → `https://site/page`), or `''` when it is not a link a reader can follow (`javascript:`, `#anchor`, `page.html`). |

### Tips

- Use `llms_records()` for long lists, with `in_parts: true` from a few hundred records on. Add `page 1` to every `setcontent`, so `?page=` in the URL can't pick another page of a listing.
- Order everything deterministically (no `|shuffle`) and leave out `today`/`now`: an unchanged site then gives the
  same body and ETag, so revalidating clients get a 304.
- `baseUrl` is the address `|link(true)` writes, so with `general/canonical` set both use the canonical host; so do
  site-relative links in rich text.
- Don't print Bolt's `menu()` or `menu_array()`: their links have no host, and Bolt stores them for all requests, also
  those of a visit to `/index.php/`. `|link(true)` is always made anew for this file.
- For an excerpt, take one field (`record.teaser|html_to_text(200)`) rather than joining all of them: the filter stops
  reading once it has enough text, but only within the field it is given.
- Records are loaded in the configured `locale`. Fields without a value in that locale fall back to the default
  locale when `localization/fallback_when_missing` is on in `config/bolt/config.yaml`.

## Configuration

`config/extensions/tomvondracek-llmstxt.yaml`:

```yaml
enabled: true            # false = /llms.txt returns 404
template: llms.txt.twig  # theme template; while it doesn't exist, the shipped generic one is used
locale: ~                # one of the site's locales (app_locales), e.g. en; empty = the default locale
max_age: 3600            # seconds browsers, proxies and the server cache may keep the file; 0 = render every time
```

A `tomvondracek-llmstxt_local.yaml` next to it overrides single values, as for other Bolt extensions.

A template you name explicitly (anything other than the default `llms.txt.twig`) must exist; a typo is an error, not a
silent fallback. The same goes for the config itself: an unknown key or a value of the wrong type (`max_age: 1h`) is
an error that names the problem, an empty value means the default.

### Caching

The rendered file is kept for `max_age` seconds, but not past midnight, because `today` can be in it, nor past the
next scheduled publication. Its response says how much of that time is left, so nobody sees a file older than
`max_age`. Separate copies are kept per template, locale and address of the site (see [Installation](#installation)
for made-up ones). They live in the same cache as Bolt's own (its parsed config, menus): Symfony's `cache.app` pool,
by default files under `var/cache/<env>/pools/app/`, tagged `llms_txt`.

- Saving, deleting or changing the status of content (records, field values and translations, taxonomies, relations,
  media) drops it at once, whether in the editor, with bulk actions or through the API.
- Bolt publishes and depublishes on schedule with a plain SQL update, without events. A copy therefore ends when the
  next scheduled change is due, on the server and in browsers and proxies.
- In maintenance mode the file answers with 503, like the pages.
- Logged-in users and debug mode (`APP_DEBUG=1`) always get a fresh rendering, so editors see their changes and template
  edits show up immediately.
- "Clear the cache" in Bolt's backend, `bin/console cache:clear` and Bolt's own reaction to edited config files
  (`config/bolt/*.yaml`) delete it along with the rest of `var/cache`.
- Symfony's filesystem cache deletes expired files only with `bin/console cache:pool:prune`; a daily cron job is a good
  place for it.
- To drop only the llms.txt copies: `bin/console cache:pool:invalidate-tags llms_txt`.
- If the project keeps `cache.app` in Redis, APCu or Memcached (`framework.cache.app`), `cache:clear` doesn't empty it,
  just as it leaves Bolt's caches there; use `bin/console cache:pool:clear cache.app` or the command above.

The template must therefore not depend on anything else in the request, such as query parameters, and printing `now`
shows the time of the rendering, not of the request.

### More files, e.g. /llms-full.txt

The controller reads `template`, `locale` and `max_age` from the route's `defaults` too, so a project route can serve
more files. Add it to `config/routes.yaml`, above Bolt's frontend routes:

```yaml
llms_full_txt:
  path: /llms-full.txt
  methods: [GET, HEAD]
  controller: Tomvondracek\LlmsTxt\Controller\LlmsTxtController
  defaults:
    template: llms-full.txt.twig
```

## Development

```bash
composer install

vendor/bin/phpunit
vendor/bin/ecs check src tests
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/rector process --dry-run
```

To try it in a Bolt project from a local checkout:

```bash
composer config repositories.llms-txt '{"type":"path","url":"../bolt-llms-txt"}'
composer require tomvondracek/bolt-llms-txt:@dev
bin/console extensions:configure --with-config
```

### Layout

| Path | What |
|---|---|
| `src/Controller/LlmsTxtController.php` | `/llms.txt` route: config and route defaults, locale, rendering |
| `src/LlmsTxtResponse.php` | Normalized body, `text/plain`, public caching, ETag, 304 |
| `src/EventSubscriber/LlmsTxtResponseSubscriber.php` | Makes the response `private` when a cookie is set; removes Symfony's internal cache header |
| `src/LlmsTxtConfig.php`, `src/LlmsTxtConfigLoader.php` | Typed config with defaults, loaded like Bolt's `ConfigTrait` |
| `src/LlmsTxtCache.php`, `src/EventListener/ContentChangeListener.php` | Server-side cache of the rendered file; dropped on content changes |
| `src/SiteUrl.php` | The site's canonical homepage URL, for `baseUrl` and site-relative links |
| `src/Twig/RecordsExtension.php`, `src/Content/RecordsScope.php` | `llms_records()`: Bolt's own query with the fields joined |
| `src/Content/RecordsInParts.php` | A long list that is loaded 100 records at a time |
| `src/Twig/HtmlToTextExtension.php`, `src/Twig/PlainTextBuffer.php` | `html_to_text`, `markdown_label`, `markdown_url`, in linear time |
| `templates/llms.txt.twig` | Generic default template (`@llms-txt/llms.txt.twig`) |

## License

MIT
