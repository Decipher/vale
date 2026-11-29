# Languages

How translations are checked in their own language.

Vale reads English unless it is told otherwise. From Vale 3.27.0, the module
checks each value in the language of its translation, so a French
translation is read as French. It gets French sentence splitting when Vale
has a model for French, and French spelling when a French dictionary is
installed. Both are described below. It sets
[`Lang`](https://docs.vale.sh/keys/lang) at the top of the configuration it
passes to Vale. A section of your `.vale.ini` that sets its own `Lang` still
wins. Values in English, **Not specified** and **Not applicable** are checked
with your `.vale.ini` as it is.

For each check in another language, the module writes that configuration to
a new file in the temporary directory, with an absolute `StylesPath`, and
removes it when Vale has run. Only the site's own user can read the file.

Vale publishes models for some languages, among them French, German and
Spanish. `vale:sync` downloads the model for each of the site's languages
that has one, into `<StylesPath>/config/models`. Vale splits the sentences
of any other language by punctuation. Vale's spelling check needs a Hunspell dictionary
for the language, such as `fr.dic` and `fr.aff`, in
`<StylesPath>/config/dictionaries`. Without one, Vale skips the spelling
check in that language. The status report names the languages with no model
and those with no dictionary.

With a Vale older than 3.27.0, every value is checked in English, and the
status report says so.

Vale 3.29.0 cannot download the models. It asks for a release of them that
does not exist, as [its issue](https://github.com/vale-cli/vale/issues/1241)
describes. Until that is fixed, install Vale 3.28.1, or tell Vale where the
models are when you sync:

```bash
VALE_MODELS_URL=https://github.com/jdkato/prose/releases/download/models-v3.3.1 vendor/bin/dr vale:sync
```
