#!/usr/bin/env bash
# PhysioFix: everything is installed by video/tools/install.sh; this only links its Python as kit/.venv.
set -euo pipefail
KIT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
[ -x "$HOME/.venvs/media/bin/python" ] || bash "$KIT/../../install.sh"
ln -sfn "$HOME/.venvs/media" "$KIT/.venv"
if [ "${1:-}" = "--cutout" ]; then
  "$KIT/.venv/bin/python" -c "import sys; sys.path.insert(0, '$KIT'); import cutout; cutout.model_path('mobilenetv3')"
fi
echo "ready: $KIT/.venv/bin/python"
