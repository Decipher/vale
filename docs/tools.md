# Tools for AI agents and MCP clients

The Vale tools submodule, `vale_tools`, offers Vale as tools through the
[Tool API](https://www.drupal.org/project/tool). An AI agent that writes prose
into Drupal can check its text against the site's rules before it saves, and
fix what Vale finds, instead of learning about an error when the save is
refused.

The Tool API is the common layer. Its `tool_ai_connector` submodule gives each
tool to the [AI module](https://www.drupal.org/project/ai) and
[AI Agents](https://www.drupal.org/project/ai_agents), and
[MCP Server](https://www.drupal.org/project/mcp_server) with
[MCP Server Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge)
offers it to MCP clients outside the site. The Tool API is needed only for
these tools, not for Vale itself.

## Installing

The tools need Tool API 1.0.0-beta12 or later, which is a beta release.

```sh
composer require 'drupal/tool:^1.0@beta'
drush en vale_tools
```

To give the tools to the AI module, also enable the Tool API's connector:

```sh
composer require drupal/ai
drush en tool_ai_connector
```

The connector does not load on Drupal 12. Its `ToolPluginBase::execute()`
lacks the argument Drupal 12 adds to that method. The AI module gets no
tools from it there.

To give them to MCP clients:

```sh
composer require 'drupal/mcp_server:^2.0@beta' 'drupal/mcp_server_tool_bridge:^1.0@beta'
drush en mcp_server_tool_bridge
```

Then add an MCP tool configuration for each tool at **Configuration > Web
services > MCP tool configurations**, or with configuration like this, one
per tool:

```yaml
# mcp_server_tool_bridge.mcp_tool_config.vale_lint_text.yml
id: vale_lint_text
tool_id: vale_lint_text
status: true
```

The MCP client then lists the tool as `tool_api__vale_lint_text`.

The session runs as one account: the one `drush mcp:server <account>` names
over stdio, or the client's own account over HTTP. That account needs the
access in the table below, such as **Use the Vale check endpoint**, and for
`vale_lint_field` the right to create the bundle it checks, such as
**Basic page: Create new content**. A tool the account may not run is not
listed. Over HTTP, the account also needs MCP Server's **Access MCP server**
permission.

## Tools

| Tool | Input | Output | Access |
|---|---|---|---|
| `vale_lint_text` | `text`, and optional `markup` (`html`, `md` or `txt`, default `html`) and `langcode` | `status` and `alerts` | **Use the Vale check endpoint** |
| `vale_lint_field` | `entity_type`, `bundle`, `field_name` and `text`, and optional `format`, `langcode` and `id` | `status` and `alerts`, with the field's own settings applied | **Use the Vale check endpoint**, edit access to the field, and create access to that bundle or, with `id`, update access to that entity |
| `vale_list_rules` | none | `rules`: each rule with its level, message, description and link | **Use the Vale check endpoint** |

Each alert has the rule, level, message, line, start and end columns, the
matched text, and the rule's description and link. It is the same alert the
check endpoint gives, without the sentence around it.

`vale_lint_text` checks the text with the site's `.vale.ini` as it is. It
reads a text as English unless `langcode` names another of the site's
languages. Another language needs Vale 3.27.0 or later. An older Vale checks
every text as English. See [Languages](languages.md).

`vale_lint_field` checks the text the way a save of that field would. The
field's minimum level, disabled rules and level overrides apply, and so does
any `.vale.ini` section that names the field. An error-level alert means the
save would be refused, or only a save that publishes when Vale refuses error
alerts only on publishing. The field must be one that Vale checks. Use `id` for
text that goes into an entity that exists, as `/vale/check` does.

`vale_list_rules` gives each rule's level as its rule file sets it, as
`dr vale:rules` does. A field's level overrides and the levels a `.vale.ini`
section sets are not shown. The list is every rule file in the styles
directories, so it can hold a rule from a style that `.vale.ini` does not turn
on. It is not the list of rules that run on a field. Vale's built-in rules,
such as `Vale.Spelling` and `Vale.Repetition`, have no rule file and are not
in the list.

## Limits

A tool call counts as a request to `/vale/check`. It counts against the same
per-user limit, `check_limit` checks in `check_window` seconds, and takes one
of the same four slots for running Vale. A call past either limit fails with
a message to try again. A text is at most 100,000 characters. See
[Site settings](settings.md).

No tool stores what it finds. The content report lists saved content only.

## Failures

A call fails, rather than returning alerts, when:

- the account may not run the tool. This is an access failure, and trying
  again with other input does not help. The one case that does is
  `vale_lint_field` without `id`, which asks for create access to the bundle.
  An account that may only edit an entity that exists passes with that
  entity's `id`.
- an input is wrong, such as a markup other than `html`, `md` or `txt`, a
  language the site does not have, or a field Vale does not check. The
  message names the input.
- Vale could not run, or a limit refused the call. The message does not name
  server paths. The status report and the site log have the reason.

## An example agent prompt

This works as the instructions of an AI Agents agent that can save content
and call the Vale tools:

```text
You write and edit articles for this site. Before you save any text into a
field, call vale_lint_field with the entity type, bundle, field name, text
and text format, and the entity's ID when you edit an article that exists.
When the text is not English, also pass its langcode, such as "fr" for a
French translation.
Fix every alert with the level "error", because the site refuses to save
text with one. Fix warnings when the fix keeps the meaning. Call the tool
again on the fixed text, and save only when no error is left. If you are not
sure what the house style asks for, call vale_list_rules first.
```

## A chatbot that uses Vale

The `vale_ai_assistant` recipe sets up the AI module's chatbot to check and
fix text with Vale. It adds an AI Agents agent, **Vale style editor**, with
the three Vale tools, and an AI Assistant of the same name that runs it. Ask
the assistant to check a text, or a text for a field, and to fix it: it
rewrites the sentences with alerts and checks each rewrite with Vale before
it shows it. It cannot save content.

```sh
composer require 'drupal/tool:^1.0@beta' drupal/ai drupal/ai_agents
drush recipe modules/contrib/vale/recipes/vale_ai_assistant
```

`drush recipe` needs Drush 13 or later, and Drush 13.7.5 or later on Drupal
11.4. With an older Drush, such as Drush 12 on Drupal 10, run core's own
command from the web root:

```sh
php core/scripts/drupal recipe modules/contrib/vale/recipes/vale_ai_assistant
```

Then:

1. Install a model provider module, such as
   [Anthropic Provider](https://www.drupal.org/project/ai_provider_anthropic).
   The AI module and the recipe do not add one. Set it up under **AI Platform
   Providers** (`/admin/config/ai/providers`), and check the chat model under
   **Default Models for AI Operations** (`/admin/config/ai/settings`). The
   assistant
   uses the site's default chat model. A provider can set a model that is
   retired: the Anthropic provider, up to 1.3.0-beta2, sets Claude Sonnet 4.5
   and Opus 4.5, retired on 30 November 2026. The chatbot then repeats the
   question back, and the site log has the provider's error.
2. Place the **AI Chatbot (DeepChat)** block, for example in the admin theme's
   content region, and pick the **Vale style editor** assistant.
3. Give the roles that may use it **Access DeepChat API** and **Use the Vale
   check endpoint**. `vale_lint_field` also needs edit access to the field,
   and create access to the bundle the text is for. For text in an entity
   that exists, update access to that entity is enough when its ID is given.
   The assistant answers authenticated users.

To change what the agent does, edit the **Vale style editor** agent under
**AI Agents**.

The recipe needs AI 1.5 or later and AI Agents 1.3 or later. Drupal 12 is not
supported yet, because `tool_ai_connector` cannot load there.

## Related tools

[Vale-MCP](https://github.com/ChrisChinchilla/Vale-MCP), by Chris Chinchilla
and Fabrizio Ferri Benedetti, is an MCP server that runs beside Vale on your
own computer. It gives an assistant tools to check a file, a directory or a
text, to list and explain rules, and to sync style packages. Use it for text
you write outside Drupal, such as a README or a documentation site.

`vale_tools` is for text on a Drupal site. It checks with the site's Vale
configuration, and `vale_lint_field` also applies the field's own settings.
Its tools need a Drupal permission.

## Versions tested

The tools were tested with these versions. The Tool API is in beta, its
`tool_ai_connector` submodule is experimental, and MCP Server is in beta, so
later versions can change how the tools are offered.

- Tool API 1.0.0-beta12
- AI 1.5.3, with the Tool API's `tool_ai_connector`, on Drupal 10 and 11.
  The connector does not load on Drupal 12
- AI Agents 1.3.6, for the `vale_ai_assistant` recipe
- The AI Chatbot with the Anthropic provider 1.2.2 and Claude Sonnet 5.5, by
  hand on Drupal 11.4: each tool called from the chat, and a fix checked
  again before it was shown
- MCP Server 2.0.0-beta7, with MCP Server Tool Bridge 1.0.0-beta5 and the
  `mcp/sdk` library 0.9.0

The kernel tests `ToolAiConnectorTest` and `ToolMcpTest` call the tools
through the AI module's function calls and through a whole MCP session over
the stdio transport. `AiAssistantRecipeTest` applies the recipe. None calls a
model provider.
