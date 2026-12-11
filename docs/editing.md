# Findings while editing

How authors see findings while they type, before they save.

Authors see findings while they type, in each field Vale checks, so they
can fix them before they save. Vale checks the text after a pause in
typing, in the same language, text format and field settings that the save
uses. A `.vale.ini` section for a field, such as `[node.page.*]`, applies
while typing as it does on save. See
[the `vale/browser` library](browser.md#the-valebrowser-library).

- **CKEditor 5:** add the **Vale findings** button to the toolbar in the
  text format's settings. Each finding is underlined in the text, and
  hovering it, or moving the caret into it, shows the rule, the message and
  a link about the rule. The button hides the marks and shows them again,
  and says so while the first check runs.
- **Text areas and text fields:** a section under the field says how many
  findings there are, and how many are errors, warnings and suggestions. It
  opens by itself only when the text has an error, and then stays as the
  author leaves it. Open, it lists the findings in a table, with the errors
  first, that scrolls after about five rows. Select a finding's text to
  select it in the field. A text with no findings, a text being checked and
  a text that could not be checked each get one line and no section. This
  also covers a formatted field whose text format has no editor, or an
  editor that cannot mark findings: CKEditor 5 without the **Vale
  findings** button, or another editor. There, the finding's text is shown
  but cannot be selected. A field in CKEditor 5 with the button has no
  section, as its findings are in the text.

The first findings come from the server, or from Vale's browser build,
whichever answers first, so the author does not wait for the build to
download. A screen reader is told when a field's findings change, with
`Drupal.announce()`. The section and the card use the admin theme's own
markup and colours, so they follow Claro, and Gin's dark mode.

Each widget of a checked field has a **Show findings while editing** setting
on the form display, so a form mode can turn it off. It is on by default.
The author needs the **Use the Vale check endpoint** permission. The summary
of a text field with a summary has its own list of findings, under the
summary.

The marks are advice. The save still checks every value on the server. When
Vale cannot run there, the save goes through with a notice, unless
`fail_closed` is on. See [site settings](settings.md).

Editors who use the [Vale browser
extension](https://github.com/vale-cli/vale-web) would see each finding
twice. Set the extension to **On demand** on the site to stop that.

To have the extension use the site's rules elsewhere, load the site's styles
into it from `/vale/styles`. See
[Configuration for browsers](browser.md#configuration-for-browsers).
