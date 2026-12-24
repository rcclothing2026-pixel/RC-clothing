// Starting points for the admin's size chart form. They only fill the form: staff check the
// numbers against the real product and save. Shared by the three shops, like size-advisor-core.js.
import { SHOE_BRANDS } from './size-shoe-brands.js';

const around = (n, by = 2) => [n - by, n + by];

const letters = [['S', 90, 74, 96], ['M', 96, 80, 102], ['L', 102, 86, 108], ['XL', 108, 92, 114]]
    .map(([size, chest, waist, hip]) => ({ size, chest: around(chest), waist: around(waist), hip: around(hip) }));

const womenEu = [[34, 80, 65, 90], [36, 84, 68, 94], [38, 88, 72, 97], [40, 92, 76, 100], [42, 96, 80, 103], [44, 100, 84, 106], [46, 104, 88, 109]]
    .map(([size, chest, waist, hip]) => ({ size: String(size), chest: around(chest), waist: around(waist), hip: around(hip) }));

const menEu = [46, 48, 50, 52, 54, 56].map((n) => ({ size: String(n), chest: around(n * 2), waist: around(n * 2 - 12) }));

const jeans = [28, 29, 30, 31, 32, 33, 34, 36, 38].map((n) => ({ size: `W${n}`, waist: around(Math.round(n * 2.54), 1) }));

// Paris points: EU size = 1.5 x (foot length + 1.5 cm).
const shoes = Array.from({ length: 11 }, (_, i) => 36 + i).map((n) => {
    const foot = Math.round((n / 1.5 - 1.5) * 10) / 10;
    return { size: String(n), foot: [foot, foot] };
});

export const PRESETS = [
    { id: 'garment', type: 'top', label: 'تی‌شرت، هودی و پیراهن، اندازهٔ خود لباس', fields: ['width', 'length'], rows: ['M', 'L', 'XL', 'XXL'].map((size) => ({ size })) },
    { id: 'coat', type: 'coat', label: 'کت، کاپشن و پالتو، اندازهٔ خود لباس', fields: ['width', 'length'], rows: ['M', 'L', 'XL', 'XXL'].map((size) => ({ size })) },
    { id: 'pants', type: 'pants', label: 'شلوار و دامن (دور کمر، دور باسن، داخل پا)', fields: ['waist', 'hip', 'inseam'], rows: ['M', 'L', 'XL'].map((size) => ({ size })) },
    { id: 'height', type: 'height', label: 'بر اساس قد', fields: ['height'], rows: ['SIZE 1', 'SIZE 2', 'SIZE 3'].map((size) => ({ size })) },
    { id: 'letters', type: 'top', label: 'اندازهٔ بدن (S تا XL)', fields: ['chest', 'waist', 'hip'], rows: letters },
    { id: 'women_eu', type: 'dress', label: 'زنانه اروپایی (۳۴ تا ۴۶)', fields: ['chest', 'waist', 'hip'], rows: womenEu },
    { id: 'men_eu', type: 'top', label: 'مردانه اروپایی (۴۶ تا ۵۶)', fields: ['chest', 'waist'], rows: menEu },
    { id: 'jeans', type: 'pants', label: 'شلوار، دور کمر به اینچ (W28 تا W38)', fields: ['waist', 'inseam'], rows: jeans },
    { id: 'numbered', type: 'top', label: 'سایز ۱، ۲، ۳', fields: ['chest', 'waist', 'hip'], rows: ['SIZE 1', 'SIZE 2', 'SIZE 3'].map((size) => ({ size })) },
    { id: 'shoes', type: 'shoes', label: 'کفش، استاندارد اروپایی (۳۶ تا ۴۶)', fields: ['foot'], rows: shoes },
    { id: 'free', type: 'top', label: 'تک‌سایز (FREE SIZE)', fields: ['chest', 'waist', 'hip'], rows: [{ size: 'FREE SIZE' }] },
    // One per shoe brand, from that brand's own published chart.
    ...Object.entries(SHOE_BRANDS).flatMap(([id, b]) => ['men', 'women', 'unisex'].filter((g) => b[g]).map((g) => ({
        id: `shoes_${id}_${g}`,
        type: 'shoes',
        label: `کفش ${b.labelFa}${{ men: '، مردانه', women: '، زنانه', unisex: '' }[g]}`,
        fields: [b.measures === 'foot' ? 'foot' : 'insole'],
        rows: b[g].map(([size, cm]) => (b.measures === 'foot' ? { size, foot: [cm, cm] } : { size, insole: cm })),
    }))),
];
