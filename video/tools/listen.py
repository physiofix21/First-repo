#!/usr/bin/env python3
"""Разпознаване на реч само на тази машина (openai-whisper). Нищо не се качва.

    listen.py <видео или звук> [език|auto] [--out файл.json] [--model име]

Печата {"language", "text", "segments", "words", "duration", "model"}, времената са в секунди.
Ползват го ffmpeg-skill (FFMPEG_SKILL_LISTENER) и video/tools/editing-skills/kit/transcribe.py.
Модел: --model или PF_WHISPER_MODEL; иначе най-точният, който вече е свален.
"""
import argparse, json, os, sys, warnings

warnings.filterwarnings("ignore")
CACHE = os.path.expanduser("~/.cache/whisper")


def pick():
    for name in ("large-v3", "large-v3-turbo", "medium", "small", "base"):
        if os.path.exists(f"{CACHE}/{name}.pt"):
            return name
    return "base"


ap = argparse.ArgumentParser()
ap.add_argument("media")
ap.add_argument("language", nargs="?", default="bg")
ap.add_argument("--out")
ap.add_argument("--model", default=os.environ.get("PF_WHISPER_MODEL"))
a = ap.parse_args()

import whisper

name = a.model or pick()
model = whisper.load_model(name, device="cpu")
r = model.transcribe(a.media, language=None if a.language == "auto" else a.language, word_timestamps=True,
                     fp16=False, condition_on_previous_text=False, verbose=None)
segs = [dict(start=round(s["start"], 3), end=round(s["end"], 3), text=s["text"]) for s in r["segments"]]
words = [dict(word=w["word"].strip(), start=round(float(w["start"]), 3), end=round(float(w["end"]), 3),
              probability=round(float(w["probability"]), 3)) for s in r["segments"] for w in s["words"]]
data = json.dumps(dict(language=r["language"], text=r["text"].strip(), segments=segs, words=words,
                       duration=len(whisper.load_audio(a.media)) / 16000, model=name), ensure_ascii=False)
if a.out:
    open(a.out, "w", encoding="utf-8").write(data)
    print(f"{a.out}: {len(words)} думи, модел {name}", file=sys.stderr)
else:
    print(data)
