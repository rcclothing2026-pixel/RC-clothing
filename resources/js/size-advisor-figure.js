// Size advisor: the animated drawing. Plain DOM and SVG, no framework and no wording, so the same
// file works in Chiaco, Racket Club and Padel Iran. Change it in all three.
//
//   const fig = createFigure(element, { digits: (n) => '...' })
//   fig.update({ type, height, weight, body, chest, waist, hip, foot, lead, room, length, layers, dressed })
//   fig.destroy()
//
// Every number is eased to its new value. With prefers-reduced-motion it jumps there instead.
// Colours come from CSS: --sa-skin, --sa-cloth, --sa-line, --sa-accent, --sa-paper.
import { estimateBody } from './size-advisor-core.js';

const NS = 'http://www.w3.org/2000/svg';
const GROUND = 214; // y of the floor; one unit is one cm
const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));
const n1 = (v) => Math.round(v * 10) / 10;

/** Smooth path through points (Catmull-Rom as Bezier). A point's third value 1 makes a sharp corner. */
function curve(pts, closed = true) {
    const at = (i) => (closed ? pts[(i + pts.length) % pts.length] : pts[clamp(i, 0, pts.length - 1)]);
    let d = `M${n1(pts[0][0])} ${n1(pts[0][1])}`;
    for (let i = 0; i < pts.length - (closed ? 0 : 1); i += 1) {
        const [a, b, c, e] = [at(i - 1), at(i), at(i + 1), at(i + 2)];
        const p = b[2] ? b : [b[0] + (c[0] - a[0]) / 6, b[1] + (c[1] - a[1]) / 6];
        const q = c[2] ? c : [c[0] - (e[0] - b[0]) / 6, c[1] - (e[1] - b[1]) / 6];
        d += `C${n1(p[0])} ${n1(p[1])} ${n1(q[0])} ${n1(q[1])} ${n1(c[0])} ${n1(c[1])}`;
    }
    return closed ? `${d}Z` : d;
}
/** Right half of a symmetric outline, top to bottom, mirrored around x = 0. */
const mirror = (right) => curve([...right, ...[...right].reverse().map(([x, y, c]) => [-x, y, c])]);

/** Body landmarks in cm for the current numbers. */
function landmarks(s) {
    const y = (f) => GROUND - f * s.height;
    const broad = s.male; // 0 female .. 1 male, eased like everything else
    const chest = s.chest * 0.165;
    return {
        y,
        neck: 5.2 + broad * 0.9,
        shoulder: s.height * (0.112 + broad * 0.014) + (s.chest - 95) * 0.06,
        chest,
        waist: s.waist * (0.166 + broad * 0.008),
        hip: s.hip * 0.172,
        arm: clamp(3.6 + (s.chest - 85) * 0.055, 3.2, 6.5),
        thigh: s.hip * 0.083,
    };
}

function bodyPaths(s) {
    const m = landmarks(s);
    const { y } = m;
    const trunk = mirror([
        [m.neck * 0.92, y(0.905), 1], [m.neck, y(0.86)], [m.neck * 1.25, y(0.835)], [m.shoulder * 0.8, y(0.818)], [m.shoulder, y(0.79)],
        [m.chest, y(0.72)], [m.waist, y(0.615)], [m.hip, y(0.515)], [m.hip * 0.93, y(0.42)],
        [m.hip * 0.62, y(0.27)], [m.hip * 0.56, y(0.19)], [m.hip * 0.42, y(0.035)], [m.hip * 0.5, y(0)],
        [m.hip * 0.2, y(0)], [m.hip * 0.21, y(0.05)], [m.hip * 0.16, y(0.19)], [m.hip * 0.2, y(0.28)], [1, y(0.465), 1],
    ]);
    const arm = (k) => curve([
        [k * (m.shoulder - 2), y(0.795)], [k * (m.shoulder + 4.5), y(0.68)], [k * (m.shoulder + 7.5), y(0.6)], [k * (m.shoulder + 10), y(0.49)],
    ], false);
    return { trunk, armL: arm(-1), armR: arm(1), armWidth: m.arm * 1.75, headY: y(0.935), headRx: s.height * 0.041, headRy: s.height * 0.056 };
}

/** The garment: the body outline moved out by `gap` cm, with sleeves and hem by type. */
function clothPath(s, type) {
    const m = landmarks(s);
    const { y } = m;
    const g = s.gap;
    const a = m.arm;
    const top = y(0.835);
    if (type === 'pants') {
        const h = y(0.025) - s.legs;
        return mirror([
            [m.waist + g * 0.6, y(0.6), 1], [m.hip + g, y(0.515)], [m.hip * 0.95 + g, y(0.42)], [m.hip * 0.7 + g, y(0.24)], [m.hip * 0.58 + g, h, 1],
            [m.hip * 0.14 - g * 0.2, h, 1], [m.hip * 0.1, y(0.25)], [0.6, y(0.45), 1],
        ]);
    }
    const long = type === 'coat';
    const hem = long ? y(0.4) : type === 'dress' ? y(0.3) : y(0.5) + clamp(s.drop, -22, 10);
    const cuff = long ? 0.52 : type === 'dress' ? 0.74 : 0.69;
    const reach = m.shoulder + (long ? 9.2 : type === 'dress' ? 3 : 4.6);
    const side = type === 'dress' ? m.hip * 1.35 : Math.max(m.hip, m.chest) * (long ? 1.06 : 1);
    const pit = y(cuff > 0.6 ? cuff + 0.03 : 0.71); // underarm
    const inner = Math.max(reach - a * 1.05 - g * 0.5, m.chest + g + 1.2);
    return mirror([
        [m.neck + 1.4, top, 1], [m.shoulder * 0.82, y(0.824) - g * 0.15], [m.shoulder + g * 0.7, y(0.795)],
        [Math.max(reach + a * 0.95 + g * 0.8, inner + a * 1.6), y(cuff), 1], [inner, y(cuff) + 2.4, 1],
        [m.chest + g, pit, 1], [(m.waist + m.chest) / 2 + g * 1.1, pit + (hem - pit) * 0.5], [side + g, hem, 1],
    ]);
}

// Foot from above, heel at x 0 and the longest toe at 1; y is across. Shared by the shoe outline.
const SOLE = [[0, 0], [0.03, -0.09], [0.12, -0.125], [0.3, -0.105], [0.5, -0.11], [0.68, -0.165], [0.8, -0.175], [0.865, -0.11], [0.85, 0], [0.8, 0.09], [0.74, 0.155], [0.64, 0.175], [0.45, 0.15], [0.25, 0.13], [0.1, 0.12], [0.025, 0.08]];
const SHOE = [[0, 0], [0.03, -0.1], [0.13, -0.14], [0.32, -0.125], [0.5, -0.13], [0.68, -0.185], [0.84, -0.2], [0.96, -0.155], [1, -0.075], [0.98, 0.01], [0.92, 0.09], [0.82, 0.165], [0.66, 0.2], [0.45, 0.175], [0.25, 0.15], [0.1, 0.135], [0.025, 0.09]];
const TOES = [[0.925, -0.118, 0.075, 0.05], [0.925, -0.03, 0.058, 0.032], [0.89, 0.034, 0.052, 0.029], [0.845, 0.09, 0.046, 0.027], [0.785, 0.142, 0.042, 0.027]];

export function createFigure(host, options = {}) {
    const digits = options.digits || String;
    const still = () => globalThis.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    const el = (tag, attrs, parent) => {
        const node = document.createElementNS(NS, tag);
        for (const [k, v] of Object.entries(attrs || {})) node.setAttribute(k, v);
        parent?.append(node);
        return node;
    };
    const set = (node, attrs) => { for (const [k, v] of Object.entries(attrs)) node.setAttribute(k, v); };

    const LINE = 'var(--sa-line, currentColor)';
    const ACCENT = 'var(--sa-accent, currentColor)';
    const svg = el('svg', { 'aria-hidden': 'true', focusable: 'false', direction: 'ltr', style: 'display:block;width:100%;height:100%;overflow:visible' }, host);
    const text = { fill: LINE, 'font-size': 8, 'font-family': 'inherit' };

    // Standing figure
    const stand = el('g', {}, svg);
    const ruler = el('g', { stroke: LINE, 'stroke-width': 0.7, opacity: 0.55 }, stand);
    for (let cm = 0; cm <= 210; cm += 10) el('path', { d: `M-70 ${GROUND - cm}h${cm % 50 ? 4 : 8}` }, ruler);
    el('path', { d: `M-70 ${GROUND - 210}V${GROUND}` }, ruler);
    const shadow = el('ellipse', { cx: 0, cy: GROUND + 1, ry: 2.6, fill: LINE, opacity: 0.13 }, stand);
    const mark = el('path', { stroke: ACCENT, 'stroke-width': 1.1, 'stroke-dasharray': '3 2.4', fill: 'none' }, stand);
    const markText = el('text', { ...text, 'text-anchor': 'start', fill: ACCENT, 'font-weight': 700, 'font-size': 10 }, stand);
    const skin = { fill: 'var(--sa-skin, #ddd6d2)' };
    const limb = { stroke: 'var(--sa-skin, #ddd6d2)', fill: 'none', 'stroke-linecap': 'round' };
    const armL = el('path', limb, stand);
    const armR = el('path', limb, stand);
    const trunk = el('path', skin, stand);
    const head = el('ellipse', { cx: 0, ...skin }, stand);
    const cloth = el('path', { fill: 'var(--sa-cloth, currentColor)', stroke: 'var(--sa-cloth, currentColor)', 'stroke-width': 1.3, 'stroke-linejoin': 'round' }, stand);
    const seam = el('path', { stroke: 'var(--sa-cloth, currentColor)', 'stroke-width': 1, fill: 'none', 'stroke-linecap': 'round' }, stand);
    const tapes = ['chest', 'waist', 'hip'].map((m) => [m, el('path', { stroke: ACCENT, 'stroke-width': 1.8, fill: 'none', 'stroke-linecap': 'round', opacity: 0 }, stand)]);

    // Foot on a ruler
    const foot = el('g', {}, svg);
    const wall = el('path', { d: 'M0 -8V9', stroke: LINE, 'stroke-width': 0.5, 'stroke-linecap': 'round' }, foot);
    const shoe = el('path', { fill: 'var(--sa-cloth, currentColor)', 'fill-opacity': 0.16, stroke: 'var(--sa-cloth, currentColor)', 'stroke-width': 0.28 }, foot);
    const sole = el('path', skin, foot);
    const toes = TOES.map(() => el('ellipse', { ...skin, stroke: 'var(--sa-paper, #fff)', 'stroke-width': 0.22 }, foot));
    const footRuler = el('g', { stroke: LINE, 'stroke-width': 0.14, opacity: 0.6 }, foot);
    for (let cm = 0; cm <= 33; cm += 1) el('path', { d: `M${cm} 9v${cm % 5 ? -0.7 : -1.4}` }, footRuler);
    el('path', { d: 'M0 9H33' }, footRuler);
    const footMark = el('path', { stroke: ACCENT, 'stroke-width': 0.3, 'stroke-dasharray': '0.8 0.6', fill: 'none' }, foot);
    const footText = el('text', { ...text, 'font-size': 2.1, 'text-anchor': 'middle', fill: ACCENT, 'font-weight': 700 }, foot);
    wall.style.opacity = 0.7;

    let kind = 'top';
    let now = null;
    let goal = null;
    let frame = 0;

    function draw(s) {
        const isFoot = kind === 'shoes';
        stand.style.display = isFoot ? 'none' : '';
        foot.style.display = isFoot ? '' : 'none';
        if (isFoot) {
            svg.setAttribute('viewBox', '-2 -10 37 24');
            const L = s.foot;
            const out = s.gap * 0.18;
            sole.setAttribute('d', curve(SOLE.map(([x, y]) => [x * L, y * L])));
            toes.forEach((t, i) => set(t, { cx: n1(TOES[i][0] * L * 100) / 100, cy: n1(TOES[i][1] * L * 100) / 100, rx: n1(TOES[i][2] * L * 100) / 100, ry: n1(TOES[i][3] * L * 100) / 100 }));
            shoe.setAttribute('d', curve(SHOE.map(([x, y]) => [x * (L + 0.7 + out * 2) - 0.35, y * L * 1.02 + Math.sign(y) * out * 0.4])));
            shoe.style.opacity = s.dressed;
            set(footMark, { d: `M${n1(L * 10) / 10} -7.5V9` });
            set(footText, { x: n1(L), y: 12 });
            footText.textContent = digits(n1(L));
            return;
        }
        svg.setAttribute('viewBox', '-74 0 148 220');
        const b = bodyPaths(s);
        trunk.setAttribute('d', b.trunk);
        set(armL, { d: b.armL, 'stroke-width': n1(b.armWidth) });
        set(armR, { d: b.armR, 'stroke-width': n1(b.armWidth) });
        set(head, { cy: n1(b.headY), rx: n1(b.headRx), ry: n1(b.headRy) });
        shadow.setAttribute('rx', n1(s.hip * 0.3));
        const y = n1(GROUND - s.height);
        mark.setAttribute('d', `M-70 ${y}H${n1(b.headRx)}`);
        set(markText, { x: -58, y: y - 3 });
        markText.textContent = digits(Math.round(s.height));

        const wears = kind !== 'height';
        const fall = `translateY(${n1((1 - s.dressed) * -16)}px)`;
        cloth.style.display = seam.style.display = wears ? '' : 'none';
        if (wears) {
            const m = landmarks(s);
            cloth.setAttribute('d', clothPath(s, kind));
            cloth.setAttribute('fill-opacity', kind === 'coat' ? 0.3 + s.layers * 0.12 : 0.24);
            seam.setAttribute('d', kind === 'coat' ? `M0 ${n1(m.y(0.8))}V${n1(m.y(0.4))}`
                : kind === 'pants' ? `M${n1(-m.waist - s.gap * 0.6)} ${n1(m.y(0.58))}H${n1(m.waist + s.gap * 0.6)}`
                    : `M${n1(-m.neck - 1.4)} ${n1(m.y(0.835))}Q0 ${n1(m.y(0.79))} ${n1(m.neck + 1.4)} ${n1(m.y(0.835))}`);
            cloth.style.opacity = seam.style.opacity = s.dressed;
            cloth.style.transform = seam.style.transform = fall;
        }
        const m = landmarks(s);
        const at = { chest: [m.chest, 0.725], waist: [m.waist, 0.61], hip: [m.hip, 0.515] };
        for (const [name, node] of tapes) {
            const [half, f] = at[name];
            const w = half + 0.8;
            node.setAttribute('d', `M${n1(-w)} ${n1(m.y(f))}Q0 ${n1(m.y(f) + 7)} ${n1(w)} ${n1(m.y(f))}`);
            node.style.opacity = s[`tape_${name}`];
        }
    }

    function target(p) {
        const girth = estimateBody(p);
        const room = clamp(p.room ?? 0, -14, 16);
        const scale = p.type === 'shoes' ? 6 : 1;
        return {
            height: p.height || 170,
            male: p.body === 'female' ? 0 : p.body === 'male' ? 1 : 0.5,
            chest: girth.chest, waist: girth.waist, hip: girth.hip,
            foot: p.foot || 26,
            gap: clamp(3 + room * scale * 0.45, 0.3, 10),
            drop: p.type === 'top' && p.length > 0 ? (p.length - 72) * 0.9 : 0,
            legs: clamp(-(p.legs ?? 0), -3, 18),
            layers: p.layers ? 1 : 0,
            dressed: p.dressed ? 1 : 0,
            tape_chest: p.lead === 'chest' ? 1 : 0,
            tape_waist: p.lead === 'waist' ? 1 : 0,
            tape_hip: p.lead === 'hip' ? 1 : 0,
        };
    }

    // Each number closes the same share of its gap per unit of time, so changing the goal
    // halfway (dragging a slider) never jumps.
    function step(last) {
        frame = requestAnimationFrame((t) => {
            const k = 1 - Math.exp(-(Math.min(t - last, 64)) / 95);
            let moving = false;
            for (const key of Object.keys(goal)) {
                const d = goal[key] - now[key];
                if (Math.abs(d) > 0.004) { now[key] += d * k; moving = true; } else now[key] = goal[key];
            }
            draw(now);
            if (moving) step(t); else frame = 0;
        });
    }

    return {
        update(p) {
            kind = p.type || 'top';
            goal = target(p);
            if (!now || still()) {
                now = { ...goal };
                if (!still() && goal.dressed) now.dressed = 0; // the garment drops on
                draw(now);
            }
            if (!still() && !frame) step(performance.now());
        },
        destroy() {
            cancelAnimationFrame(frame);
            svg.remove();
        },
    };
}
