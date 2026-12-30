# source video/tools/env.sh  — настройки за всички видео инструменти
export DO_NOT_TRACK=1                      # без статистика към HyperFrames
export MEDIA_PY="$HOME/.venvs/media/bin/python"
export PF_VIDEO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
export PF_LANG="${PF_LANG:-bg}"
# ffmpeg-skill чува с нашия локален модел и на български по подразбиране
export FFMPEG_SKILL_LISTENER="$MEDIA_PY $PF_VIDEO/tools/listen.py {wav} $PF_LANG"
