# Checking in the browser

Vale has a build that runs in the browser. With it, findings show while the
author types, without a request to the server for every check. This page
covers installing that build, the configuration the module gives it, and the
library that editor plugins use.

## The browser build

From Vale 3.26.0, `vale:install` also installs Vale's browser build, at the
binary's version. That is Vale compiled to WebAssembly: `vale.wasm` and the
`wasm_exec.js` that loads it. They go in `libraries/vale` under your web
root, where the site finds them with no setting. They are checked against
the release's checksums file. `--wasm-dir` puts them somewhere
else, `--wasm-sha256` checks them against a hash you trust, and
`--no-wasm` installs the binary only. Older Vale versions have no browser
build, so only the binary is installed. Deploy `libraries/vale` with your
site, as you do the binary.

If you supply `vale.wasm` and `wasm_exec.js` yourself, put them in a
directory under the web root and name it in `settings.php`:

```php
$settings['vale_wasm'] = 'libraries/vale-wasm';
```

The setting is a path from the web root, an absolute path under it, or a
stream URI such as `public://vale`. Use the files from one release archive,
`vale_<version>_wasm.tar.gz`. The status report reads the version from
`vale.wasm` itself, so no other file is needed.

The styles reach the browser as a zip, so PHP needs its zip extension.
Without it, text is checked on the server only, and the status report says
so.

Browsers load both files with `?v=` and the version on the URL, so a new
version gets new URLs. Let your web server cache them for a long time, and
serve `vale.wasm` as `application/wasm`, compressed: it is between 33 and 41 MB, depending on the
Vale version, and 8 to 10 MB with gzip. Drupal's `.htaccess` caches files for two weeks. On nginx,
add `wasm` to the extensions your static file rule caches.

## Configuration for browsers

The browser build reads nothing from the server by itself, so the module
serves it the site's configuration. Each route needs the **Use the Vale
check endpoint** permission.

| Route | What it gives |
| --- | --- |
| `/vale/config/{langcode}` | The `.vale.ini` for that language, with `StylesPath = /styles` and `Lang` set as for the CLI |
| `/vale/styles` | The styles as a zip, as Vale packages them |
| `/vale/models/{langcode}` | That language's model and spelling dictionary as a zip |

A zip holds what `StylesPath` holds, at its top, so it loads at `/styles`
in the browser build's filesystem. The styles zip leaves out
`config/grammars`, which Vale uses only for source code, and the models and
dictionaries of languages other than English, which come by language. Hidden
files, and links that point out of `StylesPath`, are never served. Nothing
else on the server is served, and the paths stay in `settings.php`.

Each zip is cached until the styles change. Browsers get an `ETag`, so they
download it again only when it changes. A zip asked for with the styles'
fingerprint, as `?v=` on its URL, is kept by the browser without asking
again, because changed styles have another fingerprint. The module's own
pages ask for the zips that way.

The status report and the field's **Prose checks** settings link to the
styles zip. The [Vale browser extension](https://github.com/vale-cli/vale-web)
imports it as a package, with **Upload archive**, so an editor can check
their writing against the site's styles on any site. For its
configuration, paste in what `/vale/config/<langcode>` gives for one of the
site's languages, such as `/vale/config/en`, as it is.

## The `vale/browser` library

The `vale/browser` library checks text in the browser, with Vale's browser
build, so an editor plugin can check as the author types. It loads
`vale.wasm` in a Web Worker the first time it is used, with the
configuration, styles and models the module serves for browsers. Each value
is checked in its own language, with the same name, extension and field
settings that a save uses, so it gets the alerts a save would give.

The styles download while the browser build loads. A language's
configuration and model are asked for together, the first time a value in
that language is checked, and a language with no model is not asked for
one. The browser keeps the styles and each model until the styles change.

Until the browser build has loaded, the library also sends each value to
`POST /vale/check`, and takes whichever answers first.

The library checks a value with `POST /vale/check` alone, in the value's
language, when:

- the browser build is missing;
- the browser build fails to load;
- the worker dies, or does not answer within 30 seconds;
- the browser build fails to check that value, such as when a style or a
  language's configuration fails to download.

After any of the first three, the library sends every later value on the
page to the server. After the last, it tries the browser build again with
the next value, and downloads again what failed.

An editor plugin attaches the library and a field's settings to its
element, then lints a value:

```php
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\vale\ValeBrowser;

$element['#attached'] = BubbleableMetadata::mergeAttachments(
  $element['#attached'] ?? [],
  \Drupal::service(ValeBrowser::class)->attachments($field),
);
```

```js
const { checked, alerts } = await Drupal.vale.lint({
  entityType: 'node',
  bundle: 'page',
  field: 'body',
  format: 'basic_html',
  langcode: 'fr',
  text: '<p>Some text.</p>',
});
```

`id` adds the entity's UUID to each alert, and `delta` gives the value's
delta. `entityId` is the entity's own ID, which lets the server check know
the entity. Pass it for an entity that exists. Without it, the server asks
whether the user may create that kind of content, and refuses a user who
may only edit. The alerts have the
shape of `meta.vale` in JSON:API. The user needs the **Use the Vale check
endpoint** permission.

`Drupal.vale.lint()` rejects when:

- the field is not attached with `ValeBrowser::attachments()`, or Vale does
  not check it;
- the value goes to `POST /vale/check` and that fails, such as with a 403
  when the user may not check text for that field or entity, a 429 when
  they have sent too many checks, or a 503 when Vale is busy.

The error's message gives the HTTP status, such as `Vale check: HTTP 429`.
Catch it, and try again later for a 429 or a 503.

### Outside Drupal

A page that is not served by Drupal, such as a decoupled frontend, can load
the same files with its own `drupalSettings.vale`. Its server checks need
the user signed in another way, such as with an OAuth bearer token.

`Drupal.vale.request(url, init)` sends the library's requests to the site:
the CSRF token and each `POST /vale/check`. It is `fetch()`. Replace it,
before or after the library loads, to sign each request in:

```js
Drupal.vale = Drupal.vale || {};
Drupal.vale.request = (url, init) =>
  fetch(url, {
    ...init,
    credentials: 'omit',
    headers: { ...init.headers, Authorization: `Bearer ${accessToken}` },
  });
```

Leave `token` out of `drupalSettings.vale.browser`. The library then asks
for no CSRF token and sends none, as Drupal only checks one for a request
with a session. The site must accept the token on `/vale/check`, such as
with Simple OAuth, and allow the page's origin with CORS.

The save is still the authority. The server checks every save with the
CLI, so text that skips the browser check cannot publish an error. When
Vale cannot run on the server, the save goes through with a notice, unless
`fail_closed` is on. See [site settings](settings.md).

In the browser, Vale reads a value as `input./<name>.<extension>`. The
library puts `input./` in front of each `.vale.ini` section that is a
pattern for file names, so a section such as `[node.page.*]`,
`[docs_callout.md]` or `[*.field_summary.*]` matches the fields it matches
on the server. The `[*]` section stays as it is.
