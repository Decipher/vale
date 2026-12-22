#!/usr/bin/env bash
##
# Post-assemble hook: add Canvas to the build, for its tests.
#
# vale checks the text in Canvas pages when Canvas is installed. Canvas does
# not declare Drupal 12 yet, so composer.dev.json lists it for the lenient
# plugin. The current working directory is the project root.

set -eu

if [ -d build/web/modules/contrib/canvas ]; then
  exit 0
fi

composer --working-dir=build require --dev --no-interaction --no-progress 'drupal/canvas:^1.13'
echo "[canvas] Added Canvas to the build."
