#!/usr/bin/env python3
"""Transcribe a clip on this machine (PhysioFix change: the original sent the audio to Groq).

    python kit/transcribe.py <video> [--out file.json] [--language bg]

Writes <video dir>/<stem>.transcript.json (segments + words, seconds from the start) through video/tools/listen.py.
"""
import argparse
import json
import os
import subprocess
import sys
from pathlib import Path

LISTEN = Path(__file__).resolve().parents[2] / 'listen.py'
MEDIA_PY = os.environ.get('MEDIA_PY') or os.path.expanduser('~/.venvs/media/bin/python')


def transcribe(video, out=None, language=None):
    video = Path(video).resolve()
    out = Path(out) if out else video.with_name(video.stem + '.transcript.json')
    subprocess.run([MEDIA_PY, str(LISTEN), str(video), language or os.environ.get('PF_LANG', 'bg'), '--out', str(out)], check=True)
    return out


if __name__ == '__main__':
    ap = argparse.ArgumentParser()
    ap.add_argument('video')
    ap.add_argument('--out')
    ap.add_argument('--language')
    a = ap.parse_args()
    d = json.loads(transcribe(a.video, a.out, a.language).read_text())
    for s in d['segments']:
        print(f'{s["start"]:7.2f}-{s["end"]:7.2f}  {s["text"].strip()}')
