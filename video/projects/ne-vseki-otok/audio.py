import wave,array,edl
w=wave.open('../tfh/cut/full48.wav');sr=48000;out=array.array('h')
o,f=edl.tl()
for x in o:
    n=x['n']*sr//25;w.setpos(int(x['src']*sr));a=array.array('h',w.readframes(n))
    if x['src']==210.22: a=array.array('h',[int(v*2) for v in a])
    k=int(.008*sr)
    for i in range(k): a[i]=int(a[i]*i/k);a[-1-i]=int(a[-1-i]*i/k)
    out.extend(a)
out.extend([0]*int(sr*2.4))
v=wave.open('voice_raw.wav','wb');v.setnchannels(1);v.setsampwidth(2);v.setframerate(sr);v.writeframes(out.tobytes())
