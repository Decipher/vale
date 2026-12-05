#!/usr/bin/env bash
##
# Post-provision hook: give the development site a field to lint.
#
# Applies recipes/dev_content, which creates a Page content type whose body
# is checked with Vale. Then applies recipes/dev_editor, which adds the Vale
# findings button to the Basic HTML editor, when that editor uses CKEditor 5. The standard profile no longer creates content types
# (they arrive as recipes), so without this a fresh `make provision` has no
# opted-in field to test against. No-ops where this cannot apply: no core
# Recipe API, a standard profile that still ships the Page type itself
# (where the recipe would not add its field), a Drush without recipe:apply,
# or DEV_CONTENT set to 0/false/no/off. The current working directory is the
# project root.

set -eu

case "${DEV_CONTENT:-1}" in
  0 | false | no | off) exit 0 ;;
esac

recipe="$PWD/recipes/dev_content"
[ -d "$recipe" ] || exit 0

if [ ! -f build/web/core/lib/Drupal/Core/Recipe/Recipe.php ]; then
  echo "[dev-content] Core recipes are not available; skipping."
  exit 0
fi

if [ -f build/web/core/profiles/standard/config/install/node.type.page.yml ]; then
  echo "[dev-content] The standard profile already ships a Page type; skipping."
  exit 0
fi

if ! make drush CMD='help recipe:apply' >/dev/null 2>&1; then
  echo "[dev-content] Drush does not provide recipe:apply; skipping."
  exit 0
fi

echo "[dev-content] Applying $recipe"
make drush CMD="recipe:apply '$recipe'"

# The recipe creates the field only when it is missing, so an existing body
# field carries no Vale settings. That is worth saying, not failing on.
if ! make drush CMD='config:get field.field.node.page.body third_party_settings.vale.enabled' 2>/dev/null | grep -q ': true$'; then
  echo "[dev-content] node.page.body is not enabled for Vale; an existing field was left alone."
fi

# The findings button needs a Basic HTML editor that uses CKEditor 5. A site
# without one keeps its formats as they are.
editor="$PWD/recipes/dev_editor"
if make drush CMD='config:get editor.editor.basic_html editor' 2>/dev/null | grep -q ': ckeditor5$'; then
  echo "[dev-content] Applying $editor"
  make drush CMD="recipe:apply '$editor'"
else
  echo "[dev-content] No Basic HTML editor that uses CKEditor 5; the findings button was not added."
fi
