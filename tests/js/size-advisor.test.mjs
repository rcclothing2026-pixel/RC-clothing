// The dialog component without a browser: what it asks, saves and says.
import test from 'node:test';
import assert from 'node:assert/strict';
import sizeAdvisor from '../../resources/js/size-advisor.js';

const saved = new Map();
globalThis.localStorage = { getItem: (k) => saved.get(k) ?? null, setItem: (k, v) => saved.set(k, v), removeItem: (k) => saved.delete(k) };
globalThis.window = { dispatchEvent: () => {} };
globalThis.CustomEvent = class {};
let stock = [];
const page = { get dataset() { return { variants: JSON.stringify(stock) }; } };
globalThis.document = { querySelector: (q) => (q === '[data-product]' ? page : q === '#back-in-stock-form' ? {} : null) };

const t = new Proxy({ measures: {}, parts: {}, fits: {} }, { get: (o, k) => o[k] ?? `[${String(k)}] :size :value :brand` });
const make = (chart, extra = {}) => {
    saved.clear();
    const c = sizeAdvisor({ chart, sizes: chart.rows.map((r) => r.size), fa: false, t, ...extra });
    c.$nextTick = () => {};
    return c;
};
const shoes = { type: 'shoes', rows: [{ size: '41', foot: [25.8, 25.8] }, { size: '42', foot: [26.5, 26.5] }] };
const brands = { acme: { label: 'Acme', labelFa: 'اکمی', measures: 'unstated', men: [['42', 27.3]] }, her: { label: 'Her', measures: 'unstated', women: [['38', 24]] } };

test('a shoe of another brand gives an approximate size and never stores a foot length', () => {
    const c = make(shoes, { brands });
    c.body = 'male';
    assert.deepEqual(c.brandList(), [{ id: 'acme', label: 'Acme' }]);
    Object.assign(c, { footMode: 'shoe', brand: 'acme', body: 'male' });
    assert.deepEqual(c.shoeSizes(), ['42']);
    c.submit();
    assert.equal(c.error.startsWith('[errShoe]'), true);
    c.shoeSize = '42';
    c.submit();
    assert.equal(c.result.size, '42');
    assert.deepEqual(c.result.rows, []);
    assert.match(c.reason(), /^\[fromShoe\].*Acme.*\[good_shoe\]/);
    const kept = JSON.parse(saved.get('size_advisor_v1'));
    assert.deepEqual([kept.brand, kept.shoeSize, kept.foot], ['acme', '42', undefined]);

    const again = sizeAdvisor({ chart: shoes, sizes: ['41', '42'], fa: false, t, brands });
    again.$nextTick = () => {};
    again.init();
    assert.equal(again.work().size, '42');
});

test('a brand with no table for this group is not offered', () => {
    const c = make(shoes, { brands });
    assert.deepEqual(c.brandList(), []); // nothing until men or women is chosen
    c.setBody('female');
    assert.deepEqual(c.brandList().map((b) => b.id), ['her']);
    assert.deepEqual(make(shoes, { brands: {} }).brandList(), []);
});

test('nothing is worked out until the shopper has answered', () => {
    const c = make({ type: 'top', rows: [{ size: 'M', width: 61 }, { size: 'L', width: 64 }] });
    c.next();
    assert.equal(c.result, null);
    assert.equal(saved.size, 0);
});

test('a waist given once is used again, and clearing forgets it', () => {
    const chart = { type: 'pants', rows: [{ size: 'W30', waist: [75, 77] }, { size: 'W32', waist: [80, 82] }] };
    const c = make(chart);
    Object.assign(c, { height: '178', weight: '75', waist: '۸۱', body: 'male' });
    c.submit();
    assert.equal(c.result.size, 'W32');
    const again = sizeAdvisor({ chart, sizes: ['W30', 'W32'], fa: false, t });
    again.$nextTick = () => {};
    again.init();
    assert.equal(again.waist, '81');
    again.clear();
    assert.equal(saved.size, 0);
});

test('a tampered saved entry is ignored', () => {
    const c = make(shoes);
    saved.set('size_advisor_v1', '{"foot":"<b>","height":9000}');
    c.init();
    assert.equal(c.saved, false);
});

const tee = { type: 'top', rows: [{ size: 'M', chest: [94, 98] }, { size: 'L', chest: [100, 104] }] };
const answered = (chest) => {
    const c = make(tee);
    Object.assign(c, { height: '178', weight: '75', body: 'male', chest: String(chest) });
    c.submit();
    return c;
};

test('men or women is never assumed', () => {
    const c = make(tee);
    Object.assign(c, { height: '178', weight: '75' });
    c.next();
    assert.equal(c.error.startsWith('[errBody]'), true);
    assert.equal(c.result, null);
});

test('a sold-out size is not offered; the second one only for a close call', () => {
    stock = [{ size: 'M', stock: 1 }, { size: 'L', stock: 0 }];
    const clear = answered(103);
    assert.deepEqual([clear.result.size, clear.pick, clear.canNotify], ['L', '', true]);
    stock = [{ size: 'M', stock: 0 }, { size: 'L', stock: 1 }];
    const close = answered(99);
    assert.equal(close.result.status, 'between');
    const [first, second] = [close.result.size, close.result.second];
    stock = [{ size: first, stock: 0 }, { size: second, stock: 1 }];
    close.offer();
    assert.equal(close.pick, second);
    stock = [];
});

test('previewing a size moves the drawing and leaves the recommendation alone', () => {
    stock = [{ size: 'M', stock: 1 }, { size: 'L', stock: 1 }];
    const c = answered(103);
    const other = c.result.rows.find((r) => r.size !== c.result.size);
    c.preview = other.size;
    assert.equal(c.shown(), other.size);
    assert.equal(c.figureParams().room, other.room);
    assert.equal(c.figureParams().dressed, true);
    assert.equal(c.pick, c.result.size);
    assert.ok(c.dot(other) < c.dot(c.result.rows.find((r) => r.size === c.result.size)));
    stock = [];
});

test('before an answer the figure is undressed and shows no number', () => {
    const p = make(tee).figureParams();
    assert.deepEqual([p.dressed, p.measured, p.height, p.body], [false, false, undefined, undefined]);
});

test('the recommended row never reads as a bare «looser», and a thick layer is mentioned', () => {
    const coat = { type: 'coat', rows: [{ size: 'M', width: 56, length: 90 }, { size: 'L', width: 59, length: 92 }, { size: 'XL', width: 62, length: 94 }] };
    const c = make(coat);
    Object.assign(c, { height: '180', weight: '80', body: 'male', layers: true });
    c.submit();
    const best = c.result.rows.find((r) => r.size === c.result.size);
    assert.equal(c.state(best, c.result.lead), 'looser');
    assert.equal(c.roomText(best), '[ideal] :size :value :brand[comma] :size :value :brand[slightRoomy] :size :value :brand');
    assert.match(c.reason(), /\[layersIncluded\]/);
    const snugger = c.result.rows.find((r) => r.size !== c.result.size);
    assert.match(c.roomText(snugger), /^\[tighter\]/);
    c.layers = false;
    assert.doesNotMatch(c.reason(), /layersIncluded/);
});

test('sizes without measurements are never called larger or smaller than the last row', () => {
    const chart = { type: 'top', rows: [{ size: 'S', chest: [88, 92] }, { size: 'M', chest: [94, 98] }] };
    const big = (sold) => {
        saved.clear();
        const c = sizeAdvisor({ chart, sizes: sold, fa: false, t });
        c.$nextTick = () => {};
        Object.assign(c, { height: '185', weight: '110', body: 'male', chest: '130' });
        c.submit();
        assert.equal(c.result.status, 'too_big');
        return c.reason();
    };
    assert.match(big(['S', 'M', '5XL']), /\[partial_too_big\]/);
    assert.match(big(['S', 'M', 'L']), /\[too_big\]/); // L follows the body table
    assert.match(big(['S', 'M']), /\[too_big\]/);
});

test('the product page shows «your size» only when that size fits', () => {
    const chart = { type: 'top', rows: [{ size: 'S', chest: [88, 92] }, { size: 'M', chest: [94, 98] }] };
    const told = [];
    const { CustomEvent } = globalThis;
    globalThis.CustomEvent = class { constructor(type, { detail }) { told.push(detail.mine); } };
    const c = make(chart);
    for (const chest of ['96', '93', '130', '70']) {
        Object.assign(c, { height: '180', weight: '80', body: 'male', chest });
        c.announce(c.work());
    }
    globalThis.CustomEvent = CustomEvent;
    assert.deepEqual(told, ['M', 'M', null, null]);
});
