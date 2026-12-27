# Changelog

This file records the changes in each release of Vale.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.2.0 (unreleased)

### Added

- [#3643006](https://www.drupal.org/project/vale/issues/3643006): The Vale tools
  submodule, `vale_tools`, offers Vale as tools through the Tool API:
  `vale_lint_text` checks a text, `vale_lint_field` checks a text with one
  field's settings, and `vale_list_rules` lists the rules. The Tool API's
  `tool_ai_connector` gives them to the AI module and AI Agents, and MCP
  Server Tool Bridge gives them to MCP clients. A call counts against the
  check endpoint's limits. Only `vale_tools` needs the Tool API,
  1.0.0-beta12 or later.
- [#3645287](https://www.drupal.org/project/vale/issues/3645287): The
  `vale_ai_assistant` recipe adds an AI Agents agent with the Vale tools, and
  an AI Assistant for the AI Chatbot that runs it. It checks text with Vale
  and rewrites it until Vale passes it.
- [#3644991](https://www.drupal.org/project/vale/issues/3644991): The Vale AI
  submodule, `vale_ai`, adds a Vale guardrail to the AI module. It checks a
  model's answer with Vale. When Vale finds an alert at or above a level,
  which starts at warnings, it asks the site's chat model to rewrite the
  answer, or stops it. The site log has an entry for each answer it rewrites
  or stops. An answer that Vale cannot check passes, and the site log says
  why. A streamed answer passes without a check. In an answer that
  is JSON, as AI Automators asks for, it checks and rewrites the values and
  keeps the rest. It leaves alone the answer to a request that offers Vale's
  tools, such as the Vale assistant.
  Only `vale_ai` needs the AI module, 1.5 or later.
- [#3645014](https://www.drupal.org/project/vale/issues/3645014): Other
  modules can change findings and add field types. `ValueLintedEvent` fires
  after a value is linted, and a subscriber can remove, add or change its
  findings, wherever they are shown. A `vale` key on a field type definition,
  set in `hook_field_info_alter()`, makes Vale check that field type. While
  any module subscribes, findings while editing come from the server rather
  than the browser build.

### Changed

- Vale needs Drupal 11.4 or later, or Drupal 12. Sites on Drupal 10, or on
  Drupal 11.3 or earlier, stay on Vale 1.1.
- [#3645015](https://www.drupal.org/project/vale/issues/3645015): A scan, the
  content report, `vale:lint` and the workspace check gather the values of up
  to 50 entities, and publishing an entity gathers it and its components.
  Vale checks them in runs of up to 50 values or 1 MB of text, one language
  to a run, rather than one run per value. With Vale 3.18.0, a
  scan of 1,000 pages, each with a paragraph, took about 3 seconds rather
  than 17 to 21. Each value is still cached
  by itself, a failed run is tried again one value at a time, and a value
  that a `.vale.ini` section names by its whole name still runs by itself.
  `ValeRunnerInterface` has a new method, `lintMany()`.
- [#3643006](https://www.drupal.org/project/vale/issues/3643006): The check
  endpoint's limits are in a new service, `vale.check_limiter`, and its field
  lookup and access check in `vale.field_check_access`, which the tools share.
- [#3645019](https://www.drupal.org/project/vale/issues/3645019): On Drupal 12
  and later, the text editor plugin takes CKEditor 5's classes from
  `window.CKEDITOR`, not from `CKEditor5.dll()`, which Drupal 12 deprecates and
  Drupal 13 removes.

## Unreleased

### Fixed

- [#3645078](https://www.drupal.org/project/vale/issues/3645078): Vale's
  built-in rules, such as `Vale.Spelling` and `Vale.Repetition`, were left out
  of the rule list. A field couldn't turn one off or change its level, and
  `vale:rules` and `vale_list_rules` didn't show them. They are now listed
  when `.vale.ini` turns them on.
- On a site without Canvas, the Vale settings page logged an error that the
  route `vale.canvas_settings` does not exist. The links to the Canvas settings
  are now added only when Canvas is installed.

### Security

- The message for a refused publish no longer quotes text from a field the user
  cannot view, or from a paragraph in such a field. The publish is still
  refused, and the message gives the field, the rule and the line. This covers
  forms, JSON:API responses and workspace publishing, which also leaves out the
  text of content the user cannot view at all, and gives an id in place of a
  title the user cannot view.

## 1.1.1 (2026-12-13)

### Fixed

- [#3645012](https://www.drupal.org/project/vale/issues/3645012): A field whose
  editor cannot mark findings lists them under the field while the author
  types. This covers CKEditor 5 without the **Vale findings** button, such as
  Basic HTML, and other editors. Only CKEditor 5 with the button is left to
  mark them in the text.
- [#3645013](https://www.drupal.org/project/vale/issues/3645013): A large CSV
  export of the content report could stop partway through and still look like
  a finished download. The export now lifts PHP's time limit while it writes
  the rows.

### Security

- [#3646466](https://www.drupal.org/project/vale/issues/3646466): Alerts no
  longer show text from a field the user cannot view, or from a paragraph in
  such a field. The form messages and `meta.vale` on JSON:API responses listed
  every alert, with the matched text, including alerts in fields hidden from
  the user.

## 1.1.0 (2026-12-01)

### Added

- [#3642690](https://www.drupal.org/project/vale/issues/3642690): Findings while the
  author types. CKEditor 5 marks each finding in the text, with a **Vale
  findings** toolbar button, and text areas and text fields list theirs under
  the field. Each widget has a **Show findings while editing** setting, on by
  default.
- [#3642686](https://www.drupal.org/project/vale/issues/3642686): A check in the
  browser. Vale's WebAssembly build checks text in the author's browser with
  the site's configuration and styles, and `POST /vale/check` answers when it
  cannot. `vale:install` installs the build beside the binary, from Vale
  3.26.0. Serving the styles needs PHP's zip extension. The engine is adapted
  from the Vale browser extension, under its MIT licence.
- [#3642516](https://www.drupal.org/project/vale/issues/3642516): Each value is
  checked in the language of its translation, with Vale 3.27.0 or later.
  `vale:sync` downloads the model for each of the site's languages, and the
  status report names the languages with no model or no spelling dictionary.
- [#3642470](https://www.drupal.org/project/vale/issues/3642470): Checks the text in
  the components of Canvas pages, turned on at the **Canvas** tab of the
  settings form. An error refuses publishing the page. The content report,
  its CSV export and `vale:lint` name the component and prop.
- [#3642691](https://www.drupal.org/project/vale/issues/3642691): A settings form at
  **Configuration > Content authoring > Vale** for the site settings, which
  only `settings.php` or Drush could set before. It needs the new
  **Administer Vale** permission.
- [#3638310](https://www.drupal.org/project/vale/issues/3638310): `vale:sync`
  downloads the styles that the site's `.vale.ini` names into its
  `StylesPath`.
- [#3642686](https://www.drupal.org/project/vale/issues/3642686): Three routes
  serve the site's Vale configuration to the browser:
  `/vale/config/{langcode}`, `/vale/styles` and `/vale/models/{langcode}`.
  They need the **Use the Vale check endpoint** permission.
  `POST /vale/check` takes the value's `langcode`.

### Changed

- [#3639107](https://www.drupal.org/project/vale/issues/3639107): The commands run
  under core's `dr` and Drush 15, as plain Symfony Console commands. Drush
  12, 13 and 14 still run them as `drush vale:...`. Their names, arguments,
  exit codes and default fields are unchanged.
- [#3642516](https://www.drupal.org/project/vale/issues/3642516):
  `ValeRunnerInterface::lint()` takes a fifth, optional argument, the
  language code of the text. A class of your own that implements the
  interface must add it, or PHP refuses to load the class.
- [#3642470](https://www.drupal.org/project/vale/issues/3642470): The content
  report's table has two new columns, `component` and `prop`. Run the
  database updates after updating.
- [#113](https://github.com/Decipher/vale/issues/113): When Vale cannot run,
  the author gets a plain message and the detail goes to the site's log. A
  rule's link is shown only when it is an `http` or `https` address.
- [#108](https://github.com/Decipher/vale/issues/108): The README keeps to
  the essentials, and the detail is in `docs/`, with a guide to running Vale
  on Lagoon, Acquia Cloud Platform, Pantheon, Platform.sh and Upsun. The help
  page covers 1.1.0, and five help topics cover the tasks done in the admin
  UI.

### Fixed

- [#73](https://github.com/Decipher/vale/issues/73): A paragraph's finding is
  worded the same way in a save error, a form message and a workspace
  message, such as `Paragraph "Docs text", Text: ...`.
- [#126](https://github.com/Decipher/vale/issues/126): A `.vale.ini`
  section that names a field, such as `[node.page.*]`, applies in the browser
  check as it does on save.
- [#75](https://github.com/Decipher/vale/issues/75): The content report's CSV
  export reads its findings 1,000 at a time, so a large export no longer
  runs out of memory.

### Removed

- [#3639107](https://www.drupal.org/project/vale/issues/3639107): `--format` takes
  `table`, `json` or `csv` only. Drush's other formats, such as `yaml` and
  `tsv`, are gone, and so are its other output options, such as `--field`
  and `--filter`.

## 1.0.3 (2026-12-13)

### Security

- [#3646466](https://www.drupal.org/project/vale/issues/3646466): Alerts no
  longer show text from a field the user cannot view, or from a paragraph in
  such a field. The form messages and `meta.vale` on JSON:API responses listed
  every alert, with the matched text, including alerts in fields hidden from
  the user.

## 1.0.2 (2026-11-18)

### Fixed

- [#3638315](https://www.drupal.org/project/vale/issues/3638315): The
  publishing check reported the depth limit for references that are not
  components. It now reports it for component references only.
- [#3638432](https://www.drupal.org/project/vale/issues/3638432): The content
  report table did not fit admin themes such as Gin and Claro. Run
  `drush updatedb` to replace the report view. A site that has changed the view
  keeps it, and the update prints the two commands that install the new one.
- [#3638318](https://www.drupal.org/project/vale/issues/3638318): A nested
  paragraph's findings named its parent paragraph as their host. They now
  name the top-level entity.
- [#3639094](https://www.drupal.org/project/vale/issues/3639094): Several
  findings in one field added new strings to translate. Each message is now
  translated once.

## 1.0.1 (2026-10-31)

### Fixed

- [#3634055](https://www.drupal.org/project/vale/issues/3634055): In
  publish-only mode, a paragraph saved by itself, such as over JSON:API,
  could change a published page's text with an error in it. Paragraphs makes
  no new revision for such a save, so the page shows the change at once. That
  save is now refused like a publishing save.
- [#3634055](https://www.drupal.org/project/vale/issues/3634055): A bundle
  lint labelled a paragraph that only a newer draft holds as a "(previous
  revision)".

## 1.0.0 (2026-10-28)

### Added

- [#3632782](https://www.drupal.org/project/vale/issues/3632782): Drupal 12
  support, alongside Drupal 10.3 and 11.
- A development recipe that `make provision` applies. A fresh development
  site gets a Page type whose body is checked with Vale, with Vale installed
  and configured.

### Changed

- [#3632984](https://www.drupal.org/project/vale/issues/3632984): Each prose
  error starts with its field's label, such as `Body: Vale.Repetition: ...`,
  so the same alert in two fields is listed for each. JSON:API's 422 detail
  includes the label too.
- The workspace publish check names each field by its label as well.

### Fixed

- [#3632983](https://www.drupal.org/project/vale/issues/3632983):
  `drush vale:lint ENTITY_TYPE:BUNDLE` refuses a bundle with nothing checked
  by Vale, instead of printing an empty table that read as a pass.
- [#3633410](https://www.drupal.org/project/vale/issues/3633410): Under
  publish-only mode, an edit of published content inside a workspace saves
  as a draft. Publishing the workspace stops on its errors, in `advise` mode
  as well as `block`.
- Linting a paragraph bundle reports only paragraphs that a host still holds,
  in the revision and translations that host uses.
- Under publish-only mode, JSON:API's 422 detail for a refused publish is
  plain text, without HTML entities.
- Under publish-only mode, a paragraph's error that refuses a publish is no
  longer also listed as a warning.
- The content report drops a field's rows when Vale is turned off on it, and
  refreshes when a draft revision is deleted. Its pages sort by row as well,
  so none repeat or go missing.
- `drush vale:install` makes Vale executable before it replaces the old
  binary, so a failed install leaves the old one working.
- A Vale run that failed or timed out is not cached. A failed version or
  styles probe no longer counts for an hour, and a failing Vale runs once per
  value in a request.
- The check endpoint's limit of four checks at once covers Vale's version and
  styles probes, and a slow check no longer outlasts its slot.
- The status report says that unchecked text is refused under `fail_closed`,
  and is fully translatable.

## 1.0.0-beta1 (2026-10-21)

### Added

- Checks on save. A text field with **Check with Vale** on is checked on every
  save that validates: forms, JSON:API, REST and workspace publishing. An
  error stops the save and is marked on the field. Warnings and suggestions
  are shown to the author.
- Field settings for a minimum level and a level for each rule. A profile
  name lets `.vale.ini` sections match the field.
- Site settings in `settings.php`: `formats`, `default_extension`,
  `publish_only`, `fail_closed`, `workspace_mode`, `timeout`, `check_limit`
  and `check_window`.
- Publish-only mode, which follows Content Moderation.
- Paragraphs support. Opted-in fields on paragraphs are checked, and
  publishing a page checks its paragraphs.
- A workspace check before publishing, which can block the publish or list
  the alerts.
- `drush vale:lint`, `vale:check`, `vale:rules`, `vale:status` and
  `vale:install`.
- **Reports > Prose linting**, a report of the alerts in stored content, with
  a scan, filters, a CSV export and a **Check prose with Vale** bulk action.
- The check endpoint, `POST /vale/check`, with flood and concurrency limits.
- JSON:API errors that point at the field, and the other alerts in
  `meta.vale`.
- A status report entry with Vale's version and rule count.
