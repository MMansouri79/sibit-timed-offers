/**
 * Sibit Timed Offers: lightweight Jalali (Solar Hijri) calendar conversion helpers.
 *
 * Conversion formulas are adapted from jalaali-js by Behrang Noruzi Niya (MIT).
 * See jalali-LICENSE.txt in this directory for the license notice.
 *
 * This file is presentation/input only. The server converts and validates the
 * posted Jalali string using the WordPress site timezone.
 */
(function (window) {
	'use strict';

	var MONTH_NAMES = [
		'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
		'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
	];
	var WEEKDAY_NAMES = ['شنبه', 'یکشنبه', 'دوشنبه', 'سه‌شنبه', 'چهارشنبه', 'پنجشنبه', 'جمعه'];
	var BREAKS = [-61, 9, 38, 199, 426, 686, 756, 818, 1111, 1181, 1210, 1635, 2060, 2097, 2192, 2262, 2324, 2394, 2456, 3178];
	var MIN_YEAR = 1;
	var MAX_YEAR = 3177;

	function div(a, b) {
		return ~~(a / b);
	}

	function mod(a, b) {
		return a - div(a, b) * b;
	}

	function jalCal(jy) {
		var bl = BREAKS.length;
		var gy = jy + 621;
		var leapJ = -14;
		var jp = BREAKS[0];
		var jump = 0;
		var jm = 0;
		for (var i = 1; i < bl; i++) {
			jm = BREAKS[i];
			jump = jm - jp;
			if (jy < jm) {
				break;
			}
			leapJ = leapJ + div(jump, 33) * 8 + div(mod(jump, 33), 4);
			jp = jm;
		}
		var n = jy - jp;
		leapJ = leapJ + div(n, 33) * 8 + div(mod(n, 33) + 3, 4);
		if (mod(jump, 33) === 4 && jump - n === 4) {
			leapJ++;
		}
		var leapG = div(gy, 4) - div((div(gy, 100) + 1) * 3, 4) - 150;
		var march = 20 + leapJ - leapG;
		if (jump - n < 6) {
			n = n - jump + div(jump + 4, 33) * 33;
		}
		var leap = mod(mod(n + 1, 33) - 1, 4);
		if (leap === -1) {
			leap = 4;
		}
		return { leap: leap, gy: gy, march: march };
	}

	function g2d(gy, gm, gd) {
		var d = div(((gy + div(gm - 8, 6)) + 100100) * 1461, 4) +
			div(153 * mod(gm + 9, 12) + 2, 5) +
			gd - 34840408;
		d = d - div(div(gy + 100100 + div(gm - 8, 6), 100) * 3, 4) + 752;
		return d;
	}

	function d2g(jdn) {
		var j = 4 * jdn + 139361631;
		j = j + div(div(4 * jdn + 183187720, 146097) * 3, 4) * 4 - 3908;
		var i = div(mod(j, 1461), 4) * 5 + 308;
		var gd = div(mod(i, 153), 5) + 1;
		var gm = mod(div(i, 153), 12) + 1;
		var gy = div(j, 1461) - 100100 + div(8 - gm, 6);
		return { gy: gy, gm: gm, gd: gd };
	}

	function validYear(jy) {
		return jy >= MIN_YEAR && jy <= MAX_YEAR;
	}

	function isLeapJalaliYear(jy) {
		return validYear(jy) && jalCal(jy).leap === 0;
	}

	function jalaliMonthLength(jy, jm) {
		if (!validYear(jy) || jm < 1 || jm > 12) {
			return 0;
		}
		if (jm <= 6) {
			return 31;
		}
		if (jm <= 11) {
			return 30;
		}
		return isLeapJalaliYear(jy) ? 30 : 29;
	}

	function isValidJalaliDate(jy, jm, jd) {
		if (!validYear(jy) || jm < 1 || jm > 12) {
			return false;
		}
		return jd >= 1 && jd <= jalaliMonthLength(jy, jm);
	}

	function toGregorian(jy, jm, jd) {
		if (!isValidJalaliDate(jy, jm, jd)) {
			return null;
		}
		var cal = jalCal(jy);
		var jdn = g2d(cal.gy, 3, cal.march) + (jm - 1) * 31 - div(jm, 7) * (jm - 7) + jd - 1;
		var g = d2g(jdn);
		return { gy: g.gy, gm: g.gm, gd: g.gd };
	}

	function gregorianIsValid(gy, gm, gd) {
		if (gy < 1 || gy > 9999 || gm < 1 || gm > 12 || gd < 1 || gd > 31) {
			return false;
		}
		var d = new Date(Date.UTC(gy, gm - 1, gd));
		return d.getUTCFullYear() === gy && d.getUTCMonth() === gm - 1 && d.getUTCDate() === gd;
	}

	function toJalali(gy, gm, gd) {
		if (!gregorianIsValid(gy, gm, gd)) {
			return null;
		}
		var jdn = g2d(gy, gm, gd);
		var jy = gy - 621;
		if (!validYear(jy)) {
			return null;
		}
		var cal = jalCal(jy);
		var jdn1f = g2d(cal.gy, 3, cal.march);
		var k = jdn - jdn1f;
		if (k >= 0) {
			if (k <= 185) {
				return { jy: jy, jm: 1 + div(k, 31), jd: mod(k, 31) + 1 };
			}
			k -= 186;
		} else {
			jy--;
			k += 179;
			if (cal.leap === 1) {
				k++;
			}
		}
		return { jy: jy, jm: 7 + div(k, 30), jd: mod(k, 30) + 1 };
	}

	function normalizeDigits(value) {
		return String(value == null ? '' : value)
			.replace(/[۰-۹]/g, function (ch) { return String('۰۱۲۳۴۵۶۷۸۹'.indexOf(ch)); })
			.replace(/[٠-٩]/g, function (ch) { return String('٠١٢٣٤٥٦٧٨٩'.indexOf(ch)); })
			.replace(/٫/g, '.');
	}

	function toPersianDigits(value) {
		return String(value == null ? '' : value)
			.replace(/[0-9]/g, function (ch) { return '۰۱۲۳۴۵۶۷۸۹'.charAt(Number(ch)); });
	}

	function pad2(value) {
		var text = String(value);
		return text.length < 2 ? '0' + text : text;
	}

	function format(jy, jm, jd, hour, minute, persian) {
		var value = pad2(jy) + '/' + pad2(jm) + '/' + pad2(jd) + ' ' + pad2(hour) + ':' + pad2(minute);
		return persian ? toPersianDigits(value) : value;
	}

	/**
	 * Parse Jalali (or dashed Gregorian) date/time text.
	 * Returns { jy, jm, jd, hour, minute } or null.
	 */
	function parseDateTime(value) {
		var text = normalizeDigits(value).trim();
		if (!text) {
			return null;
		}
		var m = /^(\d{1,4})([\/-])(\d{1,2})\2(\d{1,2})[T\s]+(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/.exec(text);
		if (!m) {
			return null;
		}
		var year = parseInt(m[1], 10);
		var month = parseInt(m[3], 10);
		var day = parseInt(m[4], 10);
		var hour = parseInt(m[5], 10);
		var minute = parseInt(m[6], 10);
		var second = m[7] ? parseInt(m[7], 10) : 0;
		if (hour < 0 || hour > 23 || minute < 0 || minute > 59 || second < 0 || second > 59) {
			return null;
		}
		if (m[2] === '-' && year >= 1700) {
			var j = toJalali(year, month, day);
			if (!j) {
				return null;
			}
			return { jy: j.jy, jm: j.jm, jd: j.jd, hour: hour, minute: minute };
		}
		if (year > 1600) {
			return null;
		}
		if (!isValidJalaliDate(year, month, day)) {
			return null;
		}
		return { jy: year, jm: month, jd: day, hour: hour, minute: minute };
	}

	function weekdayIndex(jy, jm, jd) {
		var g = toGregorian(jy, jm, jd);
		if (!g) {
			return -1;
		}
		var d = new Date(Date.UTC(g.gy, g.gm - 1, g.gd));
		// JavaScript: 0 = Sunday ... 6 = Saturday. Jalali columns start on Saturday.
		return (d.getUTCDay() + 1) % 7;
	}

	function todayFromJdn(jy, jm, jd) {
		return isValidJalaliDate(jy, jm, jd) ? { jy: jy, jm: jm, jd: jd } : null;
	}

	window.SitoJalali = {
		monthNames: MONTH_NAMES,
		weekdayNames: WEEKDAY_NAMES,
		minYear: MIN_YEAR,
		maxYear: MAX_YEAR,
		toJalali: toJalali,
		toGregorian: toGregorian,
		isLeapJalaliYear: isLeapJalaliYear,
		jalaliMonthLength: jalaliMonthLength,
		isValidJalaliDate: isValidJalaliDate,
		normalizeDigits: normalizeDigits,
		toPersianDigits: toPersianDigits,
		format: format,
		parseDateTime: parseDateTime,
		weekdayIndex: weekdayIndex,
		pad2: pad2,
		fromParts: todayFromJdn
	};
}(window));
