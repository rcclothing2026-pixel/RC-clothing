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

/**
 * The logic staff can change in the admin (saved per shop, read through readRules).
 * table: body range in cm each letter size is suggested for, from the table published on the shops'
 *   size guide page, with the gaps between sizes shared out; XS and XXL up continue its 6 cm steps.
 *   It decides the size. A garment's own width only shows how loose that size hangs, and a guide
 *   with its own body numbers beats it.
 * fit: cm a close fit takes off and a loose fit adds. layers: chest room for a thick layer under a coat.
 * minRoom: least cm a garment must measure over the chest; one cut smaller suits a smaller chest.
 * height: cm of chest that every 10 cm above or below 175 counts for, so tall people get the length.
 * correct: cm added to what we estimate from height and weight.
 */
export const DEFAULT_RULES = {
    enabled: true,
    table: Object.fromEntries(['XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', 'XXXXL'].map((size, i) => [size, {
        chest: [81 + 6 * i, 87 + 6 * i], waist: [65 + 6 * i, 71 + 6 * i], hip: [87 + 6 * i, 93 + 6 * i],
    }])),
    fit: { chest: 6, waist: 2, hip: 3 },
    layers: 4,
    minRoom: { top: 4, coat: 8, dress: 4 },
    height: 1,
    correct: { male: { chest: 0, waist: 0, hip: 0 }, female: { chest: 0, waist: 0, hip: 0 } },
};
/** Smallest and largest value each number may take; the admin forms use the same ones. */
export const RULE_LIMITS = { fit: [0, 15], layers: [0, 15], minRoom: [0, 40], height: [0, 3], correct: [-15, 15] };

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
const LIMITS = { height: [140, 210], weight: [35, 160], chest: [70, 150], waist: [50, 150], hip: [70, 160], foot: [20, 33], inseam: [55, 100] };
const FROM_TABLE = { top: ['chest'], coat: ['chest'], dress: ['chest'], pants: ['waist', 'hip'] };
const WIDTH = [30, 90]; // a flat garment, armpit to armpit; anything else is inches or a full girth
const INSOLE = [20, 36];

// Girth = k * sqrt(weight / height in m). k comes from average adult body measurements.
const GIRTH = {
    male: { chest: 15.2, waist: 13.5, hip: 14.6 },
    female: { chest: 14.7, waist: 13.3, hip: 15.8 },
};
// Shoe sizes are about 0.7 cm apart and clothes about 6 cm, so foot differences count more.
const SCALE = { chest: 1, waist: 1, hip: 1, height: 1, foot: 9 };
const euFoot = (n) => n / 1.5 - 1.5; // EU sizes are Paris points: 2/3 cm each, with about 1.5 cm of toe room
const INSEAM = 0.45; // inside leg as a share of height
const REF_HEIGHT = 175;

const ALIASES = {
    '2XL': 'XXL', '3XL': 'XXXL', '4XL': 'XXXXL', '2XS': 'XXS',
    SMALL: 'S', MEDIUM: 'M', LARGE: 'L', 'X-LARGE': 'XL', 'اسمال': 'S', 'مدیوم': 'M', 'لارج': 'L', 'ایکس لارج': 'XL',
    ONESIZE: 'FREE', 'ONE SIZE': 'FREE', 'FREE SIZE': 'FREE', FREESIZE: 'FREE', 'فری سایز': 'FREE', 'تک سایز': 'FREE',
};

/** Latin digits and Persian ی / ک, so text typed on any keyboard compares equal. */
const latinDigits = (v) => String(v ?? '')
    .replace(/ي/g, 'ی').replace(/ك/g, 'ک')
    .replace(/[۰-۹]/g, (d) => d.charCodeAt(0) - 0x06f0)
    .replace(/[٠-٩]/g, (d) => d.charCodeAt(0) - 0x0660);

export const sizeKey = (s) => {
    const k = latinDigits(s).replace(/\u200c/g, ' ').trim().toUpperCase().replace(/\s+/g, ' ');
    const bare = k.replace(/^(SIZE|سایز|EUR?)\s*(?=\S)/, '');
    return ALIASES[k] || ALIASES[bare] || bare;
};

/** "72", "72 cm", "26٫5" and "26/5" are numbers; "94 98" and "94/98" are not one number. */
export const toNumber = (v) => {
    const s = latinDigits(v).replace(/[٫,]/g, '.').replace(/(\d)\/(\d)(?!\d)/, '$1.$2').trim();
    const n = /^\d+(\.\d+)?\D*$/.test(s) ? parseFloat(s) : NaN;
    return Number.isFinite(n) ? n : null;
};

/** Body range a letter size is meant for; a joined size such as S/M covers both. Null for other names. */
function named(key, measure, rules) {
    const parts = key.split(/\s*[/-]\s*/).map((p) => rules.table[ALIASES[p] || p]?.[measure]);
    return parts.every(Boolean) ? [Math.min(...parts.map((p) => p[0])), Math.max(...parts.map((p) => p[1]))] : null;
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
/** A row's range for a measure, or null when no adult could have it (inches, a child's chart, a typo). */
const bodyRange = (row, m) => (range(row[m]) && row[m][1] >= LIMITS[m][0] && row[m][0] <= LIMITS[m][1] ? row[m] : null);

/**
 * Complete rules from whatever was saved: a missing or impossible number falls back to its default,
 * and so does a whole column of the table whose sizes do not rise.
 */
export function readRules(saved) {
    const d = DEFAULT_RULES;
    const s = saved && typeof saved === 'object' ? saved : {};
    const num = (v, lim, dflt) => (typeof v === 'number' && inside(v, lim) ? v : dflt);
    const group = (v, lim, dflt) => Object.fromEntries(Object.keys(dflt).map((k) => [k, num(v?.[k], lim, dflt[k])]));
    const sizes = Object.keys(d.table);
    const column = (m) => {
        const col = sizes.map((k) => {
            const own = bodyRange(s.table?.[k] ?? {}, m);
            return own?.every(Number.isFinite) ? own : d.table[k][m];
        });
        return col.every((c, i) => i === 0 || (c[0] > col[i - 1][0] && c[1] > col[i - 1][1] && c[0] >= col[i - 1][1] - 2)) ? col : sizes.map((k) => d.table[k][m]);
    };
    const [chest, waist, hip] = ['chest', 'waist', 'hip'].map(column);
    return {
        enabled: s.enabled !== false,
        table: Object.fromEntries(sizes.map((k, i) => [k, { chest: chest[i], waist: waist[i], hip: hip[i] }])),
        fit: group(s.fit, RULE_LIMITS.fit, d.fit),
        layers: num(s.layers, RULE_LIMITS.layers, d.layers),
        minRoom: group(s.minRoom, RULE_LIMITS.minRoom, d.minRoom),
        height: num(s.height, RULE_LIMITS.height, d.height),
        correct: { male: group(s.correct?.male, RULE_LIMITS.correct, d.correct.male), female: group(s.correct?.female, RULE_LIMITS.correct, d.correct.female) },
    };
}

/** { type, rows } from either chart form; a missing or unknown type is worked out from the rows. */
export function readChart(chart) {
    const rows = (Array.isArray(chart) ? chart : Array.isArray(chart?.rows) ? chart.rows : []).filter(Boolean);
    if (TYPES[chart?.type]) return { type: chart.type, rows };
    const has = (m) => rows.some((r) => bodyRange(r, m));
    if (has('foot') || rows.some((r) => inside(r.insole, INSOLE))) return { type: 'shoes', rows };
    if (has('chest') || rows.some((r) => r.width > 0)) return { type: 'top', rows };
    if (has('waist') || has('hip')) return { type: 'pants', rows };
    return { type: has('height') ? 'height' : 'top', rows };
}

/**
 * Rows for sizes this product really sells, smallest first, or [] when the chart cannot
 * give advice. `fits[measure]` is the body range each size suits; every returned row has
 * the same measures, so sizes are compared like for like.
 * A chart with a chosen type may hold letter sizes alone: those follow the shop's body table,
 * and so do sizes on sale that the chart leaves out or leaves blank (`unlisted`). Numbers nobody
 * can use (inches, children's sizes) are not «no numbers»: such a chart gives no advice.
 */
export function usableRows(chart, productSizes, rules = DEFAULT_RULES) {
    if (!rules.enabled) return [];
    const sold = new Map((productSizes || []).map((s) => [sizeKey(s), s]));
    const { type, rows: all } = readChart(chart);
    const measures = Object.keys(TYPES[type].by);
    const rows = all
        .map((r) => ({ ...r, key: sizeKey(r.size) }))
        .filter((r, i, list) => sold.has(r.key) && list.findIndex((o) => o.key === r.key) === i)
        .map((r) => ({ ...r, size: sold.get(r.key) }));

    // A shoe's printed length may not be the foot: learn the extra length from the EU sizes, or allow 1 cm when the sizes are not EU numbers.
    const extras = rows.filter((r) => inside(r.insole, INSOLE) && isEuShoe(r.key)).map((r) => r.insole - euFoot(shoeKey(r.key)));
    const extra = extras.length ? extras.reduce((a, b) => a + b, 0) / extras.length : 1;

    const blank = TYPES[chart?.type] && all.every((r) => ['width', 'insole', ...MEASURES].every((k) => r[k] === undefined || r[k] === null || r[k] === ''));
    for (const r of rows) {
        r.fits = {};
        for (const m of measures) if (bodyRange(r, m)) r.fits[m] = r[m];
        if (measures.includes('foot') && !r.fits.foot && inside(r.insole, INSOLE)) r.fits.foot = [r.insole - extra, r.insole - extra];
        const chest = named(r.key, 'chest', rules);
        if (measures.includes('chest') && !r.fits.chest && inside(r.width, WIDTH) && chest) {
            const hi = Math.min(chest[1], 2 * r.width - (rules.minRoom[type] ?? rules.minRoom.top));
            r.fits.chest = [Math.min(chest[0], hi), hi];
            r.cut = true; // the top of this range is the garment's limit, not a middle value
        } else if (blank) {
            for (const m of FROM_TABLE[type] ?? []) if (named(r.key, m, rules)) r.fits[m] = named(r.key, m, rules);
        }
    }

    // The measure most sizes have leads; ties follow the order in TYPES.
    const count = (m) => rows.filter((r) => r.fits[m]).length;
    const lead = measures.reduce((best, m) => (count(m) > count(best) ? m : best));
    const kept = rows.filter((r) => r.fits[lead]);
    // One size alone only makes sense when its range is known, not guessed from its width.
    if (!kept.length || (kept.length === 1 && !range(kept[0][lead]))) return [];

    // The body table has no heights, so a second opinion by height gives way to a size the chart leaves out.
    const inAll = (list) => measures.filter((m) => list.every((r) => r.fits[m]));
    const every = [...kept, ...unlistedRows(kept, sold, inAll(kept).filter((m) => m === lead || m !== 'height'), lead, rules)];
    const shared = inAll(every);
    return every
        .map((r) => ({ ...r, type, lead, fits: Object.fromEntries(shared.map((m) => [m, r.fits[m]])) }))
        .sort((a, b) => middle(a.fits[lead]) - middle(b.fits[lead]));
}

/**
 * Rows for letter sizes on sale that the chart leaves out, so nobody is sent to the next size that
 * happens to be listed. They follow the body table, moved as far as the nearest listed size is from
 * it: a garment that is cut small is cut small in every size. A smaller size meets the lower edge
 * of that listed size and a larger one its upper edge; beside single numbers it is one number too,
 * so a range never wins by being wide. Trousers take its inside leg too.
 */
function unlistedRows(rows, sold, measures, lead, rules) {
    const at = (key, m) => named(key, m, rules);
    const known = rows.filter((r) => measures.every((m) => at(r.key, m)));
    if (!known.length) return [];
    return [...sold].filter(([key]) => !rows.some((r) => r.key === key) && measures.every((m) => at(key, m))).map(([key, size]) => {
        const gap = (r) => Math.abs(middle(at(r.key, lead)) - middle(at(key, lead)));
        const near = known.reduce((a, b) => (gap(b) < gap(a) ? b : a));
        const smaller = middle(at(key, lead)) < middle(at(near.key, lead));
        const moved = (m) => {
            const [own, its, table] = [at(key, m), near.fits[m], at(near.key, m)];
            const cut = near.cut && m === 'chest'; // only the upper edge is known of a garment's width
            if (its[0] === its[1] && !cut) return [0, 0].map(() => middle(own) + its[0] - middle(table));
            const edge = smaller && !cut ? 0 : 1;
            return own.map((v) => v + its[edge] - table[edge]);
        };
        return { key, size, unlisted: true, inseam: near.inseam, fits: Object.fromEntries(measures.map((m) => [m, moved(m)])) };
    });
}

/**
 * What to ask the shopper, or null when no advice is possible.
 * ask: 'foot' = foot length or a shoe they already wear; 'height' = height only;
 *      'body' = height, weight and body type.
 * measures: worth offering as optional exact input. fit / layers: whether to ask those questions.
 */
export function needs(chart, productSizes, rules = DEFAULT_RULES) {
    const [row] = usableRows(chart, productSizes, rules);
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
export function advise(chart, productSizes, person, rules = DEFAULT_RULES) {
    const rows = usableRows(chart, productSizes, rules);
    const p = person || {};
    if (!rows.length) return null;
    const { type, lead } = rows[0];
    const rule = TYPES[type];
    const known = inside(p.height, LIMITS.height) && inside(p.weight, LIMITS.weight);

    const body = {};
    for (const m of Object.keys(rows[0].fits)) {
        if (inside(p[m], LIMITS[m])) body[m] = p[m];
        else if (known && GIRTH.male[m]) body[m] = (GIRTH[p.body] || GIRTH.male)[m] * Math.sqrt(p.weight / (p.height / 100)) + (rules.correct[p.body] ?? rules.correct.male)[m];
    }
    if (!(lead in body)) return null;

    const leg = !rule.inseam ? null : inside(p.inseam, LIMITS.inseam) ? p.inseam : inside(p.height, LIMITS.height) ? p.height * INSEAM : null;
    // Tall people need the length a size up brings. Cropped cuts (under 55 cm) are meant to be short.
    const listed = rows.filter((r) => !r.unlisted);
    const long = rule.length && lead === 'chest' && known && listed.every((r) => r.length >= 55);
    const tall = long ? (rules.height * Math.max(-15, Math.min(15, p.height - REF_HEIGHT))) / 10 : 0;
    const fit = { snug: -1, loose: 1 }[p.fit] ?? 0;
    const girth = 'chest' in body && listed.every((r) => inside(r.width, WIDTH)) ? suitedGirth(listed) : null;
    const scored = rows.map((r) => {
        let cost = 0;
        let weights = 0;
        const rooms = {};
        let slack = 0;
        for (const m of Object.keys(body)) {
            const [lo, hi] = r.fits[m];
            const extra = m === 'chest' && rule.layers && p.layers ? rules.layers : 0;
            const want = body[m] + extra + (rule.fit ? fit * (rules.fit[m] ?? 0) : 0);
            const distance = (x) => (x > hi ? hi - x : x < lo ? lo - x : 0);
            const aim = m === lead ? want + tall : want;
            const room = distance(aim);
            const weight = m === lead ? 1 : rule.by[m];
            // Too tight is worse than too loose. Inside a range, being near its middle is a little better.
            cost += weight * SCALE[m] * (Math.abs(room) * (room < 0 ? 1.4 : 1) + (hi > lo ? 0.25 * Math.abs((lo + hi) / 2 - aim) : 0));
            weights += weight;
            if (m === lead) slack = SCALE[lead] * distance(want);
            // With the garment's width known, say how it really hangs, not how far off the table it is.
            rooms[m] = Math.round((m === 'chest' && girth && !r.unlisted ? 2 * r.width - girth(want) : distance(want)) * 10) / 10;
        }
        cost /= weights;
        // Trousers can be hemmed but not let down, so only legs that are too short count.
        const legs = leg && r.inseam > 0 ? Math.round(r.inseam - leg) : null;
        if (legs !== null && legs < -3) cost += 0.3 * (-legs - 3);
        const [lo, hi] = r.fits[lead];
        return { size: r.size, width: r.width, length: r.length, fits: r.fits, room: rooms[lead], rooms, legs, cost, slack, exact: hi > lo || !!r.cut };
    });

    // A dead heat goes to the larger size: too tight is the worse mistake.
    const [first, next] = [...scored].reverse().sort((a, b) => (Math.abs(a.cost - b.cost) < 1e-6 ? 0 : a.cost - b.cost));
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
        complete: isComplete(rows, productSizes),
        rows: scored.map(({ cost, slack, exact, ...r }) => r),
    };
}

/** Whether every size the product sells has a usable row; if not, the last row is not the largest size. */
const isComplete = (rows, productSizes) => new Set((productSizes || []).map(sizeKey)).size === rows.length;

/**
 * The garment girth that suits a chest, going by how this garment is cut: between two sizes in
 * proportion, and past the smallest or largest size cm for cm.
 */
function suitedGirth(rows) {
    const pts = rows.map((r) => [middle(r.fits.chest), 2 * r.width]).sort((a, b) => a[0] - b[0]);
    return (chest) => {
        const i = pts.findIndex(([c]) => c >= chest);
        const [c, g] = pts[i < 0 ? pts.length - 1 : i];
        if (i <= 0 || c === chest) return g + chest - c;
        const [c0, g0] = pts[i - 1];
        return g0 + ((g - g0) * (chest - c0)) / (c - c0);
    };
}

/** Turns a free-form table (header row + cells) into chart rows; [] if it has no known columns. */
export function chartFromTable(columns, rows) {
    const find = (re) => (columns || []).findIndex((c) => re.test(latinDigits(c).trim()));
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
        // «پاچه» is a trouser leg and «پاشنه» a heel, not a foot.
        foot: find(/^(طول|اندازه|سانت)\S*\s*(کف\s*)?پا(ی)?(?![\u0621-\u06cc])|^foot/i),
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
            const n = latinDigits(r?.[at[m]]).split(/[–—~-]|تا|الی|\bto\b/i).map(toNumber);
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

    const out = (status, first, second = null) => ({ type: rows[0].type, size: first, second, status, approximate: true, complete: isComplete(rows, productSizes) });
    const byFoot = brand.measures === 'foot' ? advise(chart, productSizes, { foot: cm }) : null;
    const eu = rows.map((r, i) => ({ i, size: r.size, span: euSpan(r.size) })).filter((r) => r.span).sort((a, b) => a.span[0] - b.span[0]);
    if (!eu.length) return byFoot && out(byFoot.status, byFoot.size, byFoot.second);

    const gap = ({ span: [lo, hi] }) => Math.max(lo - worn, worn - hi, 0);
    const near = Math.min(...eu.map(gap));
    const [below] = eu.filter((r) => r.span[1] < worn).slice(-1);
    const above = eu.find((r) => r.span[0] > worn);
    if (near > 0.8 && !(below && above)) return below ? out('too_big', below.size) : out('too_small', above.size);
    // Two when it is halfway, or when the size itself is not sold but smaller and larger ones are.
    const picks = near > 0.8 ? [below, above] : eu.filter((r) => gap(r) - near < 0.05);
    const other = eu.find((r) => r.size === byFoot?.size);
    if (other && picks.length === 1 && Math.abs(other.i - picks[0].i) === 1) picks.push(other);
    const [first, second] = picks.sort((a, b) => b.span[0] - a.span[0]).map((r) => r.size);
    return out(second ? 'between' : 'good', first, second);
}

/** The EU shoe numbers a size name covers: "42" is [42, 42], "39-42" is [39, 42]. Null for other names. */
function euSpan(name) {
    const joined = sizeKey(name).match(/^(\d{2}(?:[.٫]5)?)\s*[-–/]\s*(\d{2}(?:[.٫]5)?)$/);
    const span = joined ? [toNumber(joined[1]), toNumber(joined[2])] : [shoeKey(name), shoeKey(name)];
    return span[0] >= 30 && span[1] <= 50 && span[1] >= span[0] ? span : null;
}

function isEuShoe(name) {
    const span = euSpan(name);
    return !!span && span[0] === span[1];
}

/** "42 2/3", "42⅔" and "۴۲٫۶۷" are the same size. */
function shoeKey(v) {
    const s = latinDigits(v).replace(/^\s*EUR?\s*/i, '').replace('⅔', ' 2/3').replace('⅓', ' 1/3').replace('½', ' 1/2').trim();
    const m = s.match(/^(\d+)\s+(\d)\/(\d)$/);
    const n = m ? Number(m[1]) + Number(m[2]) / Number(m[3]) : toNumber(s);
    return n === null ? null : Math.round(n * 10) / 10;
}
