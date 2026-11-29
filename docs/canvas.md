# Canvas pages

How the text in the components of [Canvas](https://www.drupal.org/project/canvas)
pages is checked. It needs Canvas 1.13 or later, on Drupal 11.3 or later.

A Canvas page keeps its text in the props of its components, not in text
fields, and Canvas pages have no **Manage fields**. So they have a settings
form of their own: the **Canvas** tab of **Configuration > Content authoring >
Vale**, at `/admin/config/content/vale/canvas`. It needs the **Administer
components** permission from Canvas.

**Check with Vale** turns the check on for every component. Each prop that
Canvas treats as plain or rich prose is checked. Lists of choices, links,
images and other values that are not prose are left out, as are block
components. The settings are those of a field, plus **Props not to check**:
prop names to leave out in every component, one per line, such as `id` or
`ariaLabel`.

Plain text props are linted as `.txt`, and rich text props with the extension
for their text format, `canvas_html_block` or `canvas_html_inline`. All
values are linted under the name `canvas_page.canvas_page.components`, or
under the profile when one is set.

Canvas records which props hold prose on each version of a component, and a
version from before it did so has no record. A text prop of such a version
is not checked, and is reported as unchecked, so `fail_closed` refuses the
publish. Both settings are described under [site settings](settings.md).

Publishing a page in Canvas validates it, so an error refuses the publish, as
it does for a field. Each error names its component and prop, such as
`Components > Hero > heading: ...`, and Canvas's review panel links it to the
component. With `publish_only` on, an unpublished page saves with its errors,
and the save that publishes it is refused. Outside Canvas, such as over
JSON:API, the error is on the page itself, so a PATCH that only publishes the
page is refused too. Each translation of a page is checked in its own
language.

The content report and `dr vale:lint canvas_page:canvas_page` show the
component and prop too. In the report, **Found in** reads
`> Components > Hero > heading`. On the command line, the field reads
`components > Hero > heading`, and JSON output adds the component instance's
UUID and the prop name by themselves. The CSV export has columns for both.

The settings are third-party settings on the
`core.base_field_override.canvas_page.canvas_page.components` configuration,
so they are exported with the rest of the site's configuration.
