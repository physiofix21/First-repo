# Инструменти

`install.sh` слага всичко на чиста машина, `env.sh` настройва сесията. `--light` пропуска точния модел (3 GB). На чиста машина отнема около 2 минути. Средата „First-repo“ в claude.ai го пуска сама при нова машина, ако файлът е в клона, от който тръгва сесията.

| Инструмент | Версия | Лиценз | Къде е |
|---|---|---|---|
| HyperFrames | през `npx` | Apache 2.0 | skills в `.claude/skills/` |
| Kinocut | 2.6.1 | Apache 2.0 | `.mcp.json`, стартира се сам |
| ffmpeg-skill | 5.6.6 | MIT | npm |
| Ghost Editor | `ec1047b` | MIT | `~/.claude/skills/ghost-editor` |
| Agent Video Toolkit (`qc.py`) | `1994e81` | MIT | `~/agent-video-toolkit` |
| claude-editing-skills | виж `editing-skills/UPSTREAM-COMMIT` | MIT | в хранилището, [styles.md](styles.md) |
| Whisper large-v3 | 20250625 | MIT | `~/.venvs/media`, `~/.cache/whisper` |
| Remotion | само skills | платен над 3 души | **не се ползва** |

## Команди
```bash
source video/tools/env.sh
ffmpeg-skill edit вход.mp4 -o изход.mp4 --for reels --no-pauses --lufs -14
$MEDIA_PY video/tools/listen.py вход.mp4 bg --out вход.transcript.json
npx -y hyperframes check && npx -y hyperframes render
```

## Известни проблеми
- **large-v3 е бавен:** около минута за 8 секунди звук с 4 ядра, част от нея е зареждане на модела. Дълъг запис пускай на заден план.
- `--no-ums` на ffmpeg-skill иска негов модел от Hugging Face, а мрежата на средата го спира. `--no-pauses` работи.
- Ghost Editor е правен за Mac. На Linux пробният рендер мина (42 сек. видео за 113 сек. в качество чернова); български и реални кадри не са пробвани. Без Gemini ключ отбелязва допълнителните кадри като непроверени: гледай ги сам.
- Ghost Editor носи и skill за публикуване през Zernio. `install.sh` не го включва.
- `video-quality-check` на Kinocut не завърши за минута. Ползвай `qc.py`.
- Не пускай няколко рендера едновременно: четирите ядра се делят и всички се бавят.
- Машината е временна. Каквото не е качено в git, изчезва.
