# A guardrail for AI responses

The Vale AI submodule, `vale_ai`, adds a **Vale** guardrail to the AI module.
A guardrail checks what a model answers before the caller gets it. This one
checks the answer with the site's Vale configuration. When Vale finds an
alert at or above a level, a model rewrites the answer and the caller gets
the rewrite. The guardrail can stop the answer instead.

It is made for AI that writes content, such as an AI Automators field.

Only `vale_ai` needs the AI module. Vale itself does not.

The submodule also offers authors an AI rewrite of a sentence with a
finding. See [AI rewrites](editing.md#ai-rewrites).

## Installing

```sh
composer require drupal/ai
drush pm:install vale_ai
```

It needs AI 1.5 or later.

## Setting it up

1. Under **AI Guardrails** (`/admin/config/ai/guardrails`), add a guardrail
   and pick the **Vale** plugin. Choose:
   - **Read the response as**: Markdown, HTML or plain text. Models usually
     answer in Markdown.
   - **Act on alerts at**: errors, warnings and errors, or any alert. It
     starts at warnings and errors, as many styles have only warnings and
     suggestions.
   - **When Vale finds alerts**: see [Rewriting and stopping](#rewriting-and-stopping).
2. Under **AI Guardrail Sets**, add a set with the guardrail under **Post
   generate Guardrails**. Vale checks answers only, so a prompt always passes.
3. Use the set in one of three ways:
   - On one agent: pick it as the agent's **Guardrail Set** under **AI
     Agents**.
   - On every chat request on the site: add it under **Global AI guardrails**
     (`/admin/config/ai/guardrails/global`).
   - On one AI Automators field: pick it as the automator's **Guardrail
     set**.

## Rewriting and stopping

**When Vale finds alerts** has three choices:

- **Rewrite the response, and use the best version.** The guardrail sends
  the answer and its alerts to the site's default chat model, and asks for a
  version that follows the rules. Vale checks the rewrite. If alerts are
  left, the model is asked once more. The caller gets the version with the
  fewest alerts, and the site log has a notice when some are left. A new
  guardrail starts with this choice.
- **Rewrite the response, and stop it when alerts are left.** The same, but
  an answer that still has alerts after two rewrites is stopped.
- **Stop the response.** No model is asked. The caller gets a message that
  lists each alert once, with a count, under its level.

The site log has an entry on the `vale` channel for each answer the
guardrail rewrites or stops, with the number of alerts. A rewrite with no
alerts left is logged as info, and a stop or a rewrite with alerts left as a
notice. An answer with no alerts is not logged.

Each attempt at a rewrite is one more request to the model. An answer with
alerts costs up to two more requests, or up to two for each value of a
[JSON answer](#json-answers), and a clean answer adds none. The request for
a rewrite is not itself checked.

The model that rewrites also gets the system prompt of the request it is
fixing, and is told to keep to its style, tone and wording. That is where an
agent's instructions are, and where Context Control Center (`ai_context`)
puts the context it selects. A rewrite then follows the same guidance on
style as the first answer, and nothing else those instructions ask for. Set
that context up for the agent or automator as usual.

A rewrite can change what an answer means. The result the guardrail records
on the request has the alerts that are left under `alerts`, and the answer
the model first gave under `original`.

When there is no rewrite to use, the first choice passes the answer as it
was and the second stops it. The site log says why:

- the site has no default chat model
- the model failed
- another guardrail stopped the request for a rewrite
- Vale could not check the rewrite

A chatbot or an agent gets the stop message as the model's answer, and shows
it or works with it as it would any answer. AI Automators aborts a run that
a guardrail stops, and the field is not filled.

## JSON answers

AI Automators asks the model for its field values as JSON, and other callers
ask for JSON that fits a schema. When an answer is a JSON object or list, bare
or in a code fence, the guardrail checks its values and leaves the rest:

- A value of more than one word is checked on its own, and rewritten on its
  own. Each value with alerts costs up to two requests.
- Keys, numbers, and values of one word, such as an id or a choice from a
  list, are kept as they are.
- An answer with more than 20 such values passes unchecked, and the site log
  says so.
- An answer to a request for JSON that fits a schema passes when it is not
  JSON.

## Other callers

A module can run the guardrail itself. The FlowDrop AI provider's Guardrails
node does, by calling `processOutput()` with the text as a chat answer. A
stop has a score of 1, which reaches any threshold of 1 or less. Such a
caller does not say which request the text answers. The rewrite is then made
without a system prompt, and the text is checked even when the request
offered Vale's tools.

## Limits

- A streamed answer. The guardrail needs the whole answer, and the AI module
  runs it before a streamed answer has any text. Turn streaming off where
  the guardrail must apply. AI CKEditor streams its answers.
- Content an agent saves with a tool. The guardrail sees what the model says,
  not what a tool is given. Such a save is checked only when the tool
  validates the entity. Its findings are in the content report either way,
  once the content is outside a workspace.

The guardrail leaves alone the answer to a request that offers the model
Vale's tools, such as the Vale assistant from the `vale_ai_assistant`
recipe. Such an agent checks its own text, and its answers report Vale's
alerts, which a rewrite would make wrong. So the guardrail can be under
**Global AI guardrails** on a site that uses the assistant.

## When Vale cannot check

An answer that Vale cannot check passes, so that the AI module keeps working
when Vale is down. The site log has a warning on the `vale` channel that
says why:

- the answer is longer than the check endpoint accepts
- every slot for running Vale is busy
- Vale is not set up, in which case the warning gives the setting
- Vale failed, in which case the log also has Vale's own error

This is about the first check of an answer. A rewrite that Vale cannot
check is not used, as [Rewriting and stopping](#rewriting-and-stopping)
says.

Each check takes one of the check endpoint's four slots for running Vale. It
does not count against a user's rate limit, because it is not a request from
the user.

## Versions tested

- AI 1.5.3 on Drupal 11.4

- AI Automators, from AI 1.5.3, filling a formatted text field
- Context Control Center 1.0.0, pushing an Always include item to that
  automator

The kernel test `ValeGuardrailTest` hands the guardrail answers as the AI
module does after a model answers. `ValeGuardrailAutomatorTest` saves a node
with a formatted text field that an automator fills, and does it once more
with Context Control Center, to check that its context reaches the rewrite.
Their answers and rewrites come from a test provider, so they do not call a
real model.

FlowDrop is not in the tests. What this page says of it comes from the code
of FlowDrop AI provider's Guardrails node.
