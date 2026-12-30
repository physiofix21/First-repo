# Временни звуци за аниматика: синтезирани, без чужди файлове. python3 make_audio.py
import numpy as np, wave
SR=48000; D=43; m=np.zeros(SR*D); rng=np.random.default_rng(7)
def put(t,x):
    i=int(t*SR); x=x[:len(m)-i]; m[i:i+len(x)]+=x
def tone(f,d,v,to=None,sq=False):
    n=int(d*SR); fr=np.geomspace(f,to or f,n); s=np.sin(2*np.pi*np.cumsum(fr)/SR)
    if sq: s=np.tanh(3*s)
    return v*s*np.minimum(1,np.arange(n)/(.008*SR))*np.exp(-5*np.arange(n)/n)
def noise(d,v,k):
    n=int(d*SR); x=np.convolve(rng.standard_normal(n),np.ones(k)/k**.5,'same'); return v*x*np.sin(np.pi*np.arange(n)/n)**2
def ev(t,k):
    if k=='thud': put(t,tone(130,.25,.6,50)); put(t,noise(.12,.1,20))
    if k=='soft': put(t,tone(440,.5,.12))
    if k=='tick': put(t,tone(1600,.05,.14,sq=True)); put(t+.5,tone(1200,.05,.11,sq=True))
    if k=='cloth': put(t,noise(.45,.07,24))
    if k=='pop': put(t,tone(420,.13,.3,820))
    if k=='low': put(t,tone(196,.8,.28))
    if k=='step': put(t,tone(110,.1,.3,60)); put(t,noise(.06,.05,6))
    if k=='sign': put(t,tone(659.3,.55,.26)); put(t+.25,tone(987.8,.8,.26))
for t,k in [(.65,'thud'),(1.9,'soft'),(3.1,'tick'),(5.4,'tick'),(7.7,'tick'),(10.3,'cloth'),(12.1,'cloth'),(16.4,'soft'),(21.7,'pop'),(25,'soft'),(28.6,'pop'),(30.2,'pop'),(31.8,'pop'),(34.3,'low'),(36.6,'cloth'),(38.2,'step'),(38.85,'step'),(39.5,'step'),(40.6,'sign')]: ev(t,k)
# Тиха подложка в сцени 5 и 7; спира в сцена 6
def pad(a,b,ch):
    n=int((b-a)*SR); x=np.arange(n)/SR; e=np.minimum(1,np.minimum(x/1.2,(b-a-x)/1.0)); put(a,.022*e*sum(np.sin(2*np.pi*f*x+i)+.5*np.sin(2*np.pi*f*1.003*x) for i,f in enumerate(ch)))
pad(18,28,[164.8,207.7,246.9,329.6]); pad(36,43,[164.8,246.9,329.6,415.3])
m*=.7/np.abs(m).max(); w=wave.open('assets/audio/mix.wav','wb'); w.setparams((1,2,SR,0,'NONE','')); w.writeframes((m*32767).astype('<i2').tobytes())
