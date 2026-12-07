#!/usr/bin/env bash
##
# Post-provision hook: give the development site a field to lint.
#
# Applies recipes/dev_content, which creates a Page content type whose body
# is checked with Vale. The standard profile no longer creates content types
# (they arrive as recipes), so without this a fresh `make provision` has no
# opted-in field to test against. A standard profile that still ships the
# Page type gets its own Page, and the recipe is skipped there, because it
# would not add its field.
#
# Then applies recipes/dev_editor, which adds the Vale findings button to the
# Basic HTML editor, when that editor uses CKEditor 5 and has no button yet.
#
# No-ops with no core Recipe API, a Drush without recipe:apply, or
# DEV_CONTENT set to 0/false/no/off. The current working directory is the
# project root.

set -eu

case "${DEV_CONTENT:-1}" in
  0 | false | no | off) exit 0 ;;
esac

if [ ! -f build/web/core/lib/Drupal/Core/Recipe/Recipe.php ]; then
  echo "[dev-content] Core recipes are not available; skipping."
  exit 0
fi

if ! make drush CMD='help recipe:apply' >/dev/null 2>&1; then
  echo "[dev-content] Drush does not provide recipe:apply; skipping."
  exit 0
fi

recipe="$PWD/recipes/dev_content"
if [ ! -d "$recipe" ]; then
  :
elif [ -f build/web/core/profiles/standard/config/install/node.type.page.yml ]; then
  echo "[dev-content] The standard profile already ships a Page type; the dev content recipe was not applied."
else
  echo "[dev-content] Applying $recipe"
  make drush CMD="recipe:apply '$recipe'"

  # The recipe creates the field only when it is missing, so an existing body
  # field carries no Vale settings. That is worth saying, not failing on.
  if ! make drush CMD='config:get field.field.node.page.body third_party_settings.vale.enabled' 2>/dev/null | grep -q ': true$'; then
    echo "[dev-content] node.page.body is not enabled for Vale; an existing field was left alone."
  fi
fi

# The findings button needs a Basic HTML editor that uses CKEditor 5. A site
# without one keeps its formats as they are. Core before 10.4 and 11.1 adds
# the button again on every run, so a toolbar that has it is left alone.
editor="$PWD/recipes/dev_editor"
if [ ! -d "$editor" ]; then
  :
elif ! make drush CMD='config:get editor.editor.basic_html editor' 2>/dev/null | grep -q ': ckeditor5$'; then
  echo "[dev-content] No Basic HTML editor that uses CKEditor 5; the findings button was not added."
elif make drush CMD='config:get editor.editor.basic_html settings.toolbar.items' 2>/dev/null | grep -q -- '- valeFindings$'; then
  echo "[dev-content] The Basic HTML editor already has the findings button."
else
  echo "[dev-content] Applying $editor"
  make drush CMD="recipe:apply '$editor'"
fi
