// „Не всеки оток“: слоеве върху кадъра, 1080x1920. Всичко е функция само на времето t.
// behind(t,st) е зад човека, front(t,st) е пред него, zoom(t,st) е мащабът на кадъра.
const G='#16351F',G2='#1f4a2b',O='#EB6F04',O2='#ff9a3d',C='#F6F1E8',N='#0B120E',SK='#e2b08d',SK2='#c98f6b';
const cl=(v,a=0,b=1)=>Math.max(a,Math.min(b,v)),lin=(t,a,b)=>cl((t-a)/(b-a));
const ez=(t,a,b)=>{const u=lin(t,a,b);return u*u*(3-2*u)};
const out=(t,a,b)=>1-(1-lin(t,a,b))**3;
const back=(t,a,b)=>{const u=lin(t,a,b)-1;return 1+2.2*u*u*u+1.2*u*u};
const mix=(a,b,u)=>a+(b-a)*u;
const hex=(a,b,u)=>'#'+[1,3,5].map(i=>Math.round(mix(parseInt(a.slice(i,i+2),16),parseInt(b.slice(i,i+2),16),cl(u))).toString(16).padStart(2,'0')).join('');
const esc=s=>String(s).replace(/[&<>"']/g,c=>'&#'+c.charCodeAt(0)+';');
const op=(o,c)=>o<=0?'':o>=1?c:`<g opacity="${o.toFixed(3)}">${c}</g>`;
const g=(x,y,s,c,r=0)=>`<g transform="translate(${x} ${y}) rotate(${r}) scale(${s})">${c}</g>`;
const R=(x,y,w,h,f,r=0,e='')=>`<rect x="${x}" y="${y}" width="${w}" height="${h}" fill="${f}" rx="${r}" ${e}/>`;
const P=(d,s,w,e='')=>`<path d="${d}" stroke="${s}" stroke-width="${w}" fill="none" stroke-linecap="round" stroke-linejoin="round" ${e}/>`;
const T=(x,y,s,t,f=C,e='')=>`<text x="${x}" y="${y}" text-anchor="middle" font-family="Montserrat,sans-serif" font-weight="900" font-size="${s}" fill="${f}" ${e}>${esc(t)}</text>`;
const M=(x,y,s,t,f=C,e='')=>`<text x="${x}" y="${y}" text-anchor="middle" font-family="Manrope,sans-serif" font-weight="800" font-size="${s}" fill="${f}" ${e}>${esc(t)}</text>`;
const pop=(t,a,x,y,c,s=1,b=1e9)=>t<a||t>b+.2?'':op(Math.min(lin(t,a,a+.12),1-lin(t,b,b+.2)),g(x,y,s*back(t,a,a+.36),c));

const DEFS=`<defs><radialGradient id="bg" cx=".5" cy=".42" r=".75"><stop offset="0" stop-color="#285c37"/><stop offset=".55" stop-color="${G}"/><stop offset="1" stop-color="${N}"/></radialGradient>
<linearGradient id="skin" x1="0" x2="1"><stop offset="0" stop-color="#b97d5b"/><stop offset=".28" stop-color="${SK}"/><stop offset=".62" stop-color="#eec3a3"/><stop offset="1" stop-color="#c08562"/></linearGradient>
<linearGradient id="top" x1="0" y1="0" x2="0" y2="1"><stop offset=".3" stop-color="${N}" stop-opacity=".78"/><stop offset="1" stop-color="${N}" stop-opacity="0"/></linearGradient>
<radialGradient id="hot"><stop offset="0" stop-color="#d9301a" stop-opacity=".85"/><stop offset="1" stop-color="#d9301a" stop-opacity="0"/></radialGradient>
<linearGradient id="sock" x1="0" x2="1"><stop offset="0" stop-color="#cfc7b6"/><stop offset=".45" stop-color="${C}"/><stop offset="1" stop-color="#bdb4a1"/></linearGradient>
<linearGradient id="card" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#ece4d5"/></linearGradient>
<filter id="sh" x="-30%" y="-30%" width="160%" height="170%"><feDropShadow dx="0" dy="14" stdDeviation="18" flood-color="#0B120E" flood-opacity=".38"/></filter></defs>`;

// Крак отстрани. s: колко е подут (0–1), m: дълбочина на следата от чорап, k: зачервяване
const legPath=(s,m)=>{const b=s*46,d=m*20;return `M470 -700 L418 120 C392 340 ${392-b*.4} 520 ${408-b} 700 C${412-b} 742 ${424-b+d} 748 ${424-b+d} 772 C${424-b+d} 796 ${410-b} 802 ${408-b*1.1} 850 C${404-b*1.2} 950 ${402-b*.9} 1010 ${388-b*.5} 1066 C372 1120 380 1176 440 1186 L860 1190 C934 1190 948 1138 896 1108 C${820} ${1070-b*.7} ${742+b*.3} ${1050-b*1.2} ${684+b*.7} ${968-b*.3} C${658+b} 924 ${640+b*1.1} 880 ${638+b} 830 C${637+b} 800 ${624+b-d} 796 ${624+b-d} 772 C${624+b-d} 748 ${640+b} 742 ${646+b} 700 C${664+b*.6} 560 712 380 700 120 L700 -700 Z`};
const leg=(s,m,k=0,pulse=0)=>`<ellipse cx="640" cy="1206" rx="330" ry="26" fill="#000" opacity=".28"/><path d="${legPath(s,m)}" fill="url(#skin)"/>`+
 (m>0?op(m,P(`M${430-s*46+m*20} 772 Q530 ${796} ${620+s*46-m*20} 772`,'#a5654a',9)+P(`M${436-s*46+m*20} 786 Q530 ${810} ${614+s*46-m*20} 786`,'#f3cdb1',4)):'')+
 P('M806 1112q10 26 4 52M842 1122q10 22 4 44M874 1136q8 16 2 32','#b97d5b',4)+P('M470 1040q26 30 62 14','#b97d5b',5,'opacity=".6"')+
 (k>0?`<g clip-path="url(#lc)"><ellipse cx="545" cy="900" rx="${230+18*pulse}" ry="${260+18*pulse}" fill="url(#hot)" opacity="${k}"/></g><clipPath id="lc"><path d="${legPath(s,m)}"/></clipPath>`:'');
// Чорап: y е горният му край; колкото по-долу, толкова повече гънки
const sock=(y,s)=>{const b=s*46,u=lin(y,772,1010);const L=mix(400,384,u)-b*(1-u*.4)-10,Rr=mix(650,712,u)+b*(1-u*.3)+10;
 return `<path d="M${L} ${y} C${L-6} ${mix(960,1040,u)} 356 1080 366 1140 C370 1196 420 1204 450 1204 L870 1206 C960 1206 964 1130 900 1096 C826 1060 ${Rr+30} ${mix(1010,1060,u)} ${Rr} ${y} Z" fill="url(#sock)"/>`+
 [.0,.33,.66].map(i=>op(u,P(`M${L+4} ${y+70+i*110} Q540 ${y+104+i*110} ${Rr+10+i*40} ${y+62+i*104}`,'#b3a994',7))).join('')+
 R(L-10,y-30,Rr-L+20,58,O,22)+[...Array(9)].map((_,i)=>P(`M${L+14+i*(Rr-L-28)/8} ${y-18}v34`,'#c65c00',5)).join('')};
const scene=c=>R(0,0,1080,1920,'url(#bg)')+c;
const drop=(x,y,s,f=O2)=>g(x,y,s,`<path d="M0-60C26-20 40 0 40 24A40 40 0 0 1-40 24C-40 0-26-20 0-60Z" fill="${f}"/><path d="M-20 26a20 20 0 0 0 16 18" stroke="#fff" stroke-width="7" fill="none" stroke-linecap="round" opacity=".7"/>`);

const heart=(t,s=1)=>{const p=(t*1.25)%1,b=1+.1*Math.exp(-((p-.1)**2)/.004)+.06*Math.exp(-((p-.32)**2)/.004);return g(0,0,s*b,`<path d="M0 96C-130 10-118-92-52-96C-20-98 0-70 0-54C0-70 20-98 52-96C118-92 130 10 0 96Z" fill="#d8391f"/><path d="M-66-62q-28 14-20 52" stroke="#ffb7a3" stroke-width="12" fill="none" stroke-linecap="round"/><path d="M8-70C4-120 36-134 62-122M-14-74C-20-118-44-128-62-120" stroke="#a52813" stroke-width="20" fill="none" stroke-linecap="round"/>`)};
const thyroid=(s=1)=>g(0,0,s,`<rect x="-26" y="-112" width="52" height="220" rx="24" fill="#d9e2dc"/>${[-86,-54,-22,10,42,74].map(y=>P(`M-20 ${y}h40`,'#a9bbb0',8)).join('')}<path d="M0 22C-24 10-40-10-50-56C-60-96-104-84-106-30C-108 36-70 84-34 66C-14 56-8 48 0 48C8 48 14 56 34 66C70 84 108 36 106-30C104-84 60-96 50-56C40-10 24 10 0 22Z" fill="${O}"/><path d="M-84-36q-6 44 22 70M84-36q4 24-4 44" stroke="#ffc48c" stroke-width="10" fill="none" stroke-linecap="round"/>`);
const qm=(s=1)=>g(0,0,s,P('M-46-40C-46-104 50-104 50-40C50 4 0 4 0 48',G,34)+`<circle cx="0" cy="98" r="21" fill="${O}"/>`);
const therm=(u,s=1)=>g(0,0,s,`<rect x="-34" y="-130" width="68" height="220" rx="34" fill="#fff"/><circle cy="96" r="56" fill="#fff"/><circle cy="96" r="38" fill="#d8391f"/><rect x="-14" y="${84-180*u}" width="28" height="${180*u}" rx="14" fill="#d8391f"/>${[-90,-56,-22,12].map(y=>P(`M46 ${y}h20`,'#8fa394',8)).join('')}`);
const bolt=(s=1)=>g(0,0,s,`<path d="M18-110L-62 14H-8L-26 112L64-24H8Z" fill="${O}"/>`);
const red=(s=1,p=0)=>g(0,0,s,`<circle r="${92+8*p}" fill="#d8391f" opacity=".25"/><circle r="66" fill="#d8391f" opacity=".5"/><circle r="38" fill="#d8391f"/>`);
const cross=(s=1)=>g(0,0,s,`<circle r="156" fill="#fff"/><circle r="138" fill="${O}"/><path d="M-30-88h60v58h58v60h-58v58h-60v-58h-58v-60h58z" fill="#fff"/>`);
const tile=(c,w=300,h=300)=>`<g filter="url(#sh)">${R(-w/2,-h/2,w,h,'url(#card)',54)}</g>${c}`;
const tick=(t,a,s=1)=>g(0,0,s,`<circle r="46" fill="${O}"/>`+P('M-20 2L-5 18L22-16','#fff',13,`pathLength="1" stroke-dasharray="1" stroke-dashoffset="${1-out(t,a,a+.25)}"`));
const logo=(x,y,s=1)=>g(x,y,s,`<g filter="url(#sh)">${R(-290,-104,580,208,C,44)}</g><image href="logo.png" x="-240" y="-81" width="480" height="162"/>`);
const pill=(t,x,y,s=1)=>g(x,y,s*(1+.03*Math.sin(t*6)),`<g filter="url(#sh)">${R(-270,-72,540,144,O,72)}</g>`+T(0,24,66,'Запиши час','#1a0d00'));

const SC=[
{n:'Изненадата',a:0,b:3.04,say:'Не всяко подуване е просто задържане на течност.',role:'Хук: въпросът, който държи зрителя',why:'Поглед право в камерата от първия кадър, а до него позната гледка: следата от чорап вечер. Думите веднага я разколебават.',o:[
 ['Терапевтът и следата','Той го казва в лицето ти, а зад рамото му чорапът се смъква и оставя следа.','шумолене на плат, тих удар'],
 ['Само чорапът','Рисуван крак на цял екран: чорапът слиза бавно и остава дълбока следа.','шумолене на плат, тих удар'],
 ['Следа от пръст','Пръст натиска подутия глезен и вдлъбнатината остава. По-медицинско и по-тихо.','мек натиск']]},
{n:'Кога не се чака',a:3.04,b:12.56,say:'Болка, зачервяване, температура',role:'Доказателство: най-важното предупреждение',why:'Това е най-полезното във видеото. Трите знака излизат точно на думите, за да се запомнят и без звук.',o:[
 ['Знаците зад него','Болка, зачервяване и температура изскачат около терапевта. После фонът почервенява и „СПЕШНО“ застава зад главата му.','три меки тона, нисък тон'],
 ['Знаците върху крака','Рисуван крак: болката пулсира, кожата се зачервява, термометърът се качва. После медицинският знак изпълва екрана.','пулс, три меки тона, нисък тон'],
 ['Три карти','Три големи карти се подреждат една под друга. Лесно се прави снимка на екрана.','три щраквания, нисък тон']]},
{n:'Каква е причината',a:12.56,b:24.04,say:'Сърце, ендокринна система или друго',role:'Терапевтът обяснява',why:'Първо чисто лице, за да му повярваме. Причините изскачат зад него чак когато ги назовава.',o:[
 ['Причините са зад него','Сърцето, щитовидната жлеза и въпросът се появяват зад гърба му, в пространството на кабинета.','удар на сърце, два меки тона'],
 ['Екран на две','Горе голяма анимация, долу терапевтът. Най-ясно, но лицето става по-малко.','плъзгане, меки тонове'],
 ['Само той','Без графики, кадърът се приближава на всяка причина. Най-спокойно, но се гледа по-трудно без звук.','без ефекти']]},
{n:'Обратът',a:24.04,b:31.52,say:'Не винаги мануалният лимфен дренаж е решението',role:'Силният момент',why:'Клиника, която прави лимфен дренаж, казва, че той не винаги е решението. Тук всичко утихва, за да се чуе.',o:[
 ['„Не винаги“ зад него','Двете думи застават огромни зад главата му. После кадърът рязко се приближава и остава само погледът.','тишина, един нисък удар'],
 ['Картата се обръща','Карта „Лимфен дренаж“ се обръща и отзад пише „Първо: оценка“. По-игриво.','хартия, щракване'],
 ['Чисто лице','Само бавно приближаване и субтитри. Най-искрено, цялата тежест е върху погледа.','тишина']]},
{n:'Следващата стъпка',a:31.52,b:36.76,say:'За консултация може да се свържете с нас.',role:'Покана',why:'Връщаме се към крака от началото. Подуването си е там, нищо не обещаваме, но вече има следваща стъпка.',o:[
 ['Обратно при крака','Терапевтът кани, после виждаме същия крак и до него „Запиши час“.','стъпка, звуков подпис'],
 ['Терапевтът остава','Кадърът застива върху него, а бутонът и логото излизат отдолу.','щракване, звуков подпис'],
 ['Чиста крайна карта','Лого, бутон и нищо друго. Най-кратко и най-рекламно.','звуков подпис']]}];
const DUR=36.76,SH=[0,0,2.28,1.84,1.84]; // SH: рисунките по сцени са писани с тези отмествания
// сцена, начало, край, текст. *звезди* = оранжево
const SUB=[[0,0,1.05,'Не *всяко* подуване'],[0,1.05,1.7,'е просто'],[0,1.7,3.0,'задържане на *течност*.'],
[1,3.06,4.42,'Ако подуването'],[1,4.42,6.38,'е съпроводено с'],[1,6.4,7.26,'*болка*,'],[1,7.28,8.42,'*зачервяване*,'],[1,8.44,10.1,'вдигане на *температура*,'],[1,10.12,11.3,'трябва да се потърси'],[1,11.3,12.34,'*медицинска помощ*.'],
[2,12.36,14.06,'При продължителни оплаквания'],[2,14.11,15.06,'много е важно'],[2,15.06,16.91,'*причината* да бъде изяснена.'],[2,16.96,18.21,'Дали става въпрос за'],[2,18.21,19.51,'*сърдечно-съдов* проблем,'],[2,19.56,21.56,'или *ендокринологичен* проблем,'],[2,21.56,22.96,'или някакъв друг'],[2,22.96,24.0,'тип проблем.'],
[3,24.06,25.28,'Затова *не винаги*'],[3,25.28,26.88,'мануалният лимфен дренаж'],[3,26.88,28.0,'е решението.'],[3,28.06,29.28,'Важна е първоначалната'],[3,29.28,31.46,'*оценка и консултация*.'],
[4,31.56,33.06,'За консултация може'],[4,33.06,34.46,'да се *свържете с нас*.']];
const DEF=()=>({pick:SC.map(()=>0),cap:0,extra:true,name:'',subs:SUB.map(s=>s[3]),notes:SC.map(()=>''),done:false,at:0});
const si=t=>{const i=SC.findIndex(s=>t<s.b);return i<0?SC.length-1:i};

// мащаб и положение на кадъра: [мащаб, център x, център y]
function zoom(t,st){const i=si(t),k=st.pick[i];t+=SH[i];
 if(i==0&&k==0)return[mix(1.05,1.12,lin(t,0,3.04)),500,840];
 if(i==1&&k==0)return t<5.8?[mix(1.12,1.17,lin(t,3.04,5.8)),490,800]:t<10.12?[mix(1.0,1.04,lin(t,5.8,10.12)),500,860]:[mix(1.14,1.2,lin(t,10.12,12.56)),490,800];
 if(i==2){if(k==1)return[1,540,960];if(k==2){const z=t<19.4?mix(1.12,1.18,lin(t,14.84,19.4)):t<22.2?1.32:t<23.75?1.46:1.6;return[z,540,mix(860,800,z-1)]}
  return t<19.4?[mix(1.22,1.3,lin(t,14.84,19.4)),540,860]:[mix(1.0,1.04,lin(t,19.4,25.88)),540,960]}
 if(i==3){if(t<29.88)return k==0?[mix(1.0,1.07,lin(t,25.88,29.88)),540,900]:[mix(1.08,1.22,lin(t,25.88,29.88)),540,820];return k==1?[1.12,540,860]:[mix(1.3,1.36,lin(t,29.88,33.36)),540,800]}
 if(i==4)return[mix(1.04,1.1,lin(t,33.36,36.3)),540,860];
 return[1,540,960]}

function behind(t,st){const i=si(t),k=st.pick[i];t+=SH[i];let c='';
 if(i==0&&k==0)c=op(.25*ez(t,.1,.6),R(0,0,1080,1920,N))+pop(t,.12,800,540,`<g filter="url(#sh)">${R(-172,-292,344,584,C,50)}</g><clipPath id="lt"><rect x="-160" y="-280" width="320" height="560" rx="40"/></clipPath><g clip-path="url(#lt)">${R(-160,-280,320,560,'url(#bg)')}${g(-300,-390,.46,leg(.55,1)+sock(mix(772,1000,ez(t,.5,1.75)),.55))}</g>`);
 if(i==1&&k==0){const p=.5+.5*Math.sin(t*7),L=(a,x,y,ic,r)=>pop(t,a,x,y,g(0,0,1,tile(ic,260,260),r+1.5*Math.sin(t*1.6+x)),1,10);
  c=op(.38*ez(t,6,6.5),R(0,0,1080,1920,N))+L(6.42,205,560,bolt(1),-6)+L(7.3,500,300,red(1.05,p),0)+L(8.72,810,560,therm(ez(t,8.82,9.9),.86),6);
  if(t>=10.12)c=op(.86*ez(t,10.12,10.4),R(0,0,1080,1920,'#8f1f12'))+op(lin(t,10.2,10.32),g(490,0,mix(1.15,1,out(t,10.2,10.6)),T(0,405,160,'СПЕШНО',C)))}
 if(i==2&&k==0){const L=(a,x,y,ic,r)=>pop(t,a,x,y,g(0,0,1,tile(ic,290,290),r+1.5*Math.sin(t*1.6+x)));
  c=op(.0+.42*ez(t,19.4,20),R(0,0,1080,1920,N))+L(20.55,225,520,heart(t,1.12),-6)+L(22.2,855,520,thyroid(1.0),6)+L(23.9,540,330,qm(1.0),0)}
 if(i==3&&k==0&&t<29.88){const u=out(t,26.35,26.75);c=op(.35*ez(t,26.2,27),R(0,0,1080,1920,N))+op(lin(t,26.35,26.5),g(540,0,mix(1.18,1,u),T(0,440,236,'НЕ',C)+T(0,668,206,'ВИНАГИ',O)))}
 return c}

function card(t,y,a,ic,txt){const u=out(t,a,a+.35);return t<a?'':op(lin(t,a,a+.12),g(mix(1240,540,u),y,1,`<g filter="url(#sh)">${R(-420,-120,840,240,'url(#card)',48)}</g>`+g(-280,0,.72,ic)+`<text x="-130" y="24" font-family="Montserrat,sans-serif" font-weight="900" font-size="60" fill="${G}">${txt}</text>`))}
function help(t,a){if(t<a)return'';const u=out(t,a,a+.5),p=(t*1.1)%1;return `<circle cx="540" cy="760" r="${u*1500}" fill="#8f1f12"/>`+op(lin(t,a+.15,a+.35),[0,.5].map(d=>{const q=(p+d)%1;return `<circle cx="540" cy="700" r="${170+240*q}" fill="none" stroke="#fff" stroke-width="10" opacity="${.5*(1-q)}"/>`}).join('')+g(540,720,1.05*back(t,a+.15,a+.55)+.03*Math.sin(t*7),cross())+T(540,440,128,'СПЕШНО',C))}
const one=(t,st)=>st.extra&&t>10.7?op(lin(t,10.7,10.9),g(540,1085,1,R(-430,-86,860,172,'#0B120E',40,'opacity=".55"')+M(0,-14,50,'Внезапен оток само на')+M(0,48,50,'единия крак? Също спешно.',O2))):'';

function front(t,st){const i=si(t),k=st.pick[i]-(i<2?1:0); // в сцени 1 и 2 вариант 0 е със заснет кадър
 t+=SH[i];let c='';
 if(i==0){
  if(k==0){const y=mix(772,1000,ez(t,.35,1.7)),z=mix(1.12,1.24,ez(t,0,3));c=scene(g(540,960,z,g(-600,-990,1,leg(.55,1)+sock(y,.55))))}
  if(k==1){const d=ez(t,.35,.95),bk=ez(t,1.35,1.8),m=d,z=mix(1.35,1.5,ez(t,0,3));const fx=mix(1050,652,d)+bk*380;
   c=scene(g(540,960,z,g(-560,-880,1,leg(.8,0)+op(m,`<ellipse cx="604" cy="872" rx="46" ry="58" fill="#b06f50"/><ellipse cx="612" cy="878" rx="32" ry="44" fill="#99593d"/><path d="M572 912q34 34 66 4" stroke="#f6d2b8" stroke-width="7" fill="none" stroke-linecap="round"/>`)+g(fx,868,1,`<path d="M0-44H420V60H0C-60 60-62-44 0-44Z" fill="${SK}"/><path d="M-14-28C-44-20-44 34-16 42L6 40V-30Z" fill="#f6dcc8"/>${P('M110-40q10 48 0 96M126-40q10 48 0 96',SK2,5)}`))))}
 }
 if(i==1){const H=10.15;
  if(k==0){const p1=t>6.45,p=.5+.5*Math.sin(t*7),z=mix(1.1,1.0,ez(t,3.04,6));
   c=scene(g(540,960,z,g(-560,-960,1,leg(.7,.7,ez(t,7.3,8.1)*.95,p)+(p1?[0,.33,.66].map(d=>{const q=((t-6.45)*.9+d)%1;return `<ellipse cx="545" cy="860" rx="${120+230*q}" ry="${100+190*q}" fill="none" stroke="${O2}" stroke-width="${14*(1-q)+2}" opacity="${(1-q)*(t<7.3?.95:.4)}"/>`}).join(''):'')))
    +pop(t,6.45,215,520,tile(bolt(.95),230,230))+pop(t,7.3,215,790,tile(red(.95,p),230,230))+pop(t,8.72,865,600,tile(therm(ez(t,8.82,9.9),1.0),230,350)))}
  if(k==1)c=scene(card(t,430,6.44,bolt(1.1),'Болка')+card(t,710,7.3,red(1.1),'Зачервяване')+card(t,990,8.62,therm(ez(t,8.72,9.8),.85),'Температура')+(t<6.44?g(540,740,1+.03*Math.sin(t*3),g(-540,-820,1,leg(.6,.7))):''));
  c+=(k<0?'':help(t,H))+one(t,st)}
 if(i==2&&k==1){const w=t<19.4?0:t<22.1?1:t<23.8?2:3;const ic=[g(0,40,.62,g(-540,-760,1,leg(.6,.6))),heart(t,2.6),thyroid(2.4),qm(2.5)][w],a=[14.84,19.4,22.1,23.8][w];
  c=`<g>${`<clipPath id="tp"><rect width="1080" height="800"/></clipPath><g clip-path="url(#tp)">${w==0||w==3?R(0,0,1080,800,w?C:'url(#bg)'):R(0,0,1080,800,C)}${g(540,w?450:400,w?back(t,a,a+.35):1,ic)}</g>`}${R(0,794,1080,12,O)}</g>`}
 if(i==2&&st.name.trim()&&t<19.2){const u=out(t,15.1,15.5)-ez(t,18.8,19.2),[a,...r]=st.name.trim().split(/\s+[-–]\s+/),b=r.join(' - '),w=Math.max(a.length*33,b.length*21.5)+90,h=b?150:104;
  c+=op(cl(u*2),g(mix(-400,0,u),k==1?-330:-15,1,R(70,1140,w,h,G,26)+R(70,1140,14,h,O,7)+`<text x="112" y="1208" font-family="Montserrat,sans-serif" font-weight="900" font-size="50" fill="${C}">${esc(a)}</text>`+(b?`<text x="112" y="1262" font-family="Manrope,sans-serif" font-weight="800" font-size="37" fill="${O2}">${esc(b)}</text>`:'')))}
 if(i==3){
  if(k==1){const a=27.1,f=ez(t,29.95,30.45),sx=Math.abs(1-2*f);c+=t<a?'':op(lin(t,a,a+.12),`<g transform="translate(540 400) scale(${(back(t,a,a+.36)*Math.max(.02,sx)).toFixed(3)} ${back(t,a,a+.36).toFixed(3)})"><g filter="url(#sh)">${R(-370,-120,740,240,f<.5?'url(#card)':O,48)}</g>${f<.5?T(0,-8,66,'Лимфен',G)+T(0,68,66,'дренаж?',G):T(0,-8,62,'Първо:','#1a0d00')+T(0,68,70,'оценка','#1a0d00')}</g>`)}}
 if(i==4){const e=36.32;
  if(k==0&&t>=e)c+=op(lin(t,e,e+.12),scene(g(540,960,mix(1.0,1.05,lin(t,e,38.6)),g(-520,-1010,.88,leg(.55,1)+sock(1000,.55)))))+pop(t,e+.55,540,1235,pill(t,0,0,1.1))+op(lin(t,e+.2,e+.5),logo(540,1445,.95));
  if(k==1){const u=out(t,36.36,36.75);c+=op(lin(t,36.36,36.5),g(540,mix(1480,1395,u),1,pill(t,0,0))+logo(540,300,.95))}
  if(k==2&&t>=e)c+=op(lin(t,e,e+.12),R(0,0,1080,1920,C))+op(lin(t,e+.1,e+.35),`<image href="logo.png" x="140" y="640" width="800" height="270"/>`)+pop(t,e+.5,540,1060,pill(t,0,0,1.25))}
 return c}

function caps(t,st){const j=SUB.findIndex(s=>t>=s[1]&&t<s[2]);if(j<0)return'';const v=st.subs[j].trim();if(!v)return'';
 let hot=false;const w=[];v.split(/(\*)/).forEach(p=>{if(p=='*')hot=!hot;else p.split(/\s+/).filter(Boolean).forEach(x=>/^[.,!?:;]+$/.test(x)&&w.length?w[w.length-1].e=x:w.push({x,h:hot,e:''}))});
 const fs=[78,66,56][st.cap],max=[18,21,28][st.cap],L=[[]];let n=0;w.forEach(q=>{const l=(q.x+q.e).length;if(n&&n+l+1>max){L.push([]);n=0}L.at(-1).push(q);n+=l+1});
 if(L.length==2){const len=a=>a.reduce((x,q)=>x+q.x.length+q.e.length+1,0),all=L.flat();let bs=1e9,bi=1;for(let q=1;q<all.length;q++){const m=Math.max(len(all.slice(0,q)),len(all.slice(q)));if(m<=bs){bs=m;bi=q}}L[0]=all.slice(0,bi);L[1]=all.slice(bi)}
 const lh=fs*1.16,y0=(si(t)==2&&st.pick[2]==1?1465:1400)-(L.length-1)*lh/2,u=j?lin(t,SUB[j][1],SUB[j][1]+.1):1;
 const lines=(ex)=>L.map((l,i)=>`<text x="510" y="${y0+i*lh}" text-anchor="middle" font-family="${st.cap==2?'Manrope':'Montserrat'},sans-serif" font-weight="${st.cap==2?800:900}" font-size="${fs}" ${ex}>${l.map((q,m)=>`${m?' ':''}<tspan${ex.includes('stroke=')?'':` fill="${q.h?(st.cap==0?O2:O2):'#fff'}"`}>${esc(q.x)}</tspan>${esc(q.e)}`).join('')}</text>`).join('');
 const wd=Math.max(...L.map(l=>l.reduce((a,q)=>a+q.x.length+q.e.length+1,0)))*fs*.62+50;
 const bx=st.cap==1?R(510-wd/2,y0-fs-14,wd,L.length*lh+38,N,34,'opacity=".84"'):'';
 return op(.4+.6*u,g(0,mix(10,0,u),1,bx+(st.cap!=1?lines(`fill="${N}" stroke="${N}" stroke-width="${st.cap?10:16}" stroke-linejoin="round" ${st.cap?'opacity=".8"':''}`):'')+lines('fill="#fff"')))}
