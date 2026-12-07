#!/usr/bin/env bash
##
# Post-provision hook: install Vale on the development site.
#
# Runs the README's install steps: downloads the Vale binary with
# drush vale:install, writes the .vale.ini beside the web root, syncs the
# styles it asks for, and points settings.php at both, so the stack lints
# as soon as it is up. No-ops when DEV_VALE is 0/false/no/off, and degrades
# to a notice when the binary cannot be downloaded, such as in an offline
# build, so provisioning never fails on the network. When only the styles
# cannot be downloaded, the site still checks with Vale's built-in style.
# The current working directory is the project root.

set -eu

case "${DEV_VALE:-1}" in
  0 | false | no | off) exit 0 ;;
esac

settings="$PWD/build/web/sites/default/settings.php"
[ -f "$settings" ] || exit 0
ini="$PWD/build/.vale.ini"
binary="$PWD/build/bin/vale"

# The binary is downloaded when it is not there yet.
if [ ! -x "$binary" ]; then
  echo "[dev-vale] Installing the Vale binary"
  if ! make drush CMD='vale:install'; then
    echo "[dev-vale] Vale could not be downloaded; skipping."
    exit 0
  fi
fi

# The first line of the configuration written when the styles could not be
# synced. A later run finds it and tries the styles again.
fallback="# Vale's built-in style only: the styles could not be synced."

# The README's starting configuration. It also replaces the built-in-only
# configuration of an earlier run, so the styles are tried again.
ours=0
if [ ! -f "$ini" ] || [ "$(head -n 1 "$ini")" = "$fallback" ]; then
  echo "[dev-vale] Writing $ini"
  cat > "$ini" <<'EOF'
StylesPath = styles
Packages = Microsoft

[*]
BasedOnStyles = Vale, Microsoft
EOF
  ours=1
fi

# The styles the configuration asks for; the Microsoft package is the sign
# the sync completed rather than left a partial directory. When the sync
# fails, the configuration written here falls back to Vale's built-in
# style, which needs no download. A configuration someone else wrote is
# left alone.
if [ ! -d "$PWD/build/styles/Microsoft" ]; then
  echo "[dev-vale] Syncing the styles"
  if ! (cd "$PWD/build" && ./bin/vale sync); then
    if [ "$ours" = 1 ]; then
      echo "[dev-vale] The styles could not be synced; checking with Vale's built-in style until a later provision syncs them."
      mkdir -p "$PWD/build/styles"
      cat > "$ini" <<EOF
$fallback
StylesPath = styles

[*]
BasedOnStyles = Vale
EOF
    else
      echo "[dev-vale] The styles could not be synced; $ini may ask for styles that are missing."
    fi
  fi
fi

# Point the site at both. settings.php is read-only on a provisioned site,
# so it is made writable, and read-only again after. Either setting may
# already be there; each is only appended when missing.
if ! grep -q "vale_binary" "$settings" || ! grep -q "vale_config" "$settings"; then
  echo "[dev-vale] Wiring \$settings in settings.php"
  readonly=0
  [ -w "$settings" ] || { readonly=1; chmod u+w "$settings"; }
  if ! grep -q "vale_binary" "$settings"; then
    cat >> "$settings" <<'EOF'

$settings['vale_binary'] = $app_root . '/../bin/vale';
EOF
  fi
  if ! grep -q "vale_config" "$settings"; then
    cat >> "$settings" <<'EOF'
$settings['vale_config'] = $app_root . '/../.vale.ini';
EOF
  fi
  [ "$readonly" = 0 ] || chmod a-w "$settings"
fi

make drush CMD='cr' >/dev/null
echo "[dev-vale] Vale ready. Run 'drush vale:status' to see it."
