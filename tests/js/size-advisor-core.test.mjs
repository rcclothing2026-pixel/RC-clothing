import test from 'node:test';
import assert from 'node:assert/strict';
import { DEFAULT_RULES, readRules, advise, chartFromTable, adviseFromShoe, needs, readChart, sizeKey, toNumber, usableRows } from '../../resources/js/size-advisor-core.js';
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

test('the published body table decides the size, whatever the garment widths are', () => {
    const at = (c, chest, x = {}) => advise(c, ALL, man(175, 75, { chest, ...x })).size;
    for (const [n, c] of Object.entries({ TEE, TEE_B })) {
        assert.deepEqual([96, 102, 108, 114].map((v) => at(c, v)), ['M', 'L', 'XL', 'XXL'], n);
        assert.deepEqual([98, 100, 104, 106, 110, 112].map((v) => at(c, v)), ['M', 'L', 'L', 'XL', 'XL', 'XXL'], n);
    }
    assert.deepEqual([96, 102, 108].map((v) => at(HOODIE, v)), ['M', 'L', 'XL']);
    assert.equal(at(TEE, 99), 'L'); // dead heat: the larger one
});

test('a garment cut too small for its label is suggested a size up', () => {
    const small = rows({ M: [48, 66], L: [51, 68], XL: [54, 70] });
    assert.equal(advise(small, ALL, man(175, 75, { chest: 96 })).size, 'L');
    assert.equal(advise(small, ALL, man(175, 75, { chest: 90 })).size, 'M');
    const jacket = { type: 'coat', rows: small }; // a coat needs more room than a tee
    assert.equal(advise(jacket, ALL, man(175, 75, { chest: 95 })).size, 'L');
});

test('room says how the garment hangs, not how far off the table it is', () => {
    const room = (c, chest, sold = sizesOf(c)) => Object.fromEntries(advise(c, sold, man(175, 75, { chest })).rows.map((r) => [r.size, r.room]));
    assert.deepEqual(room(TEE, 102, ALL), { S: -9, M: -2, L: 0, XL: 2, XXL: 4 }); // sizes 1 cm wider each: hardly any difference
    assert.deepEqual(room(HOODIE, 102), { M: -6, L: 0, XL: 6 });
    assert.deepEqual(room(HOODIE, 90), { M: 6, L: 12, XL: 18 });
    assert.deepEqual(room(HOODIE, 112), { M: -16, L: -10, XL: -4 });
    assert.deepEqual(room(BODY, 102), { S: -10, M: -4, L: 0, XL: 4 }); // no width known: distance to the range
});

test('height moves the size by a hair, and never for cropped cuts', () => {
    const at = (c, h, chest) => advise(c, ALL, man(h, 75, { chest })).size;
    assert.deepEqual([165, 175, 195].map((h) => at(TEE_B, h, 98.2)), ['M', 'M', 'L']);
    assert.deepEqual([165, 175, 195].map((h) => at(TEE_B, h, 96)), ['M', 'M', 'M']);
    assert.deepEqual([165, 175, 195].map((h) => at(CROP, h, 98.2)), ['M', 'M', 'M']);
});

test('trouser legs and heels are not feet', () => {
    const cols = ['سایز', 'دور کمر', 'طول پاچه'];
    const legs = chartFromTable(cols, [['M', '78-82', '100'], ['L', '84-88', '102'], ['XL', '90-94', '104']]);
    assert.equal(readChart(legs).type, 'pants');
    assert.equal(needs(legs, ALL).ask, 'body');
    // «طول پا» used for the leg: 100 cm is no foot either.
    const leg = chartFromTable(['سایز', 'دور کمر', 'طول پا'], [['M', '78-82', '100'], ['L', '84-88', '102']]);
    assert.equal(readChart(leg).type, 'pants');
    assert.equal(chartFromTable(['سایز', 'طول پاشنه'], [['42', '7']]).length, 0);
    for (const h of ['طول پا', 'طول پای شما', 'اندازه کف پا', 'طول پا (سانتی‌متر)', 'طول پا(cm)']) assert.deepEqual(chartFromTable(['سایز', h], [['42', '26.5']])[0].foot, [26.5, 26.5], h);
});

test('a worn size between the sizes on sale is never called beyond them', () => {
    const b = { measures: 'unstated', unisex: Array.from({ length: 14 }, (_, i) => [String(36 + i), 22.5 + i * 0.65]) };
    const from = (names, worn) => adviseFromShoe(names.map((size, i) => ({ size, foot: [25 + i, 25 + i] })), names, b, 'male', worn);
    const brief = (r) => [r.size, r.second, r.status];
    assert.deepEqual(brief(from(['40', '42', '44'], '41')), ['42', '40', 'between']);
    assert.deepEqual(brief(from(['41', '43', '44'], '42')), ['43', '41', 'between']);
    assert.deepEqual(brief(from(['40', '41'], '44')), ['41', null, 'too_big']);
    assert.deepEqual(brief(from(['40', '41'], '37')), ['40', null, 'too_small']);
    assert.deepEqual(brief(from(['39-42', '43-46'], '42')), ['39-42', null, 'good']);
    assert.deepEqual(brief(from(['39-42', '43-46'], '43')), ['43-46', null, 'good']);
    assert.deepEqual(brief(from(['۳۹–۴۲', '۴۳–۴۶'], '40')), ['۳۹–۴۲', null, 'good']);
    assert.equal(from(['39-42', '43-46'], '48').status, 'too_big');
});

test('slash decimals, spelled-out ranges and Arabic letters are read', () => {
    assert.equal(toNumber('۲۶/۵'), 26.5);
    assert.equal(toNumber('72 cm'), 72);
    assert.equal(toNumber('94 98'), null);
    assert.equal(toNumber('94/98'), null);
    const t = (cell) => chartFromTable(['سایز', 'دور سینه'], [['M', cell]])[0].chest;
    for (const cell of ['94 الی 98', '94 الي 98', '94 ~ 98', '94 to 98', '۹۴ تا ۹۸', '94—98']) assert.deepEqual(t(cell), [94, 98], cell);
    assert.equal(t('94 98'), undefined);
    assert.deepEqual(chartFromTable(['سايز', 'دور سينه', 'دور كمر'], [['M', '94-98', '78-82']]), [{ size: 'M', chest: [94, 98], waist: [78, 82] }]);
    const foot = chartFromTable(['سایز', 'طول پا'], [['41', '۲۶/۰'], ['42', '۲۶/۵'], ['42.5', '۲۶/۹'], ['43', '۲۷/۲']]);
    assert.equal(advise(foot, ['41', '42', '42.5', '43'], { foot: 26.5 }).size, '42');
});

test('a letter size the chart leaves out follows the body table', () => {
    const pick = (c, sold, p) => { const a = advise(c, sold, p); return [a.size, a.status]; };
    // TEE_B is printed from M up while the product also sells S.
    assert.deepEqual(pick(TEE_B, ALL, woman(165, 60)), ['S', 'good']);
    assert.deepEqual(pick(TEE_B, ALL, woman(160, 55)), ['S', 'good']);
    assert.deepEqual(pick(TEE_B, ALL.slice(1), woman(165, 60)), ['M', 'good']); // S not sold
    assert.equal(advise(HOODIE, ['M', 'L', 'XL', 'XXL'], man(180, 100, { chest: 114 })).size, 'XXL');
    for (const chest of [96, 102, 108, 114]) assert.equal(advise(TEE_B, ALL, man(175, 75, { chest })).size, advise(TEE_B, ALL.slice(1), man(175, 75, { chest })).size);
    // The extra row has no length or width, and must not switch off what the listed rows say.
    assert.deepEqual([165, 175, 195].map((h) => advise(TEE_B, ALL, man(h, 75, { chest: 98.2 })).size), ['M', 'M', 'L']);
    // Cut small: S is as small for its name as M is.
    const small = rows({ M: [48, 66], L: [51, 68], XL: [54, 70] });
    assert.deepEqual(usableRows(small, ALL)[0].fits.chest, [80, 86]);
    assert.equal(advise(small, ALL, man(175, 75, { chest: 90 })).size, 'M');
    // Trousers get waist and hip; charts by body height and names the table does not know get nothing.
    const pants = { type: 'pants', rows: [{ size: 'M', waist: [77, 83], hip: [99, 105] }, { size: 'L', waist: [83, 89], hip: [105, 111] }] };
    assert.deepEqual(usableRows(pants, ['S', 'M', 'L'])[0].fits, { waist: [71, 77], hip: [93, 99] });
    const tall = { type: 'height', rows: [{ size: 'M', height: [165, 175] }, { size: 'L', height: [175, 185] }] };
    assert.deepEqual(sizesOf(usableRows(tall, ['S', 'M', 'L'])), ['M', 'L']);
    assert.deepEqual(sizesOf(usableRows(TEE, ['M', 'L', '40'])), ['M', 'L']);
    // An inside leg is still asked for, and an unlisted size does not win by having none.
    const legs = { type: 'pants', rows: [['S', 71], ['L', 83], ['XL', 89]].map(([size, w]) => ({ size, waist: [w, w + 6], inseam: 78 })) };
    assert.ok(needs({ ...legs, rows: legs.rows.slice(1) }, ['M', 'L', 'XL']).measures.includes('inseam'));
    assert.equal(advise(legs, ['S', 'M', 'L', 'XL'], man(192, 80, { waist: 84 })).size, advise({ ...legs, rows: [...legs.rows, { size: 'M', waist: [77, 83], inseam: 78 }] }, ['S', 'M', 'L', 'XL'], man(192, 80, { waist: 84 })).size);
    // Chest and height columns: the chest still decides for a size only the table knows.
    const both = { type: 'top', rows: [['M', 93, 165], ['L', 99, 175]].map(([size, c, h]) => ({ size, chest: [c, c + 6], height: [h, h + 10] })) };
    assert.equal(advise(both, ['S', 'M', 'L'], woman(165, 60)).size, 'S');
    assert.deepEqual(Object.keys(usableRows(both, ['M', 'L'])[0].fits), ['chest', 'height']);
});

test('advice says when the chart misses sizes that are on sale', () => {
    assert.equal(advise(HOODIE, ['M', 'L', 'XL'], man(180, 120)).complete, true);
    assert.equal(advise(HOODIE, ['M', 'L', 'XL', '5XL'], man(180, 120)).complete, false);
    assert.equal(adviseFromShoe(NOX, [...EU, '46'], SHOE_BRANDS.asics, 'male', '42').complete, NOX.filter((r) => [...EU, '46'].includes(r.size)).length === EU.length + 1);
});

test('charts no adult could use stay silent', () => {
    const inches = [30, 32, 34].map((n) => ({ size: `W${n}`, waist: [n, n] }));
    const kids = [['110', 110, 116], ['120', 120, 126]].map(([size, a, b]) => ({ size, height: [a, b] }));
    for (const c of [inches, kids, rows({ M: [122, 70], L: [124, 72] }), rows({ M: [22, 28], L: [23, 29] })]) assert.equal(needs(c, sizesOf(c)), null);
});

test('staff rules change the advice, and one table drives every letter size', () => {
    const at = (c, person, rules) => advise(c, ALL, person, readRules(rules)).size;
    const p = man(175, 75, { chest: 100 });
    assert.equal(at(TEE, p, null), 'L');
    const table = Object.fromEntries(Object.entries(DEFAULT_RULES.table).map(([k, v]) => [k, { ...v, chest: v.chest.map((n) => n + 4) }]));
    assert.equal(at(TEE, p, { table }), 'M');
    assert.equal(at(TEE, { ...p, chest: 96, fit: 'loose' }, { fit: { chest: 0 } }), 'M');
    assert.equal(at(TEE, { ...p, chest: 96, fit: 'loose' }, { fit: { chest: 12 } }), 'XL');
    assert.equal(advise(TEE, ALL, man(175, 75), readRules({ correct: { male: { chest: 5 } } })).value, 104.5);
    // Sizes alone: tops follow the chest column, trousers and shorts waist and hip.
    const only = (type) => ({ type, rows: ['S', 'M', 'L', 'XL'].map((size) => ({ size })) });
    assert.equal(at(only('top'), p, { table }), 'M');
    assert.deepEqual(needs(only('pants'), ALL).measures, ['waist', 'hip']);
    assert.equal(at(only('pants'), man(175, 75, { waist: 86, hip: 108 }), null), 'L');
    assert.equal(needs(only('pants').rows, ALL), null); // no type chosen: a list of sizes says nothing
    // A guide with its own body numbers beats the table.
    assert.equal(at(BODY, p, { table }), 'L');
});

test('the advisor can be switched off, and damaged rules fall back to the defaults', () => {
    assert.equal(needs(TEE, ALL, readRules({ enabled: false })), null);
    assert.equal(advise(TEE, ALL, man(175, 75), readRules({ enabled: false })), null);
    for (const bad of [null, undefined, 'x', [], { table: 5, fit: 'a', layers: '4', minRoom: { top: 900 }, height: NaN, correct: { male: null } }, { table: { M: { chest: [130, 140] } } }, { table: { M: { chest: ['93', '99'] } } }]) assert.deepEqual(readRules(bad), DEFAULT_RULES);
    assert.equal(readRules({ layers: 6 }).layers, 6);
    assert.deepEqual(readRules(JSON.parse(JSON.stringify(DEFAULT_RULES))), DEFAULT_RULES);
});

test('a chart with unusable numbers is silent, even with its type chosen', () => {
    const typed = (key, list) => ({ type: 'top', rows: list.map(([size, value]) => ({ size, [key]: value })) });
    const kids = typed('chest', [['S', [58, 62]], ['M', [62, 66]], ['L', [66, 69]]]);
    for (const chart of [kids, typed('width', [['S', 26], ['M', 27], ['L', 28]]), typed('chest', [['S', [34, 36]], ['M', [38, 40]]])]) {
        assert.equal(needs(chart, ALL), null);
        assert.equal(advise(chart, ALL, man(175, 75, { chest: 95 })), null);
    }
});

test('a blank row follows the rows around it, so the sizes stay in order', () => {
    const trousers = { type: 'pants', rows: [{ size: 'M', waist: [84, 90] }, { size: 'L', waist: [90, 96] }, { size: 'XL' }] };
    assert.deepEqual(advise(trousers, ['M', 'L', 'XL'], man(175, 80, { waist: 92 })).rows.map((r) => r.size), ['M', 'L', 'XL']);
    assert.equal(advise(trousers, ['M', 'L', 'XL'], man(175, 80, { waist: 92 })).size, 'L');
    assert.equal(advise(trousers, ['M', 'L', 'XL'], man(175, 80, { waist: 99 })).size, 'XL');
    const tops = { type: 'top', rows: [{ size: 'M', chest: [100, 106] }, { size: 'L', chest: [106, 112] }, { size: 'XL' }, { size: 'XXL', chest: [118, 124] }] };
    const at = (chest) => advise(tops, ['M', 'L', 'XL', 'XXL'], man(175, 85, { chest }));
    assert.deepEqual([at(108).size, at(108).status, at(115).size, at(121).size], ['L', 'good', 'XL', 'XXL']);
});

test('a narrower garment is never said to fit a bigger person', () => {
    const status = (width) => advise({ type: 'top', rows: [{ size: 'M', width: 50 }, { size: 'L', width: 52 }, { size: 'XL', width }] }, ['M', 'L', 'XL'], man(175, 90, { chest: 109 })).status;
    assert.deepEqual([54, 54.5, 55].map(status), ['too_big', 'too_big', 'too_big']);
    assert.equal(status(60), 'good');
});

test('a size the chart leaves out is as far from its neighbour as the table says', () => {
    const pick = (type, m, cells, sold, value) => { const a = advise({ type, rows: cells.map(([size, v]) => (v ? { size, [m]: v } : { size })) }, sold, man(175, 80, { [m]: value })); return [a.size, a.status]; };
    // Single numbers: the answer is the same as with the missing number filled in.
    for (const xl of [undefined, [112, 112]]) assert.deepEqual(pick('top', 'chest', [['M', [100, 100]], ['L', [106, 106]], ['XL', xl]], ['M', 'L', 'XL'], 108), ['L', 'good']);
    assert.equal(pick('pants', 'waist', [['M', [80, 80]], ['L', [86, 86]]], ['M', 'L', 'XL'], 88)[0], 'L');
    assert.equal(pick('pants', 'waist', [['M', [80, 80]], ['L', [86, 86]]], ['M', 'L', 'XL'], 92)[0], 'XL');
    // Ranges wider than the shop's: a smaller size ends where the next one starts.
    const wide = [['S'], ['M', [96, 106]], ['L', [106, 116]]];
    assert.deepEqual([94, 97, 101].map((v) => pick('top', 'chest', wide, ['S', 'M', 'L'], v)[0]), ['S', 'M', 'M']);
    assert.deepEqual(usableRows({ type: 'top', rows: [{ size: 'M', chest: [96, 106] }] }, ['S', 'M', 'L']).map((r) => r.fits.chest), [[90, 96], [96, 106], [106, 112]]);
});

test('a garment width moves the chest of an unlisted size, not its waist or hip', () => {
    const dress = [['M', 53, 86], ['L', 58, 96], ['XL', 63, 106], ['XXL', 68, 116]].map(([size, width, w]) => ({ size, width, waist: [w, w + 10] }));
    const who = woman(168, 62, { chest: 96, waist: 74 });
    assert.equal(advise({ type: 'dress', rows: dress }, ['S', 'M', 'L', 'XL', 'XXL'], who).size, 'S');
    assert.deepEqual(usableRows({ type: 'dress', rows: dress }, ['S', 'M', 'L', 'XL', 'XXL'])[0].fits.waist, [80, 86]);
});
