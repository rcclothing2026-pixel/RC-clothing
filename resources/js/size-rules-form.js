// Admin «منطق پیشنهاد سایز»: the form for the advisor's rules and its live try-it box.
// Defaults, limits and the advice itself all come from the core; nothing is worked out here.
import { advise, estimateBody, readRules, toNumber } from './size-advisor-core.js';

const SIZES = Object.keys(readRules(null).table);
const faDigits = (v) => String(v).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);
/** toNumber with a minus on either side: in a right-to-left line «۲-» is how a negative number looks. */
const signed = (v) => {
    const s = String(v ?? '').replace(/[\s\u200e\u200f\u061c\u2066-\u2069]/g, '');
    const minus = /^[-−–—‐‑]|[-−–—‐‑]$/.test(s);
    const rest = s.replace(/^[-−–—‐‑]|[-−–—‐‑]$/g, '');
    if (!/^[\d۰-۹٠-٩]+([.,٫/][\d۰-۹٠-٩]+)?$/.test(rest)) return null;
    const n = toNumber(rest);
    return n === null ? null : minus ? -n : n;
};
/** The same tree with every number turned into the text of an input. */
const map = (value, fn) => (Array.isArray(value) ? value.map((v) => map(v, fn))
    : value && typeof value === 'object' ? Object.fromEntries(Object.entries(value).map(([k, v]) => [k, map(v, fn)]))
        : fn(value));
/** Numbers where the text is one; anything else is left out so the core falls back to its default. */
const parse = (form) => ({ ...map(form, signed), enabled: !!form.enabled });

export default function sizeRules({ saved, old, errors, guides }) {
    const toForm = (rules) => ({ ...map(rules, (v) => (typeof v === 'number' ? String(v) : v)), enabled: rules.enabled });
    const current = readRules(saved);
    const all = SIZES.map((size) => ({ size }));
    return {
        sizes: SIZES,
        errors,
        more: SIZES.includes('XXXXL') && Object.keys(errors).some((k) => k.includes('.XXXXL.')),
        // After a failed save the form shows what was typed.
        form: old ? { ...toForm(current), ...old, enabled: !!Number(old.enabled ?? 0) } : toForm(current),
        charts: [
            { id: 'top', name: 'فقط جدول بدن (بالاتنه)', chart: { type: 'top', rows: all }, sizes: SIZES },
            { id: 'pants', name: 'فقط جدول بدن (شلوار)', chart: { type: 'pants', rows: all }, sizes: SIZES },
            ...guides,
        ],
        test: { height: '180', weight: '78', body: 'male', chest: '', fit: 'regular', layers: false, chart: 'top' },

        error(key) {
            return this.errors[key]?.[0] ?? '';
        },
        restore() {
            const on = this.form.enabled;
            this.form = { ...toForm(readRules(null)), enabled: on };
            this.errors = {};
        },
        rules() {
            return readRules(parse(this.form));
        },
        // Boxes holding something the storefront would not use.
        ignored() {
            const typed = parse(this.form);
            const used = this.rules();
            const differs = (a, b) => (b && typeof b === 'object' ? Object.keys(b).some((k) => differs(a?.[k], b[k])) : a !== b);
            return differs(typed, used);
        },
        person() {
            const t = this.test;
            const person = { body: t.body, fit: t.fit, layers: t.layers };
            for (const key of ['height', 'weight', 'chest']) {
                const value = toNumber(t[key]);
                if (value !== null) person[key] = value;
            }
            return person;
        },
        chosen() {
            return this.charts.find((c) => String(c.id) === String(this.test.chart)) ?? this.charts[0];
        },
        advice(rules) {
            const { chart, sizes } = this.chosen();
            const r = advise(chart, sizes, this.person(), rules);
            if (!r) return rules.enabled ? '—' : 'خاموش';
            const words = { too_big: ' (ممکن است تنگ باشد)', too_small: ' (ممکن است آزاد باشد)', between: ` (بین ${r.size} و ${r.second})` };
            return r.size + (words[r.status] ?? '');
        },
        verdict() {
            return `با تنظیم فعلی: ${this.advice(current)}، با تنظیم جدید: ${this.advice(this.rules())}`;
        },
        estimate() {
            const person = this.person();
            if (!person.height || !person.weight) return 'قد و وزن را بنویسید.';
            const rules = this.rules();
            const body = estimateBody(person);
            const cm = (m) => faDigits(Math.round(person[m] > 0 ? person[m] : body[m] + rules.correct[person.body][m]));
            return `دور سینه ${person.chest ? '' : 'برآوردی '}${cm('chest')}، دور کمر برآوردی ${cm('waist')} سانتی‌متر`;
        },
    };
}
