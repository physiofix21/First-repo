#!/usr/bin/env bash
# Инсталира инструментите за видео на чиста машина. Може да се пуска многократно: прескача готовото.
#   bash video/tools/install.sh            всичко, с точния модел за български (~3 GB)
#   bash video/tools/install.sh --light    без точния модел; ползва "base" само за проби
# Не иска ключове, не праща медия никъде и не свързва нищо за публикуване.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
V="$HOME/.venvs/media"; LOGS="$(mktemp -d)"; FAIL=0
export DO_NOT_TRACK=1
GHOST=ec1047b07e37a4a292b13f73a548fa1e11c7838c
TOOLKIT=1994e814cfc50ca3c69bcce6d0a599d8b3272db7

job() { local n="$1"; shift; if "$@" >"$LOGS/$n" 2>&1; then echo "ok     $n"; else echo "ГРЕШКА $n"; tail -n 6 "$LOGS/$n"; return 1; fi; }
checkout() { # <url> <папка> <commit>
  [ "$(git -C "$2" rev-parse HEAD 2>/dev/null)" = "$3" ] && return 0
  [ -e "$2" ] && { echo "$2 вече съществува с друга версия; не го пипам"; return 0; }
  mkdir -p "$2" && git -C "$2" init -q && git -C "$2" remote add origin "$1" \
    && git -C "$2" fetch -q --depth 1 origin "$3" && git -C "$2" checkout -q FETCH_HEAD; }
system() { command -v ffmpeg >/dev/null || { apt-get update -q && apt-get install -y -q ffmpeg; }; }
python_env() { [ -x "$V/bin/python" ] || uv venv -q "$V" || return 1
  uv pip install -q --python "$V/bin/python" torch==2.16.0 openai-whisper==20250625 opencv-python==5.1.0.95 \
    numpy==2.5.5 pillow==13.0.0 onnxruntime==1.32.0 && mkdir -p "$HOME/.local/bin" && ln -sfn "$V/bin/whisper" "$HOME/.local/bin/whisper"; }
model() { "$V/bin/python" -c "import whisper,os;whisper._download(whisper._MODELS['$1'],os.path.expanduser('~/.cache/whisper'),False)"; }
ffskill() { [ "$(ffmpeg-skill --version 2>/dev/null)" = "ffmpeg-skill 5.6.6" ] || npm i -g ffmpeg-skill@5.6.6; }
ghost() { checkout https://github.com/kurbaitaev/ghost-editor "$HOME/.claude/skills/ghost-editor" $GHOST \
  && python3 "$HOME/.claude/skills/ghost-editor/scripts/library_restore.py" --sfx-only; }
toolkit() { checkout https://github.com/digitalsamba/agent-video-toolkit "$HOME/agent-video-toolkit" $TOOLKIT; }
styles() { bash "$HERE/editing-skills/kit/setup.sh" --cutout; }

job ffmpeg system || FAIL=1
job python python_env & P=$!
job ffmpeg-skill ffskill & A=$!
job ghost-editor ghost & B=$!
job qc toolkit & C=$!
wait $P || FAIL=1
if [ "${1:-}" = "--light" ]; then job model-base model base & else job model-large-v3 model large-v3 & fi
D=$!
job styles styles & S=$!
for p in $A $B $C $D $S; do wait $p || FAIL=1; done
[ $FAIL = 0 ] && echo "Готово. Преди работа: source video/tools/env.sh" || echo "Има грешки по-горе; останалото е инсталирано."
exit $FAIL
