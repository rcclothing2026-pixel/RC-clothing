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
