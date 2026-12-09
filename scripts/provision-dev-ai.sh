#!/usr/bin/env bash
##
# Post-provision hook: put the AI Chatbot on the development site.
#
# Applies recipes/dev_ai_chatbot, which adds the Vale style editor agent and
# assistant and places the chatbot on the admin pages. It needs the AI module
# and AI Agents, which scripts/assemble-ai.sh adds to a build that can run
# them. It also enables the Anthropic provider when the build has it. The
# provider's key is added by hand after provisioning.
#
# No-ops without AI Agents, on a core where tool_ai_connector cannot load,
# with a Drush that has no recipe:apply, or with DEV_AI set to
# 0/false/no/off. The current working directory is the project root.

set -eu

case "${DEV_AI:-1}" in
  0 | false | no | off) exit 0 ;;
esac

if [ ! -d build/web/modules/contrib/ai_agents ]; then
  echo "[dev-ai] AI Agents is not in this build; the chatbot was not added."
  exit 0
fi

# Drupal 12 adds an argument to ExecutableInterface::execute(), which
# tool_ai_connector does not declare yet, so it cannot load there.
if grep -Eq 'function execute\(\?object' build/web/core/lib/Drupal/Core/Executable/ExecutableInterface.php; then
  echo "[dev-ai] tool_ai_connector cannot load on this core; the chatbot was not added."
  exit 0
fi

recipe="$PWD/recipes/dev_ai_chatbot"
# The Drush on a Drupal 10 build has no recipe:apply.
if ! make drush CMD='help recipe:apply' >/dev/null 2>&1; then
  echo "[dev-ai] Drush does not provide recipe:apply; the chatbot was not added."
  exit 0
fi

echo "[dev-ai] Applying $recipe"
make drush CMD="recipe:apply '$recipe'"

# A local build has the Anthropic provider. It needs a key before the chatbot
# answers, which is added by hand.
if [ -d build/web/modules/contrib/ai_provider_anthropic ]; then
  make drush CMD='pm:install ai_provider_anthropic'
  echo "[dev-ai] Add an Anthropic key at /admin/config/system/keys/add, then pick it at /admin/config/ai/providers/anthropic."
else
  echo "[dev-ai] Set up a model provider to use the chatbot: /admin/config/ai/providers"
fi
