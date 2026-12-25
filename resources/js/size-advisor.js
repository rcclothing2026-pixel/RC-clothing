// The «find my size» dialog. All wording comes from Blade (config.t), so both shops share this file.
// The answers stay in localStorage on this device; nothing is sent anywhere.
import { advise, adviseFromShoe, needs, readChart, readRules, shoeTable, toNumber } from './size-advisor-core.js';
import { createFigure } from './size-advisor-figure.js';
import { SHOE_BRANDS } from './size-shoe-brands.js';

const KEY = 'size_advisor_v1';
// Same ranges as LIMITS in the core, which drops anything outside them.
const LIMITS = { height: [140, 210], weight: [35, 160], chest: [70, 150], waist: [50, 150], hip: [70, 160], foot: [20, 33], inseam: [55, 100] };
const BLANK = { height: '', weight: '', chest: '', waist: '', hip: '', foot: '', inseam: '', body: '', fit: 'regular', layers: false };
// Cm of room that puts a dot at the end of its tight-to-loose track.
const TRACK_CM = { chest: 8, waist: 8, hip: 8, height: 10, foot: 1.5 };
const within = (key, v) => Number.isFinite(v) && v >= LIMITS[key][0] && v <= LIMITS[key][1];

// Only values that pass are kept, so a tampered or old entry cannot break the page.
function load(brands) {
    try {
        const p = JSON.parse(localStorage.getItem(KEY));
        const out = {};
        for (const key of Object.keys(LIMITS)) if (within(key, p[key])) out[key] = p[key];
        // A shoe of another brand is remembered as brand and size, never as a foot length.
        if (Object.keys(brands).includes(p.brand) && typeof p.shoeSize === 'string' && /^[\d .\/⅓⅔½]{1,8}$/.test(p.shoeSize)) {
            Object.assign(out, { footMode: 'shoe', brand: p.brand, shoeSize: p.shoeSize });
        }
        if (!Object.keys(out).length) return null;
        out.body = ['male', 'female'].includes(p.body) ? p.body : '';
        out.fit = ['snug', 'loose'].includes(p.fit) ? p.fit : 'regular';
        out.layers = p.layers === true;
        return out;
    } catch {
        return null;
    }
}

function store(person) {
    try {
        if (person) localStorage.setItem(KEY, JSON.stringify(person));
        else localStorage.removeItem(KEY);
    } catch { /* private mode: the answers just are not remembered */ }
}

export default function sizeAdvisor({ chart, sizes, fa, t, rules: saved = null, brands = SHOE_BRANDS }) {
    const rules = readRules(saved); // the shop's own numbers, or the defaults
    let figure = null; // outside the reactive state: Alpine must not wrap the SVG nodes
    const type = readChart(chart).type;
    return {
        t,
        brands,
        need: needs(chart, sizes, rules),
        open: false,
        tab: 'advisor',
        step: 1,
        back: false, // which way the last step change went, for the slide
        preview: null, // a size tapped in the comparison; only the drawing follows it
        // Blank until the shopper moves a slider or types: no result from defaults.
        ...BLANK,
        footMode: 'cm', // or 'shoe': work the length out from a shoe they already wear
        brand: '',
        shoeSize: '',
        fromShoe: false,
        result: null,
        soldOut: false,
        pick: '', // the size the main button selects; '' when nothing in stock can be offered
        canNotify: false,
        saved: false,
        error: '',

        init() {
            const person = load(brands);
            if (person) this.fill(person);
            this.$nextTick(() => this.announce(person && this.work()));
        },
        announce(result) {
            // A one-size item has no «your size», and a size that may be too tight or too loose is not shown without that warning.
            const fits = sizes.length > 1 && ['good', 'between'].includes(result?.status);
            window.dispatchEvent(new CustomEvent('size-advisor-state', {
                detail: { usable: !!this.need, mine: fits ? result.size : null },
            }));
        },
        fill(person) {
            for (const [key, value] of Object.entries(person)) {
                this[key] = key in LIMITS ? this.num(value) : value;
            }
            this.saved = true;
        },
        person() {
            const out = { body: this.body, fit: this.fit, layers: this.layers };
            for (const key of Object.keys(LIMITS)) {
                const value = toNumber(this[key]);
                if (within(key, value)) out[key] = value;
            }
            if (this.footMode === 'shoe' && this.brand && this.shoeSize) Object.assign(out, { brand: this.brand, shoeSize: this.shoeSize });
            return out;
        },
        byShoe() {
            return this.need?.ask === 'foot' && this.footMode === 'shoe';
        },
        work() {
            // Never guess men or women for the shopper: the estimate would be wrong.
            if ((this.byShoe() || this.need?.ask === 'body') && !this.body) return null;
            if (!this.byShoe()) return advise(chart, sizes, this.person(), rules);
            // No rows and no cm: brands measure differently, so there is nothing to compare per size.
            const r = adviseFromShoe(chart, sizes, this.brands[this.brand], this.body, this.shoeSize);
            return r && { ...r, lead: 'foot', rows: [] };
        },

        num(value) {
            const s = String(value ?? '');
            return fa ? s.replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]).replace('.', '٫') : s;
        },
        value(text, fallback) {
            return toNumber(text) ?? fallback;
        },
        say(key, params = {}) {
            return Object.entries(params).reduce((s, [k, v]) => s.replaceAll(`:${k}`, v), this.t[key]);
        },

        show() {
            this.open = true;
            this.tab = 'advisor';
            this.error = '';
            if (this.saved && !this.calculate()) this.step = 1;
            document.documentElement.style.overflow = 'hidden';
        },
        hide() {
            if (!this.open) return;
            this.open = false;
            document.documentElement.style.overflow = '';
        },
        switchTab(tab) {
            this.tab = tab;
            this.$nextTick(() => this.$refs[`tab_${tab}`].focus());
        },
        go(step) {
            this.back = step < this.step;
            this.step = step;
            this.error = '';
            this.$nextTick(() => this.focusWhenShown(step === 1 ? `step1_${this.need.ask}` : `step${step}`));
        },
        // WebKit: the new step can still be display:none here, and a hidden heading takes no focus.
        focusWhenShown(ref, tries = 20) {
            const el = this.$refs[ref];
            if (!el) return;
            el.focus();
            if (document.activeElement !== el && tries) setTimeout(() => this.focusWhenShown(ref, tries - 1), 20);
        },
        // Sizes without measurements: the end of the table is not the end of the range.
        outOfRange(key) {
            return this.result.complete === false ? `partial_${key}` : key;
        },

        // Only brands that have a table for this shopper's group.
        brandList() {
            return Object.entries(this.brands)
                .filter(([, b]) => this.body && shoeTable(b, this.body).length)
                .map(([id]) => ({ id, label: this.brandName(id) }));
        },
        brandName(id) {
            const b = this.brands[id];
            return (fa && b?.labelFa) || b?.label || '';
        },
        hasBrands() {
            return Object.keys(this.brands).length > 0;
        },
        shoeSizes() {
            if (!this.body) return [];
            return shoeTable(this.brands[this.brand], this.body).map(([size]) => String(size));
        },
        setBody(body) {
            this.body = body;
            this.shoeSize = '';
            if (!this.shoeSizes().length) this.brand = '';
        },
        // The surer way, offered next to a brand-based answer.
        measureFoot() {
            this.footMode = 'cm';
            this.go(1);
        },

        heightOk() {
            const h = toNumber(this.height);
            this.error = h === null ? this.t.errHeight : within('height', h) ? '' : this.t.errRange;
            return !this.error;
        },
        measuresOk() {
            const h = toNumber(this.height);
            const w = toNumber(this.weight);
            this.error = h === null || w === null ? this.t.errMissing
                : !within('height', h) || !within('weight', w) ? this.t.errRange
                    : this.body ? '' : this.t.errBody;
            return !this.error;
        },
        // An optional exact measurement must be valid or empty: never silently ignored.
        extrasOk() {
            const bad = this.need.measures.find((m) => String(this[m]).trim() && !within(m, toNumber(this[m])));
            this.error = bad ? this.say('errMeasure', { measure: this.t.measures[bad], min: this.num(LIMITS[bad][0]), max: this.num(LIMITS[bad][1]) }) : '';
            return !bad;
        },
        next() {
            if (!this.measuresOk()) return;
            if (this.need.fit || this.need.layers || this.need.measures.length) this.go(2);
            else this.submit();
        },
        submit() {
            if (this.byShoe()) {
                if (!this.body) {
                    this.error = this.t.errBody;
                    return;
                }
                if (!this.brand || !this.shoeSize) {
                    this.error = this.t.errShoe;
                    return;
                }
                if (!this.calculate()) this.error = this.t.errShoeNone;
                else this.go(3);
                return;
            }
            if (this.need.ask === 'foot') {
                if (!within('foot', toNumber(this.foot))) {
                    this.error = this.t.errFoot;
                    return;
                }
            } else if (this.need.ask === 'height') {
                if (!this.heightOk()) return;
            } else if (!this.measuresOk() || !this.extrasOk()) {
                return;
            }
            if (this.calculate()) this.go(3);
        },
        calculate() {
            const result = this.work();
            if (!result) return false;
            this.fromShoe = this.byShoe();
            this.result = result;
            this.preview = null;
            this.back = false;
            this.step = 3;
            this.offer();
            this.saved = true;
            store(this.person());
            this.announce(result);
            return true;
        },
        clear() {
            store(null);
            Object.assign(this, BLANK, { footMode: 'cm', brand: '', shoeSize: '', fromShoe: false, result: null, preview: null, saved: false });
            this.announce(null);
            this.go(1);
        },

        // The size drawn on the figure: the tapped one, else the recommendation.
        shown() {
            return this.preview ?? this.result?.size;
        },
        figureParams() {
            const given = (key) => {
                const value = toNumber(this[key]);
                return within(key, value) ? value : undefined;
            };
            const result = this.step === 3 ? this.result : null;
            const row = result?.rows.find((r) => r.size === this.shown());
            const shoes = type === 'shoes';
            const foot = this.byShoe() ? undefined : given('foot');
            return {
                type,
                height: given('height'),
                weight: given('weight'),
                body: this.body || undefined,
                chest: given('chest'),
                waist: given('waist'),
                hip: given('hip'),
                foot,
                lead: result?.lead,
                room: row?.room ?? 0,
                length: row?.length,
                legs: row?.legs ?? 0,
                layers: this.layers,
                dressed: !!result,
                // A figure in cm is shown only for a number the shopper gave, never a default or a brand's.
                measured: shoes ? foot !== undefined : given('height') !== undefined,
            };
        },
        draw(host) {
            const params = this.figureParams(); // read first, so every change redraws
            if (!this.open || !host) return;
            figure ??= createFigure(host, { digits: (n) => this.num(n) });
            host.classList.toggle('sa-nocm', !params.measured);
            figure.update(params);
        },
        // 0 is the tight end of the track, 100 the loose end.
        dot(row) {
            const { lead } = this.result;
            const room = row.rooms[lead] ?? row.room;
            return Math.round(50 + Math.max(-1, Math.min(1, room / TRACK_CM[lead])) * 46);
        },
        trackEnd(end) {
            const suffix = this.suffix(this.result?.lead);
            return this.t[`${end}${suffix}`];
        },

        oneSize() {
            return this.result?.rows.length === 1;
        },
        headline() {
            const r = this.result;
            if (!r) return '';
            if (sizes.length > 1) return r.size;
            return this.t[{ too_big: 'oneTight', too_small: 'oneLoose' }[r.status] ?? 'oneFits'];
        },
        // Shoes and height charts have their own words: «کوچک», «کوتاه» instead of «تنگ».
        suffix(measure) {
            return ['foot', 'height'].includes(measure) ? `_${measure}` : '';
        },
        shoeReason() {
            const r = this.result;
            const out = [this.say('fromShoe', { size: this.num(this.shoeSize), brand: this.brandName(this.brand) })];
            if (r.status === 'between') {
                const larger = toNumber(r.size) > toNumber(r.second);
                out.push(this.say(larger ? 'between_shoe' : 'between_foot', { size: r.size, second: r.second, small: r.second, large: r.size }));
            } else {
                out.push(this.say(r.status === 'good' ? 'good_shoe' : this.outOfRange(`${r.status}_foot`), { size: r.size }));
            }
            return out.join(' ');
        },
        reason() {
            const r = this.result;
            if (!r) return '';
            if (this.fromShoe) return this.shoeReason();
            const out = [this.say(r.estimated ? 'estimated' : 'measured', { measure: this.t.measures[r.lead], value: this.num(r.estimated ? Math.round(r.value) : r.value) })];
            const plain = this.need.fit ? '' : r.lead === 'foot' ? '_foot' : '_plain';
            if (this.oneSize()) {
                const status = ['too_big', 'too_small'].includes(r.status) ? r.status : 'good';
                out.push(this.say(`${sizes.length > 1 ? 'only' : 'one'}_${status}`, { size: r.size }));
            } else if (r.status === 'between') {
                const order = r.rows.map((row) => row.size);
                const [small, large] = [r.size, r.second].sort((a, b) => order.indexOf(a) - order.indexOf(b));
                out.push(this.say(`between${plain}`, { small, large, size: r.size }));
            } else if (r.status === 'good') {
                out.push(this.say(`good${plain}`, { size: r.size, fit: this.t.fits[this.fit] }));
            } else {
                out.push(this.say(this.outOfRange(`${r.status}${this.suffix(r.lead)}`), { size: r.size }));
            }
            const legs = r.rows.find((row) => row.size === r.size)?.legs ?? 0;
            if (legs < -3) out.push(this.say('legsShort', { size: r.size }));
            if (legs > 3) out.push(this.say('legsLong', { size: r.size }));
            if (this.need.layers && this.layers) out.push(this.t.layersIncluded);
            return out.join(' ');
        },
        // How far off a measurement may be before the size is called tighter or looser.
        state(row, measure) {
            const [lo, hi] = row.fits[measure];
            // Chest room comes from the garment's own width when it is known, and 2 cm there is nothing.
            const byWidth = measure === 'chest' && row.width > 0;
            const slack = measure === 'foot' ? 0.35 : hi > lo && !byWidth ? 0.5 : 2;
            const room = row.rooms[measure] ?? 0;
            return room < -slack ? 'tighter' : room > slack ? 'looser' : 'ideal';
        },
        word(row, measure) {
            const state = this.state(row, measure);
            return this.t[state === 'ideal' ? state : `${state}${this.suffix(measure)}`];
        },
        // On the recommended size a bare «آزادتر» reads as if we advised against it.
        softWord(row, measure) {
            const key = { tighter: 'slightSnug', looser: 'slightRoomy', ideal: 'ideal' }[this.state(row, measure)];
            return this.t[key === 'ideal' ? key : `${key}${this.suffix(measure)}`];
        },
        // The lead measurement, then any other that does not sit right.
        roomText(row) {
            const { lead, size, status } = this.result;
            const soft = row.size === size && ['good', 'between'].includes(status);
            const word = (m) => (soft ? this.softWord(row, m) : this.word(row, m));
            const others = Object.keys(row.rooms)
                .filter((m) => m !== lead && this.state(row, m) !== 'ideal')
                .map((m) => `${this.t.parts[m]} ${word(m)}`);
            const first = soft && this.state(row, lead) !== 'ideal' ? `${this.t.ideal}${this.t.comma}${word(lead)}` : word(lead);
            return [first, ...others].join(this.t.comma);
        },

        // Read from the page: the colour chip and the variant stock app.js already uses.
        colour() {
            return document.querySelector('[data-product] [data-colors] [aria-pressed="true"]')?.dataset.color;
        },
        isSoldOut(size) {
            const colour = this.colour();
            return !JSON.parse(document.querySelector('[data-product]').dataset.variants)
                .some((v) => v.size === size && (!colour || v.color === colour) && v.stock > 0);
        },
        // A sold-out size is never offered: the second one if it was a close call, else back-in-stock.
        offer() {
            const r = this.result;
            this.soldOut = this.isSoldOut(r.size);
            this.pick = !this.soldOut ? r.size : r.status === 'between' && !this.isSoldOut(r.second) ? r.second : '';
            // app.js only shows the notice once the colour is known.
            const needsColour = !!document.querySelector('[data-product] [data-colors]');
            this.canNotify = !this.pick && !!document.querySelector('#back-in-stock-form') && (!needsColour || !!this.colour());
        },
        soldOutText() {
            const r = this.result;
            if (!r) return '';
            const gone = this.say(this.colour() ? 'soldOut' : 'soldOutAll', { size: r.size });
            return this.pick ? `${gone} ${this.say('soldOutAlt', { second: this.pick })}` : gone;
        },
        selectLabel() {
            return sizes.length > 1 ? this.say('select', { size: this.pick }) : this.t.selectOne;
        },
        doubtful() {
            return this.oneSize() && ['too_big', 'too_small'].includes(this.result.status);
        },
        choose(size) {
            const chip = [...document.querySelectorAll('[data-product] [data-sizes] [data-size]')]
                .find((b) => b.dataset.size === size);
            if (!chip) return;
            chip.click();
            chip.classList.add('sa-picked'); // one soft ring, from app.css
            setTimeout(() => chip.classList.remove('sa-picked'), 1600);
            this.hide();
            setTimeout(() => {
                // For a sold-out size the click opened the back-in-stock notice: go there.
                const target = document.querySelector('#back-in-stock-form:not(.hidden) input[type="tel"]') || chip;
                const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                target.scrollIntoView({ block: 'center', behavior: still ? 'auto' : 'smooth' });
                target.focus({ preventScroll: true });
            }, 50);
        },
    };
}
