# Changelog

This file records the changes in each release of Vale.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.0.4 (2026-12-26)

### Fixed

- [#3645078](https://www.drupal.org/project/vale/issues/3645078): Vale's
  built-in rules, such as `Vale.Spelling` and `Vale.Repetition`, were left out
  of the rule list. A field couldn't turn one off or change its level, and
  `vale:rules` didn't show them. They are now listed when `.vale.ini` turns
  them on.

### Security

- The message for a refused publish no longer quotes text from a field the user
  cannot view, or from a paragraph in such a field. The publish is still
  refused, and the message gives the field, the rule and the line. This covers
  forms, JSON:API responses and workspace publishing, which also leaves out the
  text of content the user cannot view at all, and gives an id in place of a
  title the user cannot view.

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
