# JSON:API and the check endpoint

What a client gets back when it writes content, and how to check text before
it is saved.

## JSON:API

A write with an error is refused with a 422 that points at the field:

```json
{
  "errors": [
    {
      "title": "Unprocessable Content",
      "status": "422",
      "detail": "body.0.value: Body: Vale.Repetition: 'the' is repeated! (line 1: \"the the\")",
      "source": {
        "pointer": "/data/attributes/body/value"
      }
    }
  ]
}
```

All the errors in one value are in one entry, a line each. An error in the
summary of a text field with a summary points at the summary, such as
`/data/attributes/body/summary`, and its detail names `Body > Summary`. In
publish-only mode a refused publish points at `/data`. Other alerts are in
the response's `meta.vale`, as `{checked, alerts}`. Each alert has the
entity's type, bundle and UUID, the field and delta, and the rule, level,
message, matched text, line and columns. An alert in a summary has the field
and delta of its value. `checked` is false when Vale could not run.

## Check endpoint

`POST /vale/check` with a JSON body of `entity_type`, `bundle`, `field`,
`format` and `text` returns `{checked, publish_only, alerts}`, the alerts
that saving the text in that field would give. Each alert also has the
sentence around it.

Add `id` to check text for an entity that exists. It is the entity's own
ID, such as the number in a node's path, and not its UUID. Add `langcode`, one of
the site's languages, to read the text in that language, as a save of that
translation does. Without it, the text is read as English.

The user needs the **Use the Vale check endpoint** permission and the right
to edit that field. Without `id`, they also need the right to create that
bundle. With `id`, they need the right to edit that entity instead. With a
cookie session, send an `X-CSRF-Token` header from `/session/token`. Too many
requests from one user get a 429. At most four checks run at once across the
site, and a check past that gets a 503.
