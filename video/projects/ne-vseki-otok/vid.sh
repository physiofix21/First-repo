# градирани клипове 1080x1920 за сцени 3–5, изрязване на човека
L=$(ls /root/.claude/plugins/synced/*/physiofix-reel-styles/skills/physiofix-reel-styles/luts/PhysioFix_kabinet.cube)
cp "$L" k.cube
python3 - <<'P' > segs.txt
import edl
for i,x in enumerate(edl.tl()[0]):
    if x['clip']: print(i,x['clip'],round(x['src']-edl.OFF[x['clip']],4),x['n'])
P
cat segs.txt
while read i c s n; do (ffmpeg -nostdin -v error -y -ss $s -i ../tfh/v$c.mp4 -an -vf "fps=25,lut3d=k.cube" -frames:v $n -c:v libx264 -crf 15 -preset fast seg/$i.mp4
 ~/.venvs/media/bin/python /home/user/First-repo/video/tools/editing-skills/kit/cutout.py seg/$i.mp4 seg/$i.webm | tail -1) & done < segs.txt; wait; echo READY
