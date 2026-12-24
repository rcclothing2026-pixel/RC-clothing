// Admin size guide form: the measurement grid and its live «is the advisor on» line.
import { needs, readChart, readRules, sizeKey, toNumber, TYPES, usableRows } from './size-advisor-core.js';
import { PRESETS } from './size-chart-presets.js';

const RANGES = ['chest', 'waist', 'hip', 'height', 'foot'];
const LABELS = { width: 'عرض لباس', length: 'قد لباس', inseam: 'داخل پا', insole: 'طول درج‌شده در جدول برند (کفی)', chest: 'دور سینه', waist: 'دور کمر', hip: 'دور باسن', height: 'قد بدن', foot: 'طول پا' };
const TYPE_LABELS = { top: 'تی‌شرت و بالاتنه', coat: 'کت و کاپشن', dress: 'پیراهن و لباس یک‌تکه', pants: 'شلوار و دامن', height: 'بر اساس قد', shoes: 'کفش' };
const columns = (field) => (RANGES.includes(field) ? [`${field}_min`, `${field}_max`] : [field]);
const filled = (v) => String(v ?? '').trim() !== '';
const LETTERS = /^(XS|S|M|L|XL|XXL|XXXL|XXXXL)(\s*[/-]\s*(XS|S|M|L|XL|XXL|XXXL|XXXXL))?$/;

/** A grid row (strings) as the chart row the advisor reads. */
function chartRow(row) {
    const out = { size: String(row.size ?? '').trim() };
    for (const f of ['width', 'length', 'inseam', 'insole']) if (toNumber(row[f]) !== null) out[f] = toNumber(row[f]);
    for (const f of RANGES) {
        const min = toNumber(row[`${f}_min`]);
        const max = toNumber(row[`${f}_max`]);
        if ((min ?? max) !== null) out[f] = [min ?? max, max ?? min];
    }
    return out;
}

// No numbers at all: the rows follow the shop's body table («منطق پیشنهاد سایز»).
const SIZES_ONLY = { id: 'table', type: 'top', label: 'فقط سایزها، از جدول بدن فروشگاه', fields: [], rows: ['S', 'M', 'L', 'XL'].map((size) => ({ size })) };

export default function sizeChartForm({ rows, type, saved = null }) {
    const rules = readRules(saved);
    const used = Object.keys(LABELS).filter((f) => rows.some((r) => columns(f).some((k) => filled(r[k]))));
    return {
        labels: LABELS,
        types: TYPE_LABELS,
        presets: [SIZES_ONLY, ...PRESETS],
        rows,
        type: type || readChart(rows.map(chartRow)).type,
        fields: used.length ? used : ['width', 'length'],
        note: '',

        inputs() {
            return this.fields.flatMap(columns);
        },
        heading(key) {
            const [field, end] = key.split('_');
            return LABELS[field] + (end ? (end === 'min' ? ' از' : ' تا') : '');
        },
        addRow() {
            this.rows.push({ size: '' });
        },
        addField(field) {
            if (field) this.fields = Object.keys(LABELS).filter((f) => f === field || this.fields.includes(f));
        },
        removeField(field) {
            this.fields = this.fields.filter((f) => f !== field);
            for (const row of this.rows) for (const key of columns(field)) delete row[key];
        },
        usePreset(id) {
            const preset = this.presets.find((p) => p.id === id);
            if (!preset) return;
            const typed = this.rows.some((r) => Object.values(r).some(filled));
            if (typed && !window.confirm('ردیف‌هایی که نوشته‌اید با این الگو جایگزین شوند؟')) return;
            this.type = preset.type;
            this.fields = [...preset.fields];
            this.rows = preset.rows.map((r) => {
                const row = { size: r.size };
                for (const f of preset.fields) {
                    if (r[f] === undefined) continue;
                    if (RANGES.includes(f)) [row[`${f}_min`], row[`${f}_max`]] = r[f].map(String);
                    else row[f] = String(r[f]);
                }
                return row;
            });
            this.note = preset.fields.length ? 'این عددها فقط نقطهٔ شروع‌اند؛ پیش از ذخیره با خود کالا مقایسه و اصلاح کنید.' : '';
        },

        status() {
            const list = this.rows.map(chartRow).filter((r) => r.size);
            const sizes = list.map((r) => r.size);
            const keys = sizes.map(sizeKey);
            const doubled = sizes.find((s, i) => keys.indexOf(keys[i]) !== i);
            if (doubled) return { on: false, text: `سایز «${doubled}» تکراری است.` };

            if (!rules.enabled) return { on: false, text: 'پیشنهاد سایز برای کل فروشگاه خاموش است («منطق پیشنهاد سایز»).' };
            const chart = { type: this.type, rows: list };
            const usable = usableRows(chart, sizes, rules);
            const need = needs(chart, sizes, rules);
            const skipped = list.filter((r) => !usable.some((u) => u.size === r.size));
            const measures = Object.keys(TYPES[this.type].by);
            const unnamed = skipped.filter((r) => !LETTERS.test(sizeKey(r.size)) && !measures.some((m) => r[m]) && !(this.type === 'shoes' && r.insole)).map((r) => `«${r.size}»`);
            const wanted = measures.slice(0, 2).map((m) => LABELS[m]).join(' یا ');
            const why = unnamed.length ? ` سایز ${unnamed.join('، ')} نام استانداردی نیست و برای این نوع کالا ${wanted} لازم دارد.` : '';

            if (!need) return { on: false, text: `پیشنهاد سایز خاموش است: کمتر از دو ردیف قابل استفاده است. برای این نوع کالا ${wanted} بنویسید.${why}` };
            const bare = list.every((r) => Object.keys(r).length === 1);
            let text = `پیشنهاد سایز روشن است، بر اساس ${bare ? 'جدول بدن فروشگاه' : LABELS[need.lead]}.`;
            if (usable.length === 1) text += ' فقط یک ردیف دارد: برای کالای تک‌سایز مناسب است.';
            if (skipped.length) text += ` کنار گذاشته می‌شود: ${skipped.map((r) => `«${r.size}»`).join('، ')}.`;
            return { on: true, text: text + why };
        },
    };
}
