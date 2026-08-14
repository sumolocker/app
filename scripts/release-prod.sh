#!/usr/bin/env bash
# Pull GitHub into /data/sumolocker, rebuild deps/assets, restart.
# Build tools come from shell.nix; composer/npm run as sumolocker so they can write $DEST.
set -euo pipefail
DEST=/data/sumolocker
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

sudo systemctl stop sumolocker
sudo -u sumolocker git -C "$DEST" pull --ff-only

DEV_PATH="$(nix-shell "$ROOT/shell.nix" --run 'printf %s "$PATH"')"
sudo -u sumolocker env PATH="$DEV_PATH" HOME="$DEST" DEST="$DEST" bash -c '
  set -euo pipefail
  cd "$DEST"
  composer install --no-dev --no-interaction
  npm ci
  npm run build
'

sudo systemctl start sumolocker
