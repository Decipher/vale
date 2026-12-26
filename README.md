# Vale

[![Pipeline](https://git.drupalcode.org/project/vale/badges/1.1.x/pipeline.svg)](https://git.drupalcode.org/project/vale/-/pipelines)
[![Test](https://github.com/Decipher/vale/actions/workflows/test.yml/badge.svg?branch=1.1.x)](https://github.com/Decipher/vale/actions/workflows/test.yml?query=branch%3A1.1.x)
[![Coverage](https://codecov.io/gh/Decipher/vale/branch/1.1.x/graph/badge.svg)](https://codecov.io/gh/Decipher/vale/branch/1.1.x)

Checks the prose in text fields against your style guide, with the
[Vale](https://vale.sh) linter.

Vale applies rules for style, tone and terminology. You can write your own, or
use a published style such as Microsoft, Google, write-good or proselint. This
module runs those rules on the text fields you choose, whenever a save
validates the content, as forms, JSON:API and REST do. An alert at error
level stops the save and is marked on the field. In publish-only mode, it
stops only the save that publishes. Warnings and suggestions are shown to the
author, and the content saves.

Authors also see the findings while they type, before they save.

![CKEditor 5 with five findings underlined, and a card that names the rule behind one of them](docs/screenshots/ckeditor-findings.png)

![A save refused: two alerts listed, and the field marked](docs/screenshots/save-refused.png)

For a full description of the module, visit the
[project page](https://www.drupal.org/project/vale).

Submit bug reports and feature suggestions, or track changes in the
[issue queue](https://www.drupal.org/project/issues/vale).

## Table of contents

- Features
- Requirements
- Recommended modules
- Installation
- Configuration
- Usage
- Documentation
- FAQ
- Maintainers

## Features

- Checks content when it is validated on save: forms, JSON:API, REST and
  workspace publishing. Code that saves without validating, such as a
  migration, is not checked.
- Lists every error in a value at once, on the field it came from.
- Shows findings while the author types: marks in CKEditor 5 with the
  **Vale findings** button, and a list under every other text area, text
  field and editor.
- Reads Markdown as Markdown and HTML as HTML, so code is not checked as
  prose.
- Checks each translation in its own language, with Vale 3.27.0 or later.
- Caches results until the text or the styles change.
- Offers Vale as tools to AI agents and MCP clients, through the Tool API,
  with the optional Vale tools submodule.
- Checks the answers of the AI module's models, as a guardrail that rewrites
  or stops them, with the optional Vale AI submodule.

## Requirements

- PHP 8.3 or later
- Drupal 11.4 or later, or Drupal 12. For Drupal 10.3 to 11.3, use
  Vale 1.1.
- Vale 3, on every web server and in the CLI container, with the styles your
  `.vale.ini` uses. Checking languages other than English needs Vale 3.27.0
  or later.

## Recommended modules

None are required. These are supported when they are installed:

- [Content Moderation](https://www.drupal.org/docs/core-modules-and-themes/core-modules/content-moderation-module)
  (core): publish-only mode follows the moderation state.
- [Workspaces](https://www.drupal.org/docs/core-modules-and-themes/core-modules/workspaces-module)
  (core): a workspace's changes can be checked before they are published.
- [Paragraphs](https://www.drupal.org/project/paragraphs): opted-in fields on
  paragraphs are checked, and publishing a page checks its paragraphs.
- [Canvas](https://www.drupal.org/project/canvas) 1.13 or later: the text
  in the components of Canvas pages can be checked. See
  [Canvas pages](docs/canvas.md).
- [Tool API](https://www.drupal.org/project/tool) 1.0.0-beta12 or later:
  the Vale tools submodule offers Vale to AI agents and MCP clients. See
  [Tools for AI agents and MCP clients](docs/tools.md).
- [AI](https://www.drupal.org/project/ai) 1.5 or later: the Vale AI submodule
  checks AI answers as a guardrail. See
  [A guardrail for AI responses](docs/guardrail.md).

## Installation

1. Install the module with Composer, then enable it:

   ```bash
   composer require drupal/vale
   vendor/bin/dr en vale
   ```

   `dr en` comes with Drush 15. With Drush 13 or 14, run `drush en vale`.

2. Install Vale:

   ```bash
   vendor/bin/dr vale:install
   ```

   On a Drupal version without `dr`, run `drush vale:install` instead.

   This downloads the latest Vale release for the machine it runs on, into
   `bin/` beside your web root, and checks it against the SHA-256 the release
   publishes. Add `--vale-version=3.24.0` to pin a version, or `--sha256` to
   check against a hash you trust. It needs an installed site, and works on
   Linux and macOS. Run it in the image or container that will run Vale. In a
   build with no database, download a
   [release](https://github.com/vale-cli/vale/releases) yourself and check its
   checksum.

   From Vale 3.26.0 it also installs Vale's browser build, in `libraries/vale`
   under your web root. See [Checking in the browser](docs/browser.md).

3. Add a `.vale.ini` beside your web root, such as:

   ```ini
   StylesPath = styles
   Packages = Microsoft

   [*]
   BasedOnStyles = Vale, Microsoft
   ```

4. Point the site at both, in `settings.php`:

   ```php
   $settings['vale_binary'] = $app_root . '/../bin/vale';
   $settings['vale_config'] = $app_root . '/../.vale.ini';
   ```

5. Download the styles that `.vale.ini` names:

   ```bash
   vendor/bin/dr vale:sync
   ```

   This runs Vale's sync with the site's configuration, so the styles land
   in its `StylesPath`. With Vale 3.27.0 or later, it also downloads the
   model for each of the site's languages, so `.vale.ini` need not name
   them. Deploy the `styles` directory with your site.

6. Check **Reports > Status report**. The Vale entry shows the version and the
   number of rules in your styles. The Vale browser build entry shows the
   browser build's version, and warns when it differs from the binary's, is
   older than 3.26.0, or is not under the web root. The Vale languages entry
   lists the site's languages, and names those with no model or no spelling
   dictionary.

If you enable the module through a config import, such as `drush deploy`,
Drupal does not install its optional config. Export `views.view.vale_findings`
and `system.action.node_vale_check_prose` with the rest of your
configuration, or the report page and the **Check prose with Vale** bulk
action are missing.

### Hosting

Vale has to be on every web server, and anywhere `dr` or Drush is used.
Most hosts make the code read-only once it is deployed, so keep Vale,
`.vale.ini` and the styles in the codebase, and install them before the
code is deployed. [Hosting](docs/hosting.md) has a build script for
that, with notes for Lagoon, Acquia, Pantheon, Platform.sh and Upsun.

## Configuration

### Fields

In **Manage fields**, edit a field and open **Prose checks**, then select
**Check with Vale**. Any text or plain text field you add can be checked.
Base fields such as the title cannot, and a body's summary is not checked.
Each field can also:

- report only from a minimum level
- set any rule to its own level, or turn it off
- use a profile, a name that `.vale.ini` sections match

Values are linted under the name `<entity_type>.<bundle>.<field>`, with an
extension from the text format, so a `.vale.ini` section can apply to one
field:

```ini
[*.field_summary.*]
Microsoft.Contractions = NO
```

### Languages

From Vale 3.27.0, each value is checked in the language of its translation,
so a French translation gets French sentence splitting and spelling.
`vale:sync` downloads the models Vale has, and the status report names the
languages with no model or no spelling dictionary. See
[Languages](docs/languages.md).

### Canvas pages

A Canvas page keeps its text in the props of its components, not in text
fields. Turn the check on for them on the **Canvas** tab of **Configuration >
Content authoring > Vale**. An error refuses the publish, and Canvas's
review panel links it to its component. See [Canvas pages](docs/canvas.md).

![Canvas refuses to publish a page, and its review panel lists the finding with a link to the component](docs/screenshots/canvas-publish-refused.png)

### Permissions

No role gets these by default, Drupal CMS's content editor included. Grant
them in **People > Permissions**.

| Permission | What it allows |
| --- | --- |
| Use the Vale check endpoint | `POST /vale/check`, which checks text before it is saved, and the configuration and styles the browser build reads |
| View the prose linting report | The report and its CSV export, which quote text from all content, published or not |
| Scan content with Vale | The report's scan and the **Check prose with Vale** bulk action |

### Site settings

Set these at **Configuration > Content authoring > Vale**, at
`/admin/config/content/vale`. The form needs the **Administer Vale**
permission. `settings.php` can set them too, and a value set there wins.

- **Publish only:** drafts save with their errors, and only the save that
  publishes is refused. Off, any save with an error is refused.
- **Fail closed:** a save is refused when Vale cannot check its text. Off,
  the save goes through with a notice.
- **Workspace mode:** whether publishing a workspace stops on errors, lists
  the alerts or skips the check.
- **File extensions:** the extension Vale reads each text format as, such as
  `md` for Markdown.
- **Limits:** the time one Vale run may take, and how many checks a user may
  ask for.

[Site settings](docs/settings.md) lists each key, its default and what it
does.

## Usage

### Command line

The commands run under core's `dr`, such as `vendor/bin/dr vale:lint`. On a
Drupal version without `dr`, run them with Drush 13 or 14 instead, such
as `drush vale:lint`. They take the same arguments and options either way.

`dr vale:lint` checks stored content, such as every page with
`dr vale:lint node:page`, or a workspace's changes with `--workspace`. It
exits with 1 on an error, so a deploy can depend on it. A bundle with no field
checked by Vale is refused, so it never reads as a pass.

![dr vale:lint lists alerts by entity, field and rule, and exits with 1](docs/screenshots/lint.png)

`--format` takes `table`, the default, `json` or `csv`. JSON and CSV give
one full record per alert, and `--fields` picks the fields by name or label,
such as `--fields=entity,rule,message`. `dr vale:check node.page.body "Some
text."` lints text, or standard input, as that field would, with
`--text-format` for its format. `vale:rules` and `vale:status` show what is
loaded, and `vale:sync` downloads the styles again after you change
`.vale.ini`.

### Content report

**Reports > Prose linting** lists the alerts in stored content, with
filters for bundle, level and rule, a link to each item, and a CSV export of
what the filters show. It needs Views.

Fill it with **Check content** on that page, which scans the bundles you pick
in a batch, or with `dr vale:lint --save` from cron or CI. You can also
check selected items with the **Check prose with Vale** bulk action on the
content overview. Saving or deleting content keeps its rows current.

### JSON:API and the check endpoint

A JSON:API write with an error is refused with a 422 that points at the
field, and other alerts are in the response's `meta.vale`.
`POST /vale/check` returns the alerts that saving a text in a field would
give, without saving it. See
[JSON:API and the check endpoint](docs/api.md).

### Tools for AI agents and MCP clients

The Vale tools submodule, `vale_tools`, needs the Tool API. It offers three
tools: `vale_lint_text` checks a text, `vale_lint_field` checks a text as a
save of one field would, and `vale_list_rules` lists the rules. The Tool
API's `tool_ai_connector` gives them to the AI module and AI Agents, and MCP
Server Tool Bridge gives them to MCP clients. A call needs the **Use the Vale
check endpoint** permission, counts against the check endpoint's limits, and
stores nothing. The `vale_ai_assistant` recipe sets up the AI Chatbot
to check and fix text with them. See
[Tools for AI agents and MCP clients](docs/tools.md), which has an example
agent prompt.

### A guardrail for AI responses

The Vale AI submodule, `vale_ai`, needs the AI module. It adds a **Vale**
guardrail, which checks what a model answers with the site's Vale
configuration. When Vale finds an alert at or above a level, it asks a model
to rewrite the answer, or stops it. Put it in a guardrail set for one agent,
one AI Automators field, or every chat request on the site. An answer that Vale cannot check passes, and the site log says why.
See [A guardrail for AI responses](docs/guardrail.md).

### Findings while editing

Authors see findings while they type, in each field Vale checks. In
CKEditor 5, add the **Vale findings** button to the toolbar, and each
finding is underlined in the text. Under text areas, text fields and
editors without the button, a section lists the findings. The author needs
the **Use the Vale check endpoint** permission. The marks are advice: the
save still checks every value on the server. See
[Findings while editing](docs/editing.md).

![A text area with its three findings listed in a table under it](docs/screenshots/field-findings.png)

With Vale's browser build installed, the checks run in the browser. The
server is asked while the build loads, and whenever the build cannot check
a value. See
[Checking in the browser](docs/browser.md).

### Changing findings and adding field types

After Vale lints a value, Vale fires `Drupal\vale\Event\ValueLintedEvent`
with the text, the field, and the findings at every level. A subscriber can
remove, add or change findings. Each save, publish check, report,
`vale:lint`, JSON:API response, check endpoint call and Vale tool gets the
changed findings. The field's settings apply after the subscribers. Vale
caches its own output, not the changed findings. While any module
subscribes, the browser build is not used, and findings while editing come
from the server. After you change a subscriber, scan the content again.

This subscriber drops findings in double quotes and flags "TODO":

```php
namespace Drupal\my_module\EventSubscriber;

use Drupal\vale\Alert;
use Drupal\vale\Event\ValueLintedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class QuotesSubscriber implements EventSubscriberInterface {

  public static function getSubscribedEvents(): array {
    return [ValueLintedEvent::class => 'onValueLinted'];
  }

  public function onValueLinted(ValueLintedEvent $event): void {
    $lines = explode("\n", $event->text);
    // Drops a finding whose own occurrence is in double quotes.
    $alerts = array_filter(
      $event->getAlerts(),
      fn (Alert $alert): bool => $alert->start < 2
        || mb_substr($lines[$alert->line - 1] ?? '', $alert->start - 2, $alert->end - $alert->start + 3) !== '"' . $alert->match . '"',
    );
    foreach ($lines as $index => $line) {
      if (($column = mb_strpos($line, 'TODO')) !== FALSE) {
        $alerts[] = new Alert('MyModule.Todo', Alert::ERROR, 'Finish this first.', $index + 1, $column + 1, $column + 4, 'TODO');
      }
    }
    $event->setAlerts($alerts);
  }

}
```

Register it in `my_module.services.yml` with the `event_subscriber` tag.

Vale checks the `text`, `text_long`, `text_with_summary`, `string` and
`string_long` field types. To check another, give its field type definition
a `vale` key. `properties` lists the item properties that hold text, the
main one first. `format` names the property that holds the text format, or
is `NULL` for plain text:

```php
namespace Drupal\my_module\Hook;

use Drupal\Core\Hook\Attribute\Hook;

class MyNoteHooks {

  #[Hook('field_info_alter')]
  public function fieldInfoAlter(array &$info): void {
    if (isset($info['my_note'])) {
      $info['my_note']['vale'] = ['properties' => ['note'], 'format' => NULL];
    }
  }

}
```

The field then has the **Prose checks** settings, and Vale checks it as it
checks the others. Only the main property is checked for now.

## Documentation

- [Hosting](docs/hosting.md): installing Vale on a host with read-only
  code.
- [Languages](docs/languages.md): checking translations in their own
  language.
- [Canvas pages](docs/canvas.md): checking the text in Canvas components.
- [Site settings](docs/settings.md): every setting and its default.
- [Findings while editing](docs/editing.md): what authors see as they type.
- [Checking in the browser](docs/browser.md): the browser build, its
  configuration and the library for editor plugins.
- [JSON:API and the check endpoint](docs/api.md): responses and requests.
- [Tools for AI agents and MCP clients](docs/tools.md): the Vale tools
  submodule, its tools and an example agent prompt.

The module's help page, at **Help > Vale**, and its help topics cover the
same tasks in the admin UI.

## FAQ

**Q: Why are the paths in `settings.php` and not in the admin UI?**

**A:** Vale's script rules run code, so a ruleset belongs in your codebase.
The module never accepts a binary path or a ruleset through the site.

**Q: Does it detect text written by AI?**

**A:** No. It checks style. Some Vale styles flag phrases that AI tools
overuse, and the module applies them like any other rule.

**Q: What happens if Vale is missing, times out or fails?**

**A:** Content saves, and the author is told it was not checked. When Vale
is missing or its configuration cannot be read, the status report also shows
a warning for the server it ran on. A timeout or a failed run shows only to
the author. `vale:lint` and the workspace `block` mode fail, so an
unchecked deploy does not pass. To refuse the save as well, set
`fail_closed`.

**Q: Does it check Canvas pages?**

**A:** Yes, with Canvas 1.13 or later. The **Canvas** tab of the settings
turns it on, as [Canvas pages](docs/canvas.md) describes. Node fields that
Canvas renders through a content template are checked as fields.

**Q: How fast is a scan of a large site?**

**A:** Starting Vale takes longer than checking a value, so a scan gathers
the values of up to 50 entities and sends them to Vale as files in a private
temporary directory. A run holds up to 50 values or 1 MB of text, in one
language. Publishing an entity checks it and its paragraphs the same way.
Each run keeps the time limit in the settings, and a run that
fails is tried again one value at a time, so each value fails as it would
alone. A value that a `.vale.ini` section names by its whole name, such as
`[node.page.body.html]`, is sent by itself, as Vale matches that section
only against the bare name. A section that starts with `*`, such as
`[*node.page.body.html]`, matches the files too, so its values join a run.
With `IgnoredPaths` set, or a section with a condition, every value is sent
by itself.

**Q: How much does the result cache hold?**

**A:** Results are kept in the `vale` cache bin for a week. On the database
cache backend, cron trims each bin to 5,000 rows, so a large site checks
some text again. Set `$settings['database_cache_max_rows']`, or put the bin
on Redis or Memcache.

## Maintainers

- Stuart Clark - [deciphered](https://www.drupal.org/u/deciphered)
