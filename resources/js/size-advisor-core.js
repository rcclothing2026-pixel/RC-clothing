// Size advisor: the sizing logic only (no DOM, no wording).
// The same file is used by Chiaco, Racket Club and Padel Iran. Change it in all three.
//
// A chart is { type, rows }, or just the rows (then the type is worked out from them).
// Rows are one per size. Every field except `size` is optional, in cm:
//   { size, width, length, inseam, chest: [min, max], waist: [..], hip: [..], height: [..], foot: [..] }
//   width, length, inseam           the garment laid flat (inseam: inside leg)
//   chest, waist, hip, height, foot the body the size is meant for
//   insole                          shoes: a length printed by the brand that is not the bare foot
// Size names are free text. XS to XXXXL also work from `width` alone; any other name
// (38, W32, SIZE 1, FREE SIZE) needs a body range, because the name says nothing by itself.

// Middle of each chest range in the body table published on the shops' size guide page.
// Used to learn how loose a garment chart is cut, so no "loose cut" setting is needed.
const BODY_CHEST = { XS: 84, S: 90, M: 96, L: 102, XL: 108, XXL: 114, XXXL: 120, XXXXL: 126 };

const MEASURES = ['chest', 'waist', 'hip', 'height', 'foot'];

// What decides the size for each kind of product. `by`: measure -> how much it counts; the
// first one the chart has leads. Tops and coats go by the chest and trousers by waist and hip.
export const TYPES = {
    top: { by: { chest: 1, waist: 0.25, hip: 0.25, height: 0.5 }, length: true, fit: true },
    coat: { by: { chest: 1, waist: 0.25, hip: 0.25, height: 0.5 }, length: false, fit: true, layers: true },
    dress: { by: { chest: 1, waist: 0.8, hip: 0.6, height: 0.3 }, length: false, fit: true },
    pants: { by: { waist: 1, hip: 0.8, height: 0.5 }, inseam: true, fit: true },
    height: { by: { height: 1, chest: 0.5, waist: 0.3, hip: 0.3 }, fit: false },
    shoes: { by: { foot: 1 }, fit: false },
};
const LAYERS_CM = 4; // extra chest room for a thick layer worn under a coat
const LIMITS = { height: [140, 210], weight: [35, 160], chest: [70, 150], waist: [50, 150], hip: [70, 160], foot: [20, 33], inseam: [55, 100] };

// Girth = k * sqrt(weight / height in m). k comes from average adult body measurements.
const GIRTH = {
    male: { chest: 15.2, waist: 13.5, hip: 14.6 },
    female: { chest: 14.7, waist: 13.3, hip: 15.8 },
};
const FIT_CM = {
    snug: { chest: -6, waist: -2, hip: -3 },
    loose: { chest: 6, waist: 2, hip: 3 },
};
// Shoe sizes are about 0.7 cm apart and clothes about 6 cm, so foot differences count more.
const SCALE = { chest: 1, waist: 1, hip: 1, height: 1, foot: 9 };
const euFoot = (n) => n / 1.5 - 1.5; // EU sizes are Paris points: 2/3 cm each, with about 1.5 cm of toe room
const INSEAM = 0.45; // inside leg as a share of height
const REF_HEIGHT = 175; // the height at which size M has its intended length

const ALIASES = {
    '2XL': 'XXL', '3XL': 'XXXL', '4XL': 'XXXXL', '2XS': 'XXS',
    SMALL: 'S', MEDIUM: 'M', LARGE: 'L', 'X-LARGE': 'XL', 'اسمال': 'S', 'مدیوم': 'M', 'لارج': 'L', 'ایکس لارج': 'XL',
    ONESIZE: 'FREE', 'ONE SIZE': 'FREE', 'FREE SIZE': 'FREE', FREESIZE: 'FREE', 'فری سایز': 'FREE', 'تک سایز': 'FREE',
};

const latinDigits = (v) => String(v ?? '')
    .replace(/[۰-۹]/g, (d) => d.charCodeAt(0) - 0x06f0)
    .replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x0660);

export const sizeKey = (s) => {
    const k = latinDigits(s).replace(/\u200c/g, ' ').trim().toUpperCase().replace(/\s+/g, ' ');
    const bare = k.replace(/^(SIZE|سایز|EUR?)\s*(?=\S)/, '');
    return ALIASES[k] || ALIASES[bare] || bare;
};

export const toNumber = (v) => {
    const s = latinDigits(v).replace(/[٫,]/g, '.').trim();
    const n = /^\d+(\.\d+)?/.test(s) ? parseFloat(s) : NaN;
    return Number.isFinite(n) ? n : null;
};

/** Chest a letter size is meant for; a joined size such as S/M is halfway. Null for other names. */
function namedChest(key) {
    const parts = key.split(/\s*[/-]\s*/).map((p) => BODY_CHEST[ALIASES[p] || p]);
    return parts.every(Boolean) ? parts.reduce((a, b) => a + b, 0) / parts.length : null;
}

/** Likely girths (cm) for a height, weight and body type; measurements the shopper gave win. */
export function estimateBody(person) {
    const p = person || {};
    const f = Math.sqrt((p.weight || 70) / ((p.height || 170) / 100));
    const k = GIRTH[p.body] || GIRTH.male;
    return Object.fromEntries(Object.keys(k).map((m) => [m, p[m] > 0 ? p[m] : k[m] * f]));
}

const range = (v) => (Array.isArray(v) && v.length === 2 && v[0] > 0 && v[1] >= v[0] ? v : null);
const inside = (v, [lo, hi]) => Number.isFinite(v) && v >= lo && v <= hi;
const middle = ([lo, hi]) => (lo + hi) / 2;

/** { type, rows } from either chart form; a missing or unknown type is worked out from the rows. */
export function readChart(chart) {
    const rows = (Array.isArray(chart) ? chart : Array.isArray(chart?.rows) ? chart.rows : []).filter(Boolean);
    if (TYPES[chart?.type]) return { type: chart.type, rows };
    const has = (m) => rows.some((r) => range(r[m]));
    if (has('foot') || rows.some((r) => r.insole > 0)) return { type: 'shoes', rows };
    if (has('chest') || rows.some((r) => r.width > 0)) return { type: 'top', rows };
    if (has('waist') || has('hip')) return { type: 'pants', rows };
    return { type: has('height') ? 'height' : 'top', rows };
}

/**
 * Rows for sizes this product really sells, smallest first, or [] when the chart cannot
 * give advice. `fits[measure]` is the body range each size suits; every returned row has
 * the same measures, so sizes are compared like for like.
 */
export function usableRows(chart, productSizes) {
    const sold = new Map((productSizes || []).map((s) => [sizeKey(s), s]));
    const { type, rows: all } = readChart(chart);
    const measures = Object.keys(TYPES[type].by);
    const rows = all
        .map((r) => ({ ...r, key: sizeKey(r.size) }))
        .filter((r, i, list) => sold.has(r.key) && list.findIndex((o) => o.key === r.key) === i)
        .map((r) => ({ ...r, size: sold.get(r.key) }));

    // How much looser than the body this garment is cut, averaged over its sizes.
    const cut = rows.map((r) => ({ r, meant: range(r.chest) ? middle(r.chest) : namedChest(r.key) })).filter((c) => c.r.width > 0 && c.meant);
    const ease = cut.length ? cut.reduce((t, c) => t + 2 * c.r.width - c.meant, 0) / cut.length : 0;

    // Same idea for shoes whose printed length is not the foot: learn the extra length from the EU
    // sizes, or allow 1 cm when the sizes are not EU numbers.
    const extras = rows.filter((r) => r.insole > 0 && isEuShoe(r.key)).map((r) => r.insole - euFoot(shoeKey(r.key)));
    const extra = extras.length ? extras.reduce((a, b) => a + b, 0) / extras.length : 1;

    for (const r of rows) {
        r.fits = {};
        for (const m of measures) if (range(r[m])) r.fits[m] = r[m];
        if (measures.includes('foot') && !r.fits.foot && r.insole > 0) r.fits.foot = [r.insole - extra, r.insole - extra];
        if (measures.includes('chest') && !r.fits.chest && r.width > 0 && namedChest(r.key)) r.fits.chest = [2 * r.width - ease, 2 * r.width - ease];
    }

    // The measure most sizes have leads; ties follow the order in TYPES.
    const count = (m) => rows.filter((r) => r.fits[m]).length;
    const lead = measures.reduce((best, m) => (count(m) > count(best) ? m : best));
    const kept = rows.filter((r) => r.fits[lead]);
    // One size alone only makes sense when its range is known, not guessed from its width.
    if (!kept.length || (kept.length === 1 && !range(kept[0][lead]))) return [];

    const shared = measures.filter((m) => kept.every((r) => r.fits[m]));
    return kept
        .map((r) => ({ ...r, type, lead, fits: Object.fromEntries(shared.map((m) => [m, r.fits[m]])) }))
        .sort((a, b) => middle(a.fits[lead]) - middle(b.fits[lead]));
}

/**
 * What to ask the shopper, or null when no advice is possible.
 * ask: 'foot' = foot length or a shoe they already wear; 'height' = height only;
 *      'body' = height, weight and body type.
 * measures: worth offering as optional exact input. fit / layers: whether to ask those questions.
 */
export function needs(chart, productSizes) {
    const [row] = usableRows(chart, productSizes);
    if (!row) return null;
    const { type, lead } = row;
    const has = Object.keys(row.fits);
    const ask = lead === 'foot' ? 'foot' : has.length === 1 && lead === 'height' ? 'height' : 'body';
    const measures = has.filter((m) => m !== 'height' && (m !== 'foot' || ask === 'foot'));
    if (TYPES[type].inseam && row.inseam > 0) measures.push('inseam');
    return { type, ask, lead, measures, fit: TYPES[type].fit && ask === 'body', layers: !!TYPES[type].layers };
}

/**
 * person: { height, weight, body: 'male'|'female', fit: 'snug'|'regular'|'loose',
 *           layers?: true when a thick layer goes under a coat,
 *           chest?, waist?, hip?, inseam?, foot? }   exact measurements win over the estimate
 * Returns null when no advice is possible, otherwise
 * { type, size, second, status: 'good'|'between'|'too_big'|'too_small', lead, value, estimated, rows }
 * `value` is the shopper's lead measurement. `rows[].room` is cm looser (+) or tighter (-)
 * than ideal in that measurement, 0 when it sits right; `rows[].rooms` has every measurement.
 * `rows[].legs` is cm the inside leg is longer (+) or shorter (-) than the shopper's.
 */
export function advise(chart, productSizes, person) {
    const rows = usableRows(chart, productSizes);
    const p = person || {};
    if (!rows.length) return null;
    const { type, lead } = rows[0];
    const rule = TYPES[type];
    const known = inside(p.height, LIMITS.height) && inside(p.weight, LIMITS.weight);

    const body = {};
    for (const m of Object.keys(rows[0].fits)) {
        if (inside(p[m], LIMITS[m])) body[m] = p[m];
        else if (known && GIRTH.male[m]) body[m] = (GIRTH[p.body] || GIRTH.male)[m] * Math.sqrt(p.weight / (p.height / 100));
    }
    if (!(lead in body)) return null;

    const leg = !rule.inseam ? null : inside(p.inseam, LIMITS.inseam) ? p.inseam : inside(p.height, LIMITS.height) ? p.height * INSEAM : null;
    const mid = rows.find((r) => r.key === 'M' && r.length > 0);
    const scored = rows.map((r) => {
        let cost = 0;
        let weights = 0;
        const rooms = {};
        for (const m of Object.keys(body)) {
            const [lo, hi] = r.fits[m];
            const extra = m === 'chest' && rule.layers && p.layers ? LAYERS_CM : 0;
            const want = body[m] + extra + (rule.fit ? FIT_CM[p.fit]?.[m] ?? 0 : 0);
            const room = want > hi ? hi - want : want < lo ? lo - want : 0;
            const weight = m === lead ? 1 : rule.by[m];
            // Too tight is worse than too loose. Inside a range, being near its middle is a little better.
            cost += weight * SCALE[m] * (Math.abs(room) * (room < 0 ? 1.4 : 1) + (hi > lo ? 0.25 * Math.abs((lo + hi) / 2 - want) : 0));
            weights += weight;
            rooms[m] = Math.round(room * 10) / 10;
        }
        cost /= weights;
        // Cropped cuts (under 55 cm) are meant to be short, so length says nothing there.
        if (rule.length && lead === 'chest' && known && mid && mid.length >= 55 && r.length > 0) {
            cost += 0.6 * Math.abs(r.length - (mid.length + 0.3 * (p.height - REF_HEIGHT)));
        }
        // Trousers can be hemmed but not let down, so only legs that are too short count.
        const legs = leg && r.inseam > 0 ? Math.round(r.inseam - leg) : null;
        if (legs !== null && legs < -3) cost += 0.3 * (-legs - 3);
        const slack = SCALE[lead] * rooms[lead];
        const [lo, hi] = r.fits[lead];
        return { size: r.size, width: r.width, length: r.length, fits: r.fits, room: rooms[lead], rooms, legs, cost, slack, exact: hi > lo };
    });

    const [first, next] = [...scored].sort((a, b) => a.cost - b.cost);
    let status = next && next.cost - first.cost < 1 ? 'between' : 'good';
    // A size known by a range is outgrown sooner than one known only by its middle.
    if (first === scored[scored.length - 1] && first.slack < (first.exact ? -2 : -4)) status = 'too_big';
    if (first === scored[0] && first.slack > (first.exact ? 10 : 14)) status = 'too_small';

    return {
        type,
        size: first.size,
        second: status === 'between' ? next.size : null,
        status,
        lead,
        value: Math.round(body[lead] * 10) / 10,
        estimated: !inside(p[lead], LIMITS[lead]),
        rows: scored.map(({ cost, slack, exact, ...r }) => r),
    };
}

/** Turns a free-form table (header row + cells) into chart rows; [] if it has no known columns. */
export function chartFromTable(columns, rows) {
    const find = (re) => (columns || []).findIndex((c) => re.test(String(c).trim()));
    const at = {
        size: find(/سایز|size/i),
        width: find(/^عرض(?!.*(کمر|باسن|شانه|آستین|پا))|^(chest )?width/i),
        length: find(/^(قد|طول)(?!.*(پا|کفی|آستین|شانه|بدن|شخص|شما))|^length/i),
        chest: find(/دور\s*سینه|^chest(?! width)|^bust/i),
        waist: find(/دور\s*کمر|^waist/i),
        hip: find(/دور\s*(باسن|لگن)|^hips?/i),
        inseam: find(/فاق تا|داخل\s*پا|^inseam/i),
        height: find(/قد\s*(بدن|شخص|شما)|^(body )?height/i),
        insole: find(/کفی|^insole/i),
        foot: find(/^(طول|اندازه|سانت)\S*\s*(کف\s*)?پا|^foot/i),
    };
    if (at.size < 0 || ['width', 'insole', ...MEASURES].every((k) => at[k] < 0)) return [];
    return (rows || []).map((r) => {
        const out = { size: String(r?.[at.size] ?? '').trim() };
        if (at.width >= 0) out.width = toNumber(r?.[at.width]);
        if (at.length >= 0) out.length = toNumber(r?.[at.length]);
        if (at.insole >= 0) out.insole = toNumber(r?.[at.insole]);
        if (at.inseam >= 0) out.inseam = toNumber(r?.[at.inseam]);
        for (const m of MEASURES) {
            if (at[m] < 0) continue;
            const n = String(r?.[at[m]] ?? '').split(/[–—-]|تا/).map(toNumber);
            if (n.every((x) => x > 0) && n.length <= 2) out[m] = [n[0], n[n.length - 1]];
        }
        return out;
    }).filter((r) => r.size);
}

/** The sizes a brand's own table lists for this shopper: [[size, cm]]. */
export const shoeTable = (brand, body) => brand?.[body === 'female' ? 'women' : 'men'] || brand?.unisex || [];

/**
 * Size from a shoe the shopper already wears in another brand (an entry of SHOE_BRANDS).
 * Brands do not measure their cm columns alike, so cm alone can be a full size off. The EU number
 * gives the answer, and the foot length is a second opinion when that brand states it: if they
 * disagree the result is 'between', larger size first, because a tight shoe is the worse mistake.
 * Returns { type, size, second, status, approximate: true } or null.
 */
export function adviseFromShoe(chart, productSizes, brand, body, size) {
    const rows = usableRows(chart, productSizes);
    const worn = shoeKey(size);
    const cm = shoeTable(brand, body).find(([s]) => shoeKey(s) === worn)?.[1];
    if (!cm || rows[0]?.lead !== 'foot') return null;

    const out = (status, first, second = null) => ({ type: rows[0].type, size: first, second, status, approximate: true });
    const byFoot = brand.measures === 'foot' ? advise(chart, productSizes, { foot: cm }) : null;
    const eu = rows.map((r, i) => ({ i, n: shoeKey(r.key), size: r.size })).filter((r) => isEuShoe(r.size));
    if (!eu.length) return byFoot && out(byFoot.status, byFoot.size, byFoot.second);

    const gap = (r) => Math.abs(r.n - worn);
    const near = Math.min(...eu.map(gap));
    const picks = eu.filter((r) => gap(r) - near < 0.05); // two when it is halfway between them
    if (near > 0.8) return out(picks[0].n < worn ? 'too_big' : 'too_small', picks[0].size);
    const other = eu.find((r) => r.size === byFoot?.size);
    if (other && picks.length === 1 && Math.abs(other.i - picks[0].i) === 1) picks.push(other);
    const [first, second] = picks.sort((a, b) => b.n - a.n).map((r) => r.size);
    return out(second ? 'between' : 'good', first, second);
}

function isEuShoe(name) {
    const n = shoeKey(name);
    return n >= 30 && n <= 50;
}

/** "42 2/3", "42⅔" and "۴۲٫۶۷" are the same size. */
function shoeKey(v) {
    const s = latinDigits(v).replace(/^\s*EUR?\s*/i, '').replace('⅔', ' 2/3').replace('⅓', ' 1/3').replace('½', ' 1/2').trim();
    const m = s.match(/^(\d+)\s+(\d)\/(\d)$/);
    const n = m ? Number(m[1]) + Number(m[2]) / Number(m[3]) : toNumber(s);
    return n === null ? null : Math.round(n * 10) / 10;
}
