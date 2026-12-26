var K=Object.defineProperty;var Q=(e,a,t)=>a in e?K(e,a,{enumerable:!0,configurable:!0,writable:!0,value:t}):e[a]=t;var g=(e,a,t)=>Q(e,typeof a!="symbol"?a+"":a,t);import{d as Z,D as tt,E as et,A as at,G as ot,H as _,y as nt,l as D,I as rt,c as G,j as st,k as it,J as ct,a as S,t as C,o as $}from"./app-DPch3tLN.js";import{a as lt}from"./GrosMark.vue_vue_type_script_setup_true_lang-BQ5cP0id.js";const m=1024,f=m/2,H=.34,A=.885,ft=.05,T='"Bricolage Grotesque", system-ui, sans-serif',k=Math.PI*2,b=e=>{const a=Math.round(e*255);return`rgb(${a},${a},${a})`};function I(e,a,t,o,n=0,l=k){e.beginPath(),e.arc(f,f,a*f,n,l),e.lineWidth=t*f,e.strokeStyle=b(o),e.stroke()}function N(e,a,t,o,n){const l=Math.PI*.86;let d=o*.12,u=o;const s=()=>(e.font=`700 ${u}px ${T}`,[...a].map(v=>e.measureText(v).width+d));let r=s(),i=r.reduce((v,c)=>v+c,0);const h=l*t*f;i>h&&(u*=h/i,d*=h/i,r=s(),i=r.reduce((v,c)=>v+c,0)),e.fillStyle=b(.82),e.textAlign="center",e.textBaseline="middle";const M=n?-1:1;let p=(n?Math.PI/2:-Math.PI/2)-M*i/2/(t*f);[...a].forEach((v,c)=>{const E=r[c]/2/(t*f);p+=M*E,e.save(),e.translate(f+Math.cos(p)*t*f,f+Math.sin(p)*t*f),e.rotate(p+(n?-Math.PI/2:Math.PI/2)),e.fillText(v,0,0),e.restore(),p+=M*E})}function ut(e,a){let t=f*.62;e.textAlign="center",e.textBaseline="alphabetic",e.font=`800 ${t}px ${T}`;const o=e.measureText(a.value).width,n=f*1.08;o>n&&(t*=n/o),e.font=`800 ${t}px ${T}`,e.fillStyle=b(.96),e.fillText(a.value,f,f+t*.27),e.font=`700 ${f*.098}px ${T}`,e.fillStyle=b(.8),e.fillText(a.unit,f,f+f*.4)}function W(e,a){e.fillStyle=b(H),e.fillRect(0,0,m,m),I(e,.985,.07,.94),I(e,.605,.012,.66),N(e,a.top,.717,f*.112,!1),N(e,a.bottom,.717,f*.112,!0);for(const t of[0,Math.PI])e.beginPath(),e.arc(f+Math.cos(t)*.717*f,f,f*.018,0,k),e.fillStyle=b(.8),e.fill();ut(e,a)}function ht(e,a){W(e,a);for(let t=1;t<=a.days;t++){const o=V(t,a.days),n=f+Math.cos(o)*A*f,l=f+Math.sin(o)*A*f,d=ft*f,u=e.createRadialGradient(n,l,0,n,l,d);if(t<a.today)u.addColorStop(0,b(.12)),u.addColorStop(.62,b(.2)),u.addColorStop(.8,b(.46)),u.addColorStop(1,b(H));else for(const s of[0,.35,.6,.8,.92,1])u.addColorStop(s,b(.42+.56*Math.sqrt(1-s*s)));e.beginPath(),e.arc(n,l,d,0,k),e.fillStyle=u,e.fill()}}function dt(e,a){W(e,a),I(e,A,.085,.62),I(e,A,.05,.16)}function V(e,a){return-Math.PI/2+(e-1)/a*k}function X(e,a){let t=e;const o=m,n=a*2+1;for(let l=0;l<2;l++){const d=new Float32Array(o*o);for(let s=0;s<o;s++){const r=s*o;let i=0;for(let h=-a;h<=a;h++)i+=t[r+Math.min(o-1,Math.max(0,h))];for(let h=0;h<o;h++)d[r+h]=i/n,i+=t[r+Math.min(o-1,h+a+1)]-t[r+Math.max(0,h-a)]}const u=new Float32Array(o*o);for(let s=0;s<o;s++){let r=0;for(let i=-a;i<=a;i++)r+=d[Math.min(o-1,Math.max(0,i))*o+s];for(let i=0;i<o;i++)u[i*o+s]=r/n,r+=d[Math.min(o-1,i+a+1)*o+s]-d[Math.max(0,i-a)*o+s]}t=u}return t}function O(e){const a=document.createElement("canvas");a.width=a.height=m;const t=a.getContext("2d",{willReadFrequently:!0});e(t);const o=t.getImageData(0,0,m,m).data,n=new Float32Array(m*m);for(let s=0;s<n.length;s++)n[s]=o[s*4]/255;const l=X(n,2),d=X(n,13),u=new Uint8Array(m*m*4);for(let s=0;s<m;s++){const r=Math.max(0,s-1)*m,i=Math.min(m-1,s+1)*m;for(let h=0;h<m;h++){const M=s*m+h,p=-(l[s*m+Math.min(m-1,h+1)]-l[s*m+Math.max(0,h-1)])*11,v=(l[i+h]-l[r+h])*11,c=Math.hypot(p,v,1),E=M*4;u[E]=(p/c*.5+.5)*255,u[E+1]=(v/c*.5+.5)*255,u[E+2]=Math.max(0,Math.min(1,.5+(l[M]-d[M])*1.5))*255,u[E+3]=l[M]*255}}return u}const mt="attribute vec2 p; void main(){ gl_Position = vec4(p, 0., 1.); }",vt=`precision highp float;
uniform vec2 uRes;
uniform mat3 uRot;
uniform sampler2D uFront, uBack;
uniform vec3 uAccent;
uniform vec2 uBead;
uniform float uSpent;

const float H = .075;
const float D = 5.4;
const float PI = 3.14159265;

vec3 env(vec3 r) {
    vec3 c = mix(vec3(.035, .035, .05), vec3(.30, .31, .36), smoothstep(-.3, 1., r.y));
    c += vec3(1.55, 1.5, 1.42) * smoothstep(.70, .97, dot(r, normalize(vec3(-.55, .72, .62))));
    c += vec3(.55, .62, .82) * smoothstep(.78, .98, dot(r, normalize(vec3(.86, .12, .5))));
    c += vec3(.5, .42, .36) * smoothstep(.82, .99, dot(r, normalize(vec3(-.2, -.85, .5))));
    c += vec3(.26) * smoothstep(.35, 1., r.z);
    return c;
}

float hash(vec2 p) { return fract(sin(dot(p, vec2(127.1, 311.7))) * 43758.5453); }

vec3 shade(vec3 n, vec3 v, vec3 radial, float albedo, float flat_, float occ, float enamel) {
    vec3 r = reflect(-v, n);
    vec3 L = normalize(vec3(-.5, .72, .68));
    float diff = max(0., dot(n, L));
    vec3 silver = vec3(.97, .95, .92);
    vec3 c = silver * albedo * (.10 + .70 * diff);
    c += silver * env(r) * mix(.13, .82, albedo);
    // razbový lesk: dva protiľahlé kliny svetla, čo sa pri náklone točia
    vec3 h = normalize(L + v);
    float t = dot(radial, h);
    c += vec3(1., .98, .94) * pow(max(0., 1. - t * t), 70.) * flat_ * .34;
    c *= occ;
    if (enamel > 0.) {
        float spec = pow(max(0., dot(n, h)), 60.);
        vec3 e = uAccent * (.35 + .95 * diff) + vec3(1.) * spec * .9 + env(r) * .10;
        c = mix(c, e, enamel);
    }
    return c;
}

vec4 sampleCoin(vec2 frag) {
    vec2 p = (frag - .5 * uRes) / (.5 * min(uRes.x, uRes.y)) * 1.1;
    vec3 ro = vec3(0., 0., D) * uRot;
    vec3 rd = normalize(vec3(p, -D)) * uRot;
    float side = ro.z > 0. ? 1. : -1.;
    float t = (side * H - ro.z) / rd.z;
    vec3 q = ro + rd * t;
    float rr = dot(q.xy, q.xy);
    vec3 n; vec3 radial; float albedo = 1., flat_ = 0., occ = 1., enamel = 0.;

    if (t > 0. && rr <= 1.) {
        vec2 uv = vec2(q.x * side, -q.y) * .5 + .5;
        vec4 m = side > 0. ? texture2D(uFront, uv) : texture2D(uBack, uv);
        vec2 xy = m.xy * 2. - 1.;
        xy += (hash(floor(uv * 900.)) - .5) * .05;
        n = vec3(xy, sqrt(max(.02, 1. - dot(xy, xy))));
        n = normalize(vec3(n.x * side, n.y, n.z * side));
        albedo = mix(.15, 1., smoothstep(.40, .74, m.a));
        occ = mix(.16, 1.06, smoothstep(.22, .56, m.b));
        flat_ = smoothstep(.93, 1., abs(n.z)) * mix(1., .35, smoothstep(.4, .7, m.a));
        radial = vec3(normalize(q.xy + 1e-4), 0.);
        vec2 f = vec2(q.x * side, q.y);
        if (side > 0.) {
            enamel = 1. - smoothstep(.043, .049, distance(f, uBead));
        } else {
            float ang = atan(f.x, f.y);
            ang = ang < 0. ? ang + 2. * PI : ang;
            float inArc = step(ang, uSpent * 2. * PI);
            enamel = inArc * (1. - smoothstep(.019, .025, abs(length(f) - ${A.toFixed(3)})));
        }
    } else {
        float a = dot(rd.xy, rd.xy), b = dot(ro.xy, rd.xy), c = dot(ro.xy, ro.xy) - 1.;
        float disc = b * b - a * c;
        if (disc < 0.) return vec4(0.);
        t = (-b - sqrt(disc)) / a;
        q = ro + rd * t;
        if (abs(q.z) > H) return vec4(0.);
        float ang = atan(q.y, q.x) * 150.;
        n = normalize(vec3(q.xy, 0.) + vec3(-q.y, q.x, 0.) * cos(ang) * .75);
        occ = .45 + .55 * smoothstep(-.9, .5, sin(ang + 1.57));
        albedo = .85;
        radial = vec3(0., 0., 1.);
    }
    vec3 wn = uRot * n;
    vec3 col = shade(wn, -normalize(vec3(p, -D)), uRot * radial, albedo, flat_, occ, enamel);
    col = 1. - exp(-col * 1.55);
    return vec4(pow(col, vec3(1. / 2.1)), 1.);
}

void main() {
    vec4 s = sampleCoin(gl_FragCoord.xy + vec2(.125, .375));
    s += sampleCoin(gl_FragCoord.xy + vec2(-.375, .125));
    s += sampleCoin(gl_FragCoord.xy + vec2(.375, -.125));
    s += sampleCoin(gl_FragCoord.xy + vec2(-.125, -.375));
    gl_FragColor = s * .25;
}`;function xt(e){const a=e.replace("#","");return[0,2,4].map(t=>Math.pow(parseInt(a.slice(t,t+2),16)/255,1.6))}class F{constructor(a,t){g(this,"gl");g(this,"program");g(this,"textures");g(this,"bead",[0,2]);g(this,"spent",0);g(this,"accent",[.4,.35,.9]);this.canvas=a,this.gl=t;const o=(d,u)=>{const s=t.createShader(d);if(t.shaderSource(s,u),t.compileShader(s),!t.getShaderParameter(s,t.COMPILE_STATUS))throw new Error(t.getShaderInfoLog(s)??"shader");return s},n=t.createProgram();if(t.attachShader(n,o(t.VERTEX_SHADER,mt)),t.attachShader(n,o(t.FRAGMENT_SHADER,vt)),t.linkProgram(n),!t.getProgramParameter(n,t.LINK_STATUS))throw new Error(t.getProgramInfoLog(n)??"link");this.program=n,t.useProgram(n),t.bindBuffer(t.ARRAY_BUFFER,t.createBuffer()),t.bufferData(t.ARRAY_BUFFER,new Float32Array([-1,-1,3,-1,-1,3]),t.STATIC_DRAW);const l=t.getAttribLocation(n,"p");t.enableVertexAttribArray(l),t.vertexAttribPointer(l,2,t.FLOAT,!1,0,0),this.textures=[t.createTexture(),t.createTexture()],t.uniform1i(this.u("uFront"),0),t.uniform1i(this.u("uBack"),1)}static create(a){const t=a.getContext("webgl",{alpha:!0,premultipliedAlpha:!0,antialias:!1});if(!t)return null;try{return new F(a,t)}catch{return null}}u(a){return this.gl.getUniformLocation(this.program,a)}async strike(a){await Promise.all([document.fonts.load(`800 100px ${T}`),document.fonts.load(`700 40px ${T}`)]).catch(()=>{});const t=this.gl;if(t.isContextLost())return;[O(n=>ht(n,a.front)),O(n=>dt(n,a.back))].forEach((n,l)=>{t.activeTexture(t.TEXTURE0+l),t.bindTexture(t.TEXTURE_2D,this.textures[l]),t.texImage2D(t.TEXTURE_2D,0,t.RGBA,m,m,0,t.RGBA,t.UNSIGNED_BYTE,n),t.generateMipmap(t.TEXTURE_2D),t.texParameteri(t.TEXTURE_2D,t.TEXTURE_MIN_FILTER,t.LINEAR_MIPMAP_LINEAR),t.texParameteri(t.TEXTURE_2D,t.TEXTURE_WRAP_S,t.CLAMP_TO_EDGE),t.texParameteri(t.TEXTURE_2D,t.TEXTURE_WRAP_T,t.CLAMP_TO_EDGE)});const o=V(a.front.today,a.front.days);this.bead=[Math.cos(o)*A,-Math.sin(o)*A],this.spent=Math.max(0,Math.min(1,a.back.spent))}setAccent(a){this.accent=xt(a)}resize(a){const t=Math.round(a*Math.min(2,window.devicePixelRatio||1));this.canvas.width!==t&&(this.canvas.width=this.canvas.height=t)}render(a,t){const o=this.gl,[n,l,d,u]=[Math.cos(a),Math.sin(a),Math.cos(t),Math.sin(t)];o.viewport(0,0,this.canvas.width,this.canvas.height),o.uniform2f(this.u("uRes"),this.canvas.width,this.canvas.height),o.uniformMatrix3fv(this.u("uRot"),!1,[d,l*u,-n*u,0,n,l,u,-l*d,n*d]),o.uniform3f(this.u("uAccent"),...this.accent),o.uniform2f(this.u("uBead"),...this.bead),o.uniform1f(this.u("uSpent"),this.spent),o.drawArrays(o.TRIANGLES,0,3)}dispose(){this.textures.forEach(a=>this.gl.deleteTexture(a)),this.gl.deleteProgram(this.program)}}const pt=["aria-label"],yt={key:0,class:"flat"},Mt={class:"font-display"},Et=Z({__name:"GrosCoin",props:tt({faces:{},accent:{},label:{}},{flipped:{type:Boolean,default:!1},flippedModifiers:{}}),emits:["update:flipped"],setup(e){const a=e,t=et(e,"flipped"),o={x:.14,y:-.26},n=D(null),l=D(null),d=D(!1),{width:u}=at(n),s=ot("(prefers-reduced-motion: reduce)");let r=null,i=null,h=0,M=0,p=26,v={...o};const c={x:o.x,y:o.y-Math.PI*4,vx:0,vy:0},E=()=>v.y+(t.value?Math.PI:0);function B(x){const y=Math.min(.034,(x-M)/1e3)/2;M=x;const P=2*Math.sqrt(p)*.72;for(let R=0;R<2;R++)c.vx+=((v.x-c.x)*p-c.vx*P)*y,c.vy+=((E()-c.y)*p-c.vy*P)*y,c.x+=c.vx*y,c.y+=c.vy*y;r==null||r.render(c.x,c.y),h=Math.abs(v.x-c.x)+Math.abs(E()-c.y)+Math.abs(c.vx)+Math.abs(c.vy)>.002?requestAnimationFrame(B):0}function w(){if(r){if(s.value){Object.assign(c,{x:v.x,y:E(),vx:0,vy:0}),r.render(c.x,c.y);return}h||(M=performance.now(),h=requestAnimationFrame(B))}}function q(x){if(x.pointerType==="touch"||s.value||!i||!n.value)return;const y=n.value.getBoundingClientRect(),P=(x.clientX-(y.left+y.width/2))/y.width,U=(x.clientY-(y.top+y.height/2))/y.height,R=J=>Math.max(-1,Math.min(1,J));v={x:R(U)*.5,y:R(P)*.62},p=95,w()}function L(){v={...o},p=40,w()}function Y(){t.value=!t.value}_(t,()=>{p=48,w()});async function z(){r&&(await r.strike(a.faces),w())}function j(x){x.preventDefault(),d.value=!0}return nt(async()=>{var x,y;if(l.value){if(r=F.create(l.value),!r){d.value=!0;return}r.setAccent(a.accent),r.resize(u.value||((x=n.value)==null?void 0:x.clientWidth)||260),i=((y=n.value)==null?void 0:y.closest("[data-coin-stage]"))??n.value,i==null||i.addEventListener("pointermove",q),i==null||i.addEventListener("pointerleave",L),await z()}}),rt(()=>{cancelAnimationFrame(h),i==null||i.removeEventListener("pointermove",q),i==null||i.removeEventListener("pointerleave",L),r==null||r.dispose(),r=null}),_(u,x=>{!r||!x||(r.resize(x),r.render(c.x,c.y))}),_(()=>JSON.stringify(a.faces),z),_(()=>a.accent,x=>{r==null||r.setAccent(x),r==null||r.render(c.x,c.y)}),(x,y)=>($(),G("button",{ref_key:"button",ref:n,type:"button",class:"coin","aria-label":e.label,title:"Otočiť mincu",onClick:Y},[st(S("canvas",{ref_key:"canvas",ref:l,"aria-hidden":"true",onWebglcontextlost:j},null,544),[[ct,!d.value]]),d.value?($(),G("span",yt,[S("small",null,C(t.value?e.faces.back.top:e.faces.front.top),1),S("strong",Mt,C(t.value?e.faces.back.value:e.faces.front.value),1),S("small",null,C(t.value?e.faces.back.unit:e.faces.front.unit),1)])):it("",!0)],8,pt))}}),Tt=lt(Et,[["__scopeId","data-v-7a610cc7"]]);export{Tt as G};
