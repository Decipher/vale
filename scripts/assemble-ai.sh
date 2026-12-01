#!/usr/bin/env bash
##
# Post-assemble hook: add the AI module to a build that can run it, for its
# tests.
#
# ToolAiConnectorTest gives the vale_tools tools to the AI module. No AI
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
if [ -d build/web/modules/contrib/ai ]; then
  exit 0
fi
composer --working-dir=build require --dev --no-interaction --no-progress 'drupal/ai:^1.5@beta'
echo "[ai] Added the AI module to the Drupal $version build."
