W=720;H=1280
one(){ ffmpeg -nostdin -v error -y -i seg/$1.mp4 -i seg/m$1.mp4 -filter_complex "[0:v]scale=$W:$H,format=yuv420p,setsar=1[a];[1:v]scale=$W:$H,format=yuv420p,setsar=1[b];[a][b]vstack,fps=25" -frames:v $2 -c:v libx264 -crf 12 -preset veryfast seg/st$1.mp4; }
one 8 276 & one 9 100 & one 10 87 & one 11 74 & wait
ffmpeg -v error -y -f lavfi -i color=0x16351F:s=${W}x$((H*2)):r=25 -frames:v 371 -pix_fmt yuv420p -c:v libx264 -crf 12 seg/st0.mp4
printf "file 'st0.mp4'\nfile 'st8.mp4'\nfile 'st9.mp4'\nfile 'st10.mp4'\nfile 'st11.mp4'\n" > seg/l.txt
ffmpeg -v error -y -f concat -safe 0 -i seg/l.txt -i voice.wav -vf "tpad=stop_mode=clone:stop_duration=2.4" -c:v libx264 -crf 25 -preset slow -g 13 -pix_fmt yuv420p -c:a aac -b:a 128k -t 38.6 -movflags +faststart stage.mp4
ffprobe -v error -show_entries stream=codec_name,width,height,nb_frames,duration -of compact stage.mp4; ls -la stage.mp4
