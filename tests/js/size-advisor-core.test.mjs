import test from 'node:test';
import assert from 'node:assert/strict';
import { advise, chartFromTable, adviseFromShoe, needs, readChart, sizeKey, toNumber, usableRows } from '../../resources/js/size-advisor-core.js';
import { PRESETS } from '../../resources/js/size-chart-presets.js';
import { SHOE_BRANDS } from '../../resources/js/size-shoe-brands.js';

const rows = (o) => Object.entries(o).map(([size, [width, length]]) => ({ size, width, length }));
const TEE = rows({ M: [63, 71], L: [64, 73], XL: [65, 74], XXL: [66, 76] });
const TEE_B = rows({ M: [61, 70], L: [62, 72], XL: [64, 76], XXL: [67, 78] });
const HOODIE = rows({ M: [54, 76], L: [57, 78], XL: [60, 80] });
const CROP = rows({ M: [54, 37], L: [56, 39], XL: [58, 40] });
const BODY = chartFromTable(['سایز', 'دور سینه', 'دور کمر'], [['S', '۸۸–۹۲', '72–76'], ['M', '94–98', ''], ['L', '100–104', ''], ['XL', '106–110', '']]);
const ALL = ['S', 'M', 'L', 'XL', 'XXL'];
const man = (height, weight, x = {}) => ({ height, weight, body: 'male', fit: 'regular', ...x });
const woman = (height, weight, x = {}) => ({ height, weight, body: 'female', fit: 'regular', ...x });
const charts = { TEE, TEE_B, HOODIE, CROP, BODY };
const preset = (id) => PRESETS.find((p) => p.id === id).rows;
const sizesOf = (c) => c.map((r) => r.size);

test('small people get the smallest size and big people the largest', () => {
    for (const [n, c] of Object.entries(charts)) {
        const sizes = usableRows(c, ALL).map((r) => r.size);
        assert.equal(advise(c, ALL, woman(158, 48)).size, sizes[0], n);
        assert.equal(advise(c, ALL, man(190, 115)).size, sizes.at(-1), n);
    }
});

test('size never goes down as weight goes up, or as the wanted fit gets looser', () => {
    for (const [n, c] of Object.entries(charts)) {
        const order = usableRows(c, ALL).map((r) => r.size);
        for (const h of [155, 165, 175, 185, 195]) {
            for (const fit of ['snug', 'regular', 'loose']) {
                let prev = 0;
                for (let w = 40; w <= 150; w += 1) {
                    const i = order.indexOf(advise(c, ALL, man(h, w, { fit })).size);
                    assert.ok(i >= prev, `${n} ${h}cm ${w}kg ${fit}`);
                    prev = i;
                }
            }
            for (let w = 40; w <= 150; w += 5) {
                const [a, b, d] = ['snug', 'regular', 'loose'].map((fit) => order.indexOf(advise(c, ALL, man(h, w, { fit })).size));
                assert.ok(a <= b && b <= d, `${n} ${h} ${w}`);
            }
        }
    }
});

test('a measured chest beats the estimate', () => {
    const r = advise(BODY, ALL, man(178, 75, { chest: 108 }));
    assert.equal(r.size, 'XL');
    assert.equal(r.estimated, false);
});

test('someone beyond the chart is told so', () => {
    assert.equal(advise(HOODIE, ALL, man(185, 140)).status, 'too_big');
    assert.equal(advise(BODY, ALL, woman(150, 36)).status, 'too_small');
});

test('only sizes the product sells are suggested', () => {
    assert.deepEqual(usableRows(TEE, ['M', 'L']).map((r) => r.size), ['M', 'L']);
    assert.equal(advise(TEE, ['M', 'L'], man(190, 120)).size, 'L');
});

test('no advice for charts that do not fit the product', () => {
    assert.equal(advise(TEE, ['FREE SIZE'], man(178, 75)), null);
    assert.equal(advise(rows({ 38: [48, 39], 40: [49, 40] }), ['M', 'L', 'XL'], man(178, 75)), null);
    // Unknown size names without a chest range: the name says nothing, so stay silent.
    assert.equal(advise(rows({ 38: [48, 39], 40: [49, 40] }), ['38', '40'], man(178, 75)), null);
    assert.equal(advise([], ALL, man(178, 75)), null);
    assert.equal(advise(TEE, ALL, man(20, 75)), null);
    assert.deepEqual(chartFromTable(['مدل', 'رنگ'], [['a', 'b']]), []);
});

test('Persian digits and size aliases are read', () => {
    assert.equal(toNumber('۷۲٫۵'), 72.5);
    assert.equal(toNumber(''), null);
    assert.equal(usableRows([{ size: '2XL', width: 66 }, { size: 'xl', width: 65 }], ['XL', 'XXL']).length, 2);
});

test('new charts work with any size names once a chest range is given', () => {
    const numbered = [{ size: 'SIZE 1', chest: [84, 90] }, { size: 'SIZE 2', chest: [92, 98] }, { size: 'SIZE 3', chest: [100, 106], width: 58, length: 70 }];
    const sold = ['SIZE 1', 'SIZE 2', 'SIZE 3'];
    assert.equal(advise(numbered, sold, woman(160, 55)).size, 'SIZE 1');
    assert.equal(advise(numbered, sold, man(180, 85)).size, 'SIZE 3');
    const shirt = [{ size: '40', width: 49, chest: [92, 96] }, { size: '38', width: 48, chest: [86, 90] }];
    assert.deepEqual(usableRows(shirt, ['۳۸', '۴۰']).map((r) => r.size), ['۳۸', '۴۰']);
    assert.equal(advise(shirt, ['۳۸', '۴۰'], woman(160, 52)).size, '۳۸');
});

test('broken charts are ignored, not fatal', () => {
    for (const bad of [null, {}, 'x', [null, null], [{ size: 'M' }, { size: 'L' }], [{ size: 'M', chest: [98, 90] }, { size: 'L', chest: [0, 0] }]]) {
        assert.equal(advise(bad, ALL, man(178, 75)), null);
    }
    assert.equal(usableRows([{ size: 'M', width: 60 }, { size: 'M', width: 70 }], ALL).length, 0);
});

test('trousers are chosen by waist and hip, not chest', () => {
    const jeans = preset('jeans');
    assert.deepEqual(needs(jeans, sizesOf(jeans)), { type: 'pants', ask: 'body', lead: 'waist', measures: ['waist'], fit: true, layers: false });
    assert.equal(advise(jeans, sizesOf(jeans), man(178, 75, { waist: 81 })).size, 'W32');
    const pants = [{ size: 'SIZE 1', waist: [64, 70], hip: [90, 96] }, { size: 'SIZE 2', waist: [71, 77], hip: [97, 103] }, { size: 'SIZE 3', waist: [78, 84], hip: [104, 110] }];
    const r = advise(pants, sizesOf(pants), woman(168, 60, { waist: 74, hip: 100 }));
    assert.equal(r.size, 'SIZE 2');
    assert.equal(r.status, 'good');
    assert.deepEqual(r.rows.map((x) => Math.sign(x.room)), [-1, 0, 1]);
});

test('European number sizes work', () => {
    const w = preset('women_eu');
    assert.equal(advise(w, sizesOf(w), woman(168, 60, { chest: 88, waist: 72, hip: 97 })).size, '38');
    const m = preset('men_eu');
    assert.equal(advise(m, sizesOf(m), man(180, 80, { chest: 100, waist: 88 })).size, '50');
});

test('shoes ask only for the foot length', () => {
    const shoes = preset('shoes');
    const sizes = sizesOf(shoes);
    assert.equal(needs(shoes, sizes).ask, 'foot');
    assert.equal(advise(shoes, sizes, man(178, 75)), null);
    assert.equal(advise(shoes, sizes, { foot: 26.5 }).size, '42');
    assert.equal(advise(shoes, sizes, { foot: 26.5 }).status, 'good');
    assert.equal(advise(shoes, sizes, { foot: 26.5 }).estimated, false);
    assert.equal(advise(shoes, sizes, { foot: 31 }).status, 'too_big');
    assert.equal(advise(shoes, sizes, { foot: 26.8 }).status, 'between');
});

test('a one-size item says whether it fits', () => {
    const free = [{ size: 'FREE SIZE', chest: [82, 104] }];
    assert.equal(advise(free, ['فری سایز'], woman(165, 60)).status, 'good');
    assert.equal(advise(free, ['FREE SIZE'], man(185, 110)).status, 'too_big');
    assert.equal(advise([{ size: 'FREE SIZE', width: 60 }], ['FREE SIZE'], man(178, 75)), null);
});

test('joined and spelled-out size names are understood', () => {
    assert.equal(sizeKey('سایز ۲'), sizeKey('SIZE 2'));
    assert.equal(sizeKey('EU 42'), '42');
    assert.equal(sizeKey('لارج'), 'L');
    assert.equal(advise([{ size: 'S/M', width: 55 }, { size: 'L/XL', width: 61 }], ['S/M', 'L/XL'], man(185, 92)).size, 'L/XL');
});

test('in every preset with numbers the size never goes down as weight goes up', () => {
    for (const { id, rows: c } of PRESETS.filter((p) => p.id !== 'shoes' && p.rows.some((r) => r.chest || r.waist))) {
        const order = usableRows(c, sizesOf(c)).map((r) => r.size);
        assert.equal(order.length, c.length, id);
        for (const make of [man, woman]) {
            let prev = 0;
            for (let w = 38; w <= 150; w += 1) {
                const i = order.indexOf(advise(c, order, make(172, w)).size);
                assert.ok(i >= prev, `${id} ${w}`);
                prev = i;
            }
        }
    }
});

test('table headers for every kind of chart are recognised', () => {
    const [row] = chartFromTable(['سایز', 'عرض', 'قد', 'دور سینه', 'دور کمر', 'دور باسن', 'طول پا'], [['۳۸', '۵۰', '۷۰', '۸۶–۹۰', '70 تا 74', '95-99', '۲۳٫۸']]);
    assert.deepEqual(row, { size: '۳۸', width: 50, length: 70, chest: [86, 90], waist: [70, 74], hip: [95, 99], foot: [23.8, 23.8] });
    assert.deepEqual(chartFromTable(['سایز', 'طول پا'], [['42', '26.5']]), [{ size: '42', foot: [26.5, 26.5] }]);
});

test('the type is worked out from the rows, and a given type wins', () => {
    const of = (row) => readChart([{ size: 'M', ...row }]).type;
    assert.equal(of({ width: 60 }), 'top');
    assert.equal(of({ chest: [94, 98], waist: [78, 82] }), 'top');
    assert.equal(of({ waist: [78, 82], hip: [100, 104] }), 'pants');
    assert.equal(of({ height: [165, 172] }), 'height');
    assert.equal(of({ foot: [26, 26] }), 'shoes');
    assert.equal(readChart({ type: 'coat', rows: [{ size: 'M', width: 60 }] }).type, 'coat');
    assert.equal(readChart({ type: 'nonsense', rows: [{ size: 'M', width: 60 }] }).type, 'top');
});

test('a coat leaves room for a thick layer; a tee ignores the question', () => {
    const body = preset('letters');
    const p = { chest: 96 };
    const coat = { type: 'coat', rows: body };
    assert.equal(needs(coat, ALL).layers, true);
    assert.equal(advise(coat, ALL, man(178, 73, p)).size, 'M');
    assert.equal(advise(coat, ALL, man(178, 73, { ...p, layers: true })).size, 'L');
    assert.equal(advise({ type: 'top', rows: body }, ALL, man(178, 73, { ...p, layers: true })).size, 'M');
});

test('coat length is style, so it never changes the size', () => {
    const coat = (len) => ({ type: 'coat', rows: rows({ M: [56, len[0]], L: [58, len[1]], XL: [60, len[2]] }) });
    for (let w = 55; w < 110; w += 5) assert.equal(advise(coat([71, 73, 75]), ALL, man(195, w)).size, advise(coat([110, 110, 110]), ALL, man(195, w)).size);
});

test('trousers with a short inside leg push a tall shopper up, a long leg pushes nobody down', () => {
    const p = (a, b) => [{ size: 'SIZE 1', waist: [76, 80], inseam: a }, { size: 'SIZE 2', waist: [80, 84], inseam: b }];
    const sold = ['SIZE 1', 'SIZE 2'];
    assert.equal(advise(p(80, 80), sold, man(192, 78, { waist: 79.5 })).size, 'SIZE 1');
    assert.equal(advise(p(72, 86), sold, man(192, 78, { waist: 79.5 })).size, 'SIZE 2');
    assert.equal(advise(p(90, 96), sold, man(165, 70, { waist: 79 })).size, 'SIZE 1');
    assert.equal(advise(p(72, 86), sold, man(180, 78, { waist: 79, inseam: 86 })).rows[0].legs, -14);
});

test('height charts need only the height', () => {
    const c = [{ size: '1', height: [155, 165] }, { size: '2', height: [166, 175] }, { size: '3', height: [176, 186] }];
    const sold = ['1', '2', '3'];
    assert.equal(needs(c, sold).ask, 'height');
    assert.equal(advise(c, sold, { height: 170 }).size, '2');
    assert.equal(advise(c, sold, { height: 170 }).estimated, false);
    assert.equal(advise(c, sold, { height: 198 }).status, 'too_big');
    assert.equal(advise(c, sold, {}), null);
});

const NOX = preset('shoes_nox_unisex');
const EU = ['39', '40', '41', '42', '43', '44', '45'];

test('a printed length that is not the foot is corrected', () => {
    // NOX prints 27.3 cm for 42; a 26.5 cm foot is a 42, not a 41.
    assert.equal(advise(NOX, EU, { foot: 26.5 }).size, '42');
    assert.equal(advise(NOX, EU, { foot: 24.5 }).size, '39');
    assert.equal(advise([{ size: 'A', insole: 26 }, { size: 'B', insole: 27 }], ['A', 'B'], { foot: 26 }).size, 'B');
    assert.deepEqual(chartFromTable(['سایز', 'طول کفی'], [['42', '27.3']]), [{ size: '42', insole: 27.3 }]);
});

test('a size worn in another brand always includes the same EU number, and never strays further than one size', () => {
    for (const [id, b] of Object.entries(SHOE_BRANDS)) {
        for (const body of ['male', 'female']) {
            for (const n of ['40', '41', '42', '43', '44']) {
                const r = adviseFromShoe(NOX, EU, b, body, n);
                if (!r) continue;
                assert.equal(r.approximate, true);
                assert.ok([r.size, r.second].includes(n), `${id} ${n}`);
                assert.ok(!r.second || Number(r.size) - Number(r.second) === 1, `${id} ${n}`);
            }
        }
    }
});

test('half and third sizes, Persian digits and sizes out of reach', () => {
    const b = { measures: 'unstated', men: [['42', 27], ['42.5', 27.3], ['42 2/3', 27.4], ['48', 31]] };
    const from = (size) => adviseFromShoe(NOX, EU, b, 'male', size);
    assert.equal(from('۴۲').size, '42');
    assert.equal(from('42⅔').size, '43');
    assert.deepEqual([from('42.5').size, from('42.5').second, from('42.5').status], ['43', '42', 'between']);
    assert.equal(from('48').status, 'too_big');
    assert.equal(from('50'), null);
    assert.equal(adviseFromShoe(TEE, ALL, b, 'male', '42'), null);
    assert.equal(adviseFromShoe(NOX, EU, undefined, 'male', '42'), null);
});

test('every brand table rises in cm', () => {
    for (const [id, b] of Object.entries(SHOE_BRANDS)) {
        assert.ok(b.source.startsWith('https://'), id);
        for (const g of ['men', 'women', 'unisex'].filter((x) => b[x])) {
            b[g].forEach(([, cm], i) => assert.ok(cm > 20 && cm < 33 && (i === 0 || cm > b[g][i - 1][1]), `${id} ${g} ${i}`));
        }
    }
});

test('table headers for body height and inside leg are told apart from garment length', () => {
    assert.deepEqual(chartFromTable(['سایز', 'قد لباس', 'قد بدن', 'داخل پا'], [['1', '70', '165-172', '76']]), [{ size: '1', length: 70, inseam: 76, height: [165, 172] }]);
});
