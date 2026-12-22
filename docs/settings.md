# Site settings

The settings that apply across the site.

Set these at **Configuration > Content authoring > Vale**, at
`/admin/config/content/vale`. The form needs the **Administer Vale**
permission.

`settings.php` can set them too, such as
`$config['vale.settings']['publish_only'] = TRUE;`. A value set there wins
over the form, and the form says which ones are. The form shows
`workspace_mode` only when the Workspaces module is installed.

| Key | Default | What it does |
| --- | --- | --- |
| `formats` | none | The extension for a text format, such as `markdown: md`, so Vale reads it as Markdown |
| `default_extension` | `html` | The extension for every other text format |
| `publish_only` | `FALSE` | When `FALSE`, any save with an error is refused. When `TRUE`, drafts save with their errors, and only the save that publishes is refused. Inside a workspace, every save of content it tracks is a draft, and the workspace's publish is the publishing save; content it does not track, which saves straight to Live, keeps the refusal. A paragraph saved by itself, such as over JSON:API, is a publishing save when it changes the revision a published host shows |
| `fail_closed` | `FALSE` | A save is refused when Vale cannot check its text, as it is for an error. Off, the save goes through with a notice |
| `workspace_mode` | `advise` | Before a workspace is published: `block` stops it on errors, `advise` lists the alerts, `off` skips the check. With `publish_only` on, `advise` stops on errors too, and on unchecked text while `fail_closed`, because the workspace's publish is the publishing save |
| `timeout` | `10` | Seconds one Vale run may take |
| `check_limit`, `check_window` | `120`, `60` | Check endpoint requests allowed per user, per this many seconds |

## Fields

The **Fields** tab, at `/admin/config/content/vale/fields`, turns the check
on or off for many fields at once. It lists every configurable text and
plain text field on the site, with one group per entity type. Each group starts closed when
there is more than one, and its title counts the fields that are checked.
Rows are sorted by bundle.

Check a field to check it with Vale, and clear it to stop. Saving sets
**Check with Vale** on each field that changed. It is the same setting as on
the field's edit form, so nothing new is stored. The field's other settings,
such as its minimum level, rules and profile, are kept. The **Edit** link
opens the field's edit form to change them.

The tab needs the **Administer Vale** permission. A field also needs the
permission to edit fields of its entity type, such as **Content: Administer
fields**. Without it, the field is listed but cannot be changed. Canvas pages
are not listed, as they have a tab of their own. See [Canvas pages](canvas.md).
