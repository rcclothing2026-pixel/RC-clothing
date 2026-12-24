// The admin's server-side limits are written again in PHP: they must not drift from the core.
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { DEFAULT_RULES, RULE_LIMITS } from '../../resources/js/size-advisor-core.js';

const read = (path) => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');
const php = read('app/Http/Controllers/Admin/SizeAdvisorRulesController.php');
const block = (name) => php.match(new RegExp(`const ${name} = \\[([\\s\\S]*?)\\];`))[1];
const ranges = (text) => Object.fromEntries([...text.matchAll(/'?([\w.]+)'?\s*(?:=>|:)\s*\[(-?\d+), (-?\d+)\]/g)].map((m) => [m[1], [+m[2], +m[3]]]));

test('PHP sizes are the sizes of the default table', () => {
    const sizes = [...block('SIZES').matchAll(/'(\w+)'/g)].map((m) => m[1]);
    assert.deepEqual(sizes, Object.keys(DEFAULT_RULES.table));
});

test('PHP body limits are the core LIMITS', () => {
    const line = read('resources/js/size-advisor-core.js').match(/^const LIMITS = \{(.*)\};$/m)[1];
    const core = ranges(line);
    assert.deepEqual(ranges(block('BODY')), { chest: core.chest, waist: core.waist, hip: core.hip });
});

test('PHP rule limits cover every default number with the RULE_LIMITS range', () => {
    const leaves = (value, path) => (typeof value === 'object'
        ? Object.entries(value).flatMap(([k, v]) => leaves(v, [...path, k]))
        : [path.join('.')]);
    const { enabled, table, ...singles } = DEFAULT_RULES;
    const expected = Object.fromEntries(leaves(singles, []).map((path) => [path, RULE_LIMITS[path.split('.')[0]]]));
    assert.deepEqual(ranges(block('SINGLE')), expected);
});
