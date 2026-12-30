'use strict';
/* Behavioural tests for sibit-timed-offers/assets/js/sito-jalali.js (browser-side presentation conversion only). */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'sibit-timed-offers', 'assets', 'js', 'sito-jalali.js');
const code = fs.readFileSync(SCRIPT, 'utf8');
let pass = 0, fail = 0;
function ok(cond, name) {
	if (cond) { pass++; console.log('PASS: ' + name); }
	else { fail++; console.log('FAIL: ' + name); }
}
function eq(actual, expected, name) {
	ok(JSON.stringify(actual) === JSON.stringify(expected), name + ' (expected ' + JSON.stringify(expected) + ', got ' + JSON.stringify(actual) + ')');
}

const windowObj = {};
const context = { window: windowObj, console };
vm.createContext(context);
vm.runInContext(code, context);
const J = windowObj.SitoJalali;
ok(J && typeof J.toGregorian === 'function' && typeof J.parseDateTime === 'function', 'SitoJalali global exposed');

eq(J.toGregorian(1403, 1, 1), { gy: 2024, gm: 3, gd: 20 }, '1403/01/01 -> 2024-03-20');
eq(J.toGregorian(1403, 12, 30), { gy: 2025, gm: 3, gd: 20 }, 'leap Esfand 30 -> 2025-03-20');
eq(J.toGregorian(1404, 1, 1), { gy: 2025, gm: 3, gd: 21 }, '1404/01/01 -> 2025-03-21');
eq(J.toGregorian(1405, 10, 10), { gy: 2026, gm: 12, gd: 31 }, '1405/10/10 -> 2026-12-31');
ok(J.isLeapJalaliYear(1403) && !J.isLeapJalaliYear(1404), '1403 leap, 1404 not leap');
eq(J.jalaliMonthLength(1403, 12), 30, 'leap Esfand length 30');
eq(J.jalaliMonthLength(1404, 12), 29, 'non-leap Esfand length 29');
eq(J.jalaliMonthLength(1405, 6), 31, 'month 6 length 31');
eq(J.jalaliMonthLength(1405, 7), 30, 'month 7 length 30');
eq(J.toGregorian(1404, 12, 30), null, 'Esfand 30 invalid in non-leap year');
eq(J.toGregorian(1405, 7, 31), null, 'Mehr 31 rejected');
eq(J.toGregorian(1405, 13, 1), null, 'month 13 rejected');
eq(J.toGregorian(1405, 1, 32), null, 'day 32 rejected');
eq(J.toJalali(2026, 12, 31), { jy: 1405, jm: 10, jd: 10 }, 'Gregorian 2026-12-31 -> 1405/10/10');
eq(J.toJalali(2024, 3, 20), { jy: 1403, jm: 1, jd: 1 }, 'Gregorian 2024-03-20 -> 1403/01/01');
eq(J.toJalali(2025, 3, 20), { jy: 1403, jm: 12, jd: 30 }, 'Gregorian 2025-03-20 -> leap Esfand 30');
for (const d of [[1403,1,1],[1403,6,31],[1403,12,30],[1404,1,1],[1404,12,29],[1405,10,10],[1406,1,1]]) {
	const g = J.toGregorian(d[0], d[1], d[2]);
	const back = g ? J.toJalali(g.gy, g.gm, g.gd) : null;
	eq(back ? [back.jy, back.jm, back.jd] : null, d, 'round-trip ' + d.join('/'));
}
eq(J.weekdayIndex(1403, 1, 1), 4, '1403/01/01 Wednesday maps to Saturday-first index 4');
eq(J.weekdayNames[0], 'شنبه', 'week starts on Saturday');
eq(J.weekdayNames[6], 'جمعه', 'last weekday is Friday');
eq(J.monthNames[0], 'فروردین', 'first month name');
eq(J.monthNames[11], 'اسفند', 'last month name');

eq(J.normalizeDigits('۱۴۰۵/۱۰/۱۰ ۱۰:۳۰'), '1405/10/10 10:30', 'normalize Persian digits');
eq(J.normalizeDigits('١٤٠٥/١٠/١٠ ١٠:٣٠'), '1405/10/10 10:30', 'normalize Arabic-Indic digits');
eq(J.normalizeDigits('1405/10/10 10:30'), '1405/10/10 10:30', 'English digits unchanged');
eq(J.toPersianDigits('1405/10/10 10:30'), '۱۴۰۵/۱۰/۱۰ ۱۰:۳۰', 'Persian digit formatting');
eq(J.format(1405, 10, 10, 9, 5, true), '۱۴۰۵/۱۰/۱۰ ۰۹:۰۵', 'Jalali format zero-pads and Persian digits');
eq(J.format(1405, 10, 10, 0, 0, false), '1405/10/10 00:00', 'Jalali format midnight ASCII');

eq(J.parseDateTime('۱۴۰۵/۱۰/۱۰ ۱۰:۳۰'), { jy: 1405, jm: 10, jd: 10, hour: 10, minute: 30 }, 'parse Persian numeral Jalali input');
eq(J.parseDateTime('1405/10/10 10:30'), { jy: 1405, jm: 10, jd: 10, hour: 10, minute: 30 }, 'parse English slash Jalali input');
eq(J.parseDateTime('1405-10-10T00:00'), { jy: 1405, jm: 10, jd: 10, hour: 0, minute: 0 }, 'parse dashed 1405 as Jalali with midnight');
eq(J.parseDateTime('1405/10/10 23:59'), { jy: 1405, jm: 10, jd: 10, hour: 23, minute: 59 }, 'parse 23:59');
eq(J.parseDateTime('2026-12-31 10:30'), { jy: 1405, jm: 10, jd: 10, hour: 10, minute: 30 }, 'parse dashed Gregorian input into Jalali display parts');
for (const bad of ['1404/12/30 10:00', '1405/13/01 10:00', '1405/01/32 10:00', '1405/10/10 24:00', '1405/10/10 10:60', '1605-10-10 10:00', '1405/10/10', 'hello']) {
	eq(J.parseDateTime(bad), null, 'reject invalid input: ' + bad);
}
ok(J.parseDateTime('1405/10/10 10:30').jy === 1405 && J.parseDateTime('1405-10-10 10:30').jy === 1405, 'dashed 1405 never misinterpreted as Gregorian');

console.log('\nJALALI JS RESULT pass=' + pass + ' fail=' + fail);
process.exit(fail ? 1 : 0);
