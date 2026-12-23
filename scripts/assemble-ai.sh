#!/usr/bin/env bash
##
# Post-assemble hook: add the AI module and AI Agents to a build that can run
# them, for their tests and the development site's chatbot.
#
# ToolAiConnectorTest gives the vale_tools tools to the AI module, and
# AiAssistantRecipeTest applies recipes/vale_ai_assistant. No AI
# release installs on Drupal 10.4 or earlier, or on 11.0 or 11.1, so it cannot
# be a development requirement in composer.json: those builds would not
# resolve. This adds it only to a build that can install it. On other builds
# the test skips, and PHPStan leaves it out. The current working directory is
# the project root.
set -eu
version=$(sed -n "s/.*const VERSION = '\([0-9.]*\).*/\1/p" build/web/core/lib/Drupal.php)
[ -n "$version" ] || exit 0
if ! php -r '$v = $argv[1]; exit((version_compare($v, "10.5", ">=") && version_compare($v, "11", "<")) || version_compare($v, "11.2", ">=") ? 0 : 1);' "$version"; then
  # Without the AI module, PHPStan cannot load the classes the test uses.
  if ! grep -q 'phpstan-ai.neon' build/phpstan.neon; then
    cat > build/phpstan-ai.neon <<'NEON'
parameters:
  excludePaths:
    - web/modules/custom/vale/tests/src/Kernel/ToolAiConnectorTest.php
NEON
    printf 'includes:\n  - phpstan-ai.neon\n\n%s\n' "$(cat build/phpstan.neon)" > build/phpstan.neon
  fi
  echo "[ai] Drupal $version cannot run the AI module, so it is not added."
  exit 0
fi
# AI 1.6 deprecates its own copy of the AI Chatbot, for AI Deepchat. Both need
# Drupal 11.4 or later. Older versions get AI 1.5, which has the chatbot.
deepchat=
if php -r 'exit(version_compare($argv[1], "11.4", ">=") ? 0 : 1);' "$version"; then
  deepchat=1
fi
if [ -d build/web/modules/contrib/ai_agents ] && [ -d build/web/modules/contrib/token ] && [ -d build/web/modules/contrib/ai_context ] && { [ -z "$deepchat" ] || [ -d build/web/modules/contrib/ai_deepchat ]; }; then
  exit 0
fi
# AI Automators, which ValeGuardrailAutomatorTest runs, needs Token. The
# test also runs the guardrail with Context Control Center.
packages=('drupal/ai:^1.5@beta' 'drupal/ai_agents:^1.3' 'drupal/token:^1.15' 'drupal/ai_context:^1.0')
if [ -n "$deepchat" ]; then
  packages+=('drupal/ai_deepchat:^1.6')
fi
# The development site's chatbot needs a model provider. CI makes no calls to
# one, so it does not get it.
if [ -z "${CI:-}" ]; then
  packages+=('drupal/ai_provider_anthropic:^1.2')
fi
composer --working-dir=build require --dev --no-interaction --no-progress "${packages[@]}"
echo "[ai] Added ${packages[*]} to the Drupal $version build."
