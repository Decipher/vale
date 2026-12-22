#!/usr/bin/env bash
##
# Post-assemble hook: add the AI module, AI Agents and AI Deepchat to the
# build, for their tests and the development site's chatbot.
#
# ToolAiConnectorTest gives the vale_tools tools to the AI module, and
# AiAssistantRecipeTest applies recipes/vale_ai_assistant. The current working
# directory is the project root.
set -eu
if [ -d build/web/modules/contrib/ai_agents ] && [ -d build/web/modules/contrib/token ] && [ -d build/web/modules/contrib/ai_context ] && [ -d build/web/modules/contrib/ai_deepchat ]; then
  exit 0
fi
# AI Automators, which ValeGuardrailAutomatorTest runs, needs Token. The
# test also runs the guardrail with Context Control Center.
packages=('drupal/ai:^1.6' 'drupal/ai_agents:^1.3' 'drupal/ai_deepchat:^1.6' 'drupal/token:^1.15' 'drupal/ai_context:^1.0')
# The development site's chatbot needs a model provider. CI makes no calls to
# one, so it does not get it.
if [ -z "${CI:-}" ]; then
  packages+=('drupal/ai_provider_anthropic:^1.2')
fi
composer --working-dir=build require --dev --no-interaction --no-progress "${packages[@]}"
echo "[ai] Added ${packages[*]} to the build."
