// Minca na prehľade — skutočný reliéf počítaný z výškovej mapy, nie obrázok.
// Texty sa „vyrazia" do 2D canvasu, z neho vzniknú normály a patina a fragment
// shader ich nasvieti podľa náklonu. Kreslí sa len pri pohybe, inak minca stojí.

export interface CoinSide {
    /** Suma v strede, napr. „34,20". */
    value: string;
    /** Malý popis pod sumou, napr. „EUR NA DEŇ". */
    unit: string;
    /** Kruhopis hore a dole. */
    top: string;
    bottom: string;
}
export interface CoinFaces {
    /** Perly na okraji = dni v mesiaci: minulé sú prázdne, dnešná je zo smaltu. */
    front: CoinSide & { days: number; today: number };
    /** Drážka na okraji = koľko z voľných peňazí je už minutých (0–1). */
    back: CoinSide & { spent: number };
}

const SIZE = 1024;
const R = SIZE / 2;
const FIELD = 0.34;
const BEAD_R = 0.885;
const BEAD = 0.05;
const FONT = '"Bricolage Grotesque", system-ui, sans-serif';

const TAU = Math.PI * 2;
const grey = (v: number) => {
    const n = Math.round(v * 255);
    return `rgb(${n},${n},${n})`;
};

type Ctx = CanvasRenderingContext2D;

function ring(c: Ctx, r: number, width: number, height: number, from = 0, to = TAU) {
    c.beginPath();
    c.arc(R, R, r * R, from, to);
    c.lineWidth = width * R;
    c.strokeStyle = grey(height);
    c.stroke();
}

/** Text po kružnici, stred oblúka hore (alebo dole, čitateľný zľava doprava). */
function arcText(c: Ctx, text: string, r: number, size: number, bottom: boolean) {
    const maxArc = Math.PI * 0.86;
    let track = size * 0.12;
    let px = size;
    const measure = () => {
        c.font = `700 ${px}px ${FONT}`;
        return [...text].map((ch) => c.measureText(ch).width + track);
    };
    let widths = measure();
    let total = widths.reduce((a, b) => a + b, 0);
    const limit = maxArc * r * R;
    if (total > limit) {
        px *= limit / total;
        track *= limit / total;
        widths = measure();
        total = widths.reduce((a, b) => a + b, 0);
    }

    c.fillStyle = grey(0.82);
    c.textAlign = 'center';
    c.textBaseline = 'middle';
    const dir = bottom ? -1 : 1;
    let a = (bottom ? Math.PI / 2 : -Math.PI / 2) - (dir * total) / 2 / (r * R);
    [...text].forEach((ch, i) => {
        const half = widths[i] / 2 / (r * R);
        a += dir * half;
        c.save();
        c.translate(R + Math.cos(a) * r * R, R + Math.sin(a) * r * R);
        c.rotate(a + (bottom ? -Math.PI / 2 : Math.PI / 2));
        c.fillText(ch, 0, 0);
        c.restore();
        a += dir * half;
    });
}

function centre(c: Ctx, side: CoinSide) {
    let px = R * 0.62;
    c.textAlign = 'center';
    c.textBaseline = 'alphabetic';
    c.font = `800 ${px}px ${FONT}`;
    const w = c.measureText(side.value).width;
    const limit = R * 1.08;
    if (w > limit) px *= limit / w;
    c.font = `800 ${px}px ${FONT}`;
    c.fillStyle = grey(0.96);
    c.fillText(side.value, R, R + px * 0.27);
    c.font = `700 ${R * 0.098}px ${FONT}`;
    c.fillStyle = grey(0.8);
    c.fillText(side.unit, R, R + R * 0.4);
}

function base(c: Ctx, side: CoinSide) {
    c.fillStyle = grey(FIELD);
    c.fillRect(0, 0, SIZE, SIZE);
    ring(c, 0.985, 0.07, 0.94);
    ring(c, 0.605, 0.012, 0.66);
    arcText(c, side.top, 0.717, R * 0.112, false);
    arcText(c, side.bottom, 0.717, R * 0.112, true);
    // oddeľovače kruhopisu
    for (const a of [0, Math.PI]) {
        c.beginPath();
        c.arc(R + Math.cos(a) * 0.717 * R, R, R * 0.018, 0, TAU);
        c.fillStyle = grey(0.8);
        c.fill();
    }
    centre(c, side);
}

function drawFront(c: Ctx, f: CoinFaces['front']) {
    base(c, f);
    for (let d = 1; d <= f.days; d++) {
        const a = beadAngle(d, f.days);
        const x = R + Math.cos(a) * BEAD_R * R;
        const y = R + Math.sin(a) * BEAD_R * R;
        const r = BEAD * R;
        const g = c.createRadialGradient(x, y, 0, x, y, r);
        if (d < f.today) {
            // minulý deň: po perle ostalo lôžko
            g.addColorStop(0, grey(0.12));
            g.addColorStop(0.62, grey(0.2));
            g.addColorStop(0.8, grey(0.46));
            g.addColorStop(1, grey(FIELD));
        } else {
            for (const t of [0, 0.35, 0.6, 0.8, 0.92, 1]) g.addColorStop(t, grey(0.42 + 0.56 * Math.sqrt(1 - t * t)));
        }
        c.beginPath();
        c.arc(x, y, r, 0, TAU);
        c.fillStyle = g;
        c.fill();
    }
}

function drawBack(c: Ctx, b: CoinFaces['back']) {
    base(c, b);
    ring(c, BEAD_R, 0.085, 0.62);
    ring(c, BEAD_R, 0.05, 0.16);
}

export function beadAngle(day: number, days: number): number {
    return -Math.PI / 2 + ((day - 1) / days) * TAU;
}

function blur(src: Float32Array, radius: number): Float32Array {
    let a = src;
    const n = SIZE;
    const span = radius * 2 + 1;
    for (let pass = 0; pass < 2; pass++) {
        const h = new Float32Array(n * n);
        for (let y = 0; y < n; y++) {
            const row = y * n;
            let sum = 0;
            for (let k = -radius; k <= radius; k++) sum += a[row + Math.min(n - 1, Math.max(0, k))];
            for (let x = 0; x < n; x++) {
                h[row + x] = sum / span;
                sum += a[row + Math.min(n - 1, x + radius + 1)] - a[row + Math.max(0, x - radius)];
            }
        }
        const v = new Float32Array(n * n);
        for (let x = 0; x < n; x++) {
            let sum = 0;
            for (let k = -radius; k <= radius; k++) sum += h[Math.min(n - 1, Math.max(0, k)) * n + x];
            for (let y = 0; y < n; y++) {
                v[y * n + x] = sum / span;
                sum += h[Math.min(n - 1, y + radius + 1) * n + x] - h[Math.max(0, y - radius) * n + x];
            }
        }
        a = v;
    }
    return a;
}

/** Výška → RGBA: normála x, y, dutina (patina), výška. */
function relief(draw: (c: Ctx) => void): Uint8Array {
    const canvas = document.createElement('canvas');
    canvas.width = canvas.height = SIZE;
    const c = canvas.getContext('2d', { willReadFrequently: true })!;
    draw(c);
    const px = c.getImageData(0, 0, SIZE, SIZE).data;
    const raw = new Float32Array(SIZE * SIZE);
    for (let i = 0; i < raw.length; i++) raw[i] = px[i * 4] / 255;

    const h = blur(raw, 2);
    const wide = blur(raw, 13);
    const out = new Uint8Array(SIZE * SIZE * 4);
    for (let y = 0; y < SIZE; y++) {
        const up = Math.max(0, y - 1) * SIZE;
        const down = Math.min(SIZE - 1, y + 1) * SIZE;
        for (let x = 0; x < SIZE; x++) {
            const i = y * SIZE + x;
            const dx = -(h[y * SIZE + Math.min(SIZE - 1, x + 1)] - h[y * SIZE + Math.max(0, x - 1)]) * 11;
            const dy = (h[down + x] - h[up + x]) * 11;
            const len = Math.hypot(dx, dy, 1);
            const o = i * 4;
            out[o] = ((dx / len) * 0.5 + 0.5) * 255;
            out[o + 1] = ((dy / len) * 0.5 + 0.5) * 255;
            out[o + 2] = Math.max(0, Math.min(1, 0.5 + (h[i] - wide[i]) * 1.5)) * 255;
            out[o + 3] = h[i] * 255;
        }
    }
    return out;
}

const VERT = `attribute vec2 p; void main(){ gl_Position = vec4(p, 0., 1.); }`;

const FRAG = `precision highp float;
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
            enamel = inArc * (1. - smoothstep(.019, .025, abs(length(f) - ${BEAD_R.toFixed(3)})));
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
}`;

function hexToRgb(hex: string): [number, number, number] {
    const h = hex.replace('#', '');
    return [0, 2, 4].map((i) => Math.pow(parseInt(h.slice(i, i + 2), 16) / 255, 1.6)) as [number, number, number];
}

export class CoinRenderer {
    private gl: WebGLRenderingContext;
    private program: WebGLProgram;
    private textures: WebGLTexture[];
    private bead: [number, number] = [0, 2];
    private spent = 0;
    private accent: [number, number, number] = [0.4, 0.35, 0.9];

    /** Vracia null, keď prehliadač WebGL nedá — stránka ukáže náhradu. */
    static create(canvas: HTMLCanvasElement): CoinRenderer | null {
        const gl = canvas.getContext('webgl', { alpha: true, premultipliedAlpha: true, antialias: false });
        if (!gl) return null;
        try {
            return new CoinRenderer(canvas, gl);
        } catch {
            return null;
        }
    }

    private constructor(
        private canvas: HTMLCanvasElement,
        gl: WebGLRenderingContext,
    ) {
        this.gl = gl;
        const compile = (type: number, src: string) => {
            const s = gl.createShader(type)!;
            gl.shaderSource(s, src);
            gl.compileShader(s);
            if (!gl.getShaderParameter(s, gl.COMPILE_STATUS)) throw new Error(gl.getShaderInfoLog(s) ?? 'shader');
            return s;
        };
        const program = gl.createProgram()!;
        gl.attachShader(program, compile(gl.VERTEX_SHADER, VERT));
        gl.attachShader(program, compile(gl.FRAGMENT_SHADER, FRAG));
        gl.linkProgram(program);
        if (!gl.getProgramParameter(program, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(program) ?? 'link');
        this.program = program;
        gl.useProgram(program);

        gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
        const loc = gl.getAttribLocation(program, 'p');
        gl.enableVertexAttribArray(loc);
        gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);

        this.textures = [gl.createTexture()!, gl.createTexture()!];
        gl.uniform1i(this.u('uFront'), 0);
        gl.uniform1i(this.u('uBack'), 1);
    }

    private u(name: string) {
        return this.gl.getUniformLocation(this.program, name);
    }

    async strike(faces: CoinFaces): Promise<void> {
        // bez načítaného písma by sa razilo systémovým
        await Promise.all([document.fonts.load(`800 100px ${FONT}`), document.fonts.load(`700 40px ${FONT}`)]).catch(() => undefined);
        const gl = this.gl;
        if (gl.isContextLost()) return;
        [relief((c) => drawFront(c, faces.front)), relief((c) => drawBack(c, faces.back))].forEach((data, i) => {
            gl.activeTexture(gl.TEXTURE0 + i);
            gl.bindTexture(gl.TEXTURE_2D, this.textures[i]);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, SIZE, SIZE, 0, gl.RGBA, gl.UNSIGNED_BYTE, data);
            gl.generateMipmap(gl.TEXTURE_2D);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR_MIPMAP_LINEAR);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
            gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
        });
        const a = beadAngle(faces.front.today, faces.front.days);
        this.bead = [Math.cos(a) * BEAD_R, -Math.sin(a) * BEAD_R];
        this.spent = Math.max(0, Math.min(1, faces.back.spent));
    }

    setAccent(hex: string) {
        this.accent = hexToRgb(hex);
    }

    resize(css: number) {
        const px = Math.round(css * Math.min(2, window.devicePixelRatio || 1));
        if (this.canvas.width !== px) this.canvas.width = this.canvas.height = px;
    }

    /** Náklon v radiánoch: x okolo vodorovnej osi, y okolo zvislej. */
    render(x: number, y: number) {
        const gl = this.gl;
        const [cx, sx, cy, sy] = [Math.cos(x), Math.sin(x), Math.cos(y), Math.sin(y)];
        gl.viewport(0, 0, this.canvas.width, this.canvas.height);
        gl.uniform2f(this.u('uRes'), this.canvas.width, this.canvas.height);
        // Rx · Ry, po stĺpcoch
        gl.uniformMatrix3fv(this.u('uRot'), false, [cy, sx * sy, -cx * sy, 0, cx, sx, sy, -sx * cy, cx * cy]);
        gl.uniform3f(this.u('uAccent'), ...this.accent);
        gl.uniform2f(this.u('uBead'), ...this.bead);
        gl.uniform1f(this.u('uSpent'), this.spent);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
    }

    dispose() {
        this.textures.forEach((t) => this.gl.deleteTexture(t));
        this.gl.deleteProgram(this.program);
    }
}
