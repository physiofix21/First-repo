import sys,subprocess,numpy as np,time,onnxruntime as ort
i=sys.argv[1];W,H=720,1280
o=ort.SessionOptions();o.intra_op_num_threads=int(sys.argv[2]);o.inter_op_num_threads=1
s=ort.InferenceSession('/home/user/First-repo/video/tools/editing-skills/kit/models/rvm_mobilenetv3_fp32.onnx',o,providers=['CPUExecutionProvider'])
r=[np.zeros([1,1,1,1],np.float32)]*4
d=subprocess.Popen(['ffmpeg','-v','error','-i',f'seg/{i}.mp4','-vf',f'scale={W}:{H}','-f','rawvideo','-pix_fmt','rgb24','-'],stdout=subprocess.PIPE)
e=subprocess.Popen(['ffmpeg','-v','error','-y','-f','rawvideo','-pix_fmt','gray','-s',f'{W}x{H}','-r','25','-i','-','-c:v','libx264','-pix_fmt','yuv420p','-crf','10','-preset','veryfast',f'seg/m{i}.mp4'],stdin=subprocess.PIPE)
n=0;t=time.time()
def run(b):
    global r
    x=(np.frombuffer(b,np.uint8).reshape(H,W,3).astype(np.float32)/255).transpose(2,0,1)[None]
    f,p,*r=s.run(None,{'src':x,'r1i':r[0],'r2i':r[1],'r3i':r[2],'r4i':r[3],'downsample_ratio':np.array([.375],np.float32)})
    return (np.clip(p[0,0],0,1)*255).astype(np.uint8).tobytes()
while True:
    b=d.stdout.read(W*H*3)
    if len(b)<W*H*3:break
    if n==0:
        for _ in range(3): run(b)
    e.stdin.write(run(b));n+=1
e.stdin.close();e.wait();print(i,n,round(time.time()-t))
