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
of a text field with a summary is not checked while editing.

The marks are advice. The save still checks every value on the server. When
Vale cannot run there, the save goes through with a notice, unless
`fail_closed` is on. See [site settings](settings.md).

## AI rewrites

With the Vale AI submodule, `vale_ai`, each finding has a **Suggest a
rewrite** button: in its card in CKEditor 5, and in its row under a text
area or text field. The button sends the sentence the finding is in to the
site's default chat model, with the alerts Vale finds in that sentence. The
author sees the rewrite, and selects **Use it** or **Dismiss**. Nothing is
sent before the author selects the button, and the text changes only with
**Use it**.

With a rule against "very", the sentence "This is **very**
good, [here](https://example.com)." may come back as "This is **good**,
[here](https://example.com)."

- The author needs the **Get AI rewrites for Vale findings** permission, as
  well as **Use the Vale check endpoint**. The site needs a default chat
  model in the AI module's settings. Without either, there is no button.
- Vale checks each rewrite on the server. A rewrite is offered only when it
  has fewer alerts than the sentence. The model gets at most two tries.
- In CKEditor 5 the rewrite keeps the sentence's inline formatting, such as
  links and bold text, and **Use it** is one undo step.
- A link in the rewrite keeps its address when the sentence had a link to
  the same host, or the host is in the AI module's allowed hosts. The AI
  module takes the address out of any other link a model adds.
- With the caret in a finding, Ctrl+. moves the focus to the card's buttons,
  or Cmd+. on macOS. Escape moves it back to the text.
- An author gets 20 rewrites a minute. Change `suggest_limit` and
  `suggest_window` in `vale_ai.settings` to change that. A sentence of more
  than 5,000 characters is refused.
- A list under an editor that cannot mark findings has no button, as the
  list cannot change that editor's text. Nor does a sentence with a tag in a
  text area of HTML source, as a rewrite could break the markup.
- A Vale guardrail under **Global AI guardrails** that can stop an answer
  also stops a rewrite with alerts left in it. See
  [A guardrail for AI responses](guardrail.md).

## The Vale browser extension

Editors who use the [Vale browser
extension](https://github.com/vale-cli/vale-web) would see each finding
twice. Set the extension to **On demand** on the site to stop that.

To have the extension use the site's rules elsewhere, load the site's styles
into it from `/vale/styles`. See
[Configuration for browsers](browser.md#configuration-for-browsers).
