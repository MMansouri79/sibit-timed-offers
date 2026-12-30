/**
 * Sibit Timed Offers: scoped Jalali date/time picker for the plugin's own
 * product General panel fields (data-sito-picker). Does not touch native
 * WooCommerce date inputs and never sends timestamps: the server converts
 * the posted Jalali string using the WordPress site timezone.
 */
(function (window, document) {
	'use strict';

	if (!window.SitoJalali) {
		return;
	}

	var J = window.SitoJalali;
	var active = null;

	function closest(el, selector) {
		while (el && el.nodeType === 1) {
			if (el.matches ? el.matches(selector) : (el.msMatchesSelector && el.msMatchesSelector(selector))) {
				return el;
			}
			el = el.parentNode;
		}
		return null;
	}

	function pad(value) {
		return String(value).length < 2 ? '0' + value : String(value);
	}

	function parseField(input) {
		return J.parseDateTime(input.value);
	}

	function buildYearOptions(selectedYear, viewYear) {
		var min = Math.max(J.minYear, Math.min(selectedYear || viewYear, viewYear) - 100);
		var max = Math.min(J.maxYear, Math.max(selectedYear || viewYear, viewYear) + 50);
		var html = '';
		for (var y = min; y <= max; y++) {
			html += '<option value="' + y + '"' + (y === viewYear ? ' selected' : '') + '>' + J.toPersianDigits(y) + '</option>';
		}
		return html;
	}

	function Picker(wrapper) {
		this.wrapper = wrapper;
		this.input = wrapper.querySelector('[data-sito-picker-input]');
		this.toggle = wrapper.querySelector('[data-sito-picker-toggle]');
		this.clear = wrapper.querySelector('[data-sito-picker-clear]');
		this.popup = wrapper.querySelector('[data-sito-picker-popup]');
		this.id = this.input ? this.input.id : '';
		this.viewYear = 1400;
		this.viewMonth = 1;
		this.selected = null;
		this.today = null;
		this.hours = 0;
		this.minutes = 0;
		this.ready = false;
		if (!this.input || !this.popup) {
			return;
		}
		this.init();
	}

	Picker.prototype.init = function () {
		var self = this;
		var jy = parseInt(this.wrapper.getAttribute('data-today-jy'), 10);
		var jm = parseInt(this.wrapper.getAttribute('data-today-jm'), 10);
		var jd = parseInt(this.wrapper.getAttribute('data-today-jd'), 10);
		if (J.isValidJalaliDate(jy, jm, jd)) {
			this.today = { jy: jy, jm: jm, jd: jd };
		} else {
			var now = new Date();
			this.today = J.toJalali(now.getFullYear(), now.getMonth() + 1, now.getDate());
		}
		this.viewYear = this.today ? this.today.jy : 1405;
		this.viewMonth = this.today ? this.today.jm : 1;

		// Move the popup to <body> so WooCommerce panels and collapsible
		// containers with overflow clipping never cut the calendar off.
		if (this.popup.parentNode !== document.body) {
			this.popup.setAttribute('data-sito-picker-owner', this.id);
			document.body.appendChild(this.popup);
		}
		this.hours = this.today ? 0 : 0;
		this.minutes = 0;
		this.readInput();

		this.input.addEventListener('focus', function () { self.open(); });
		this.input.addEventListener('click', function () { self.open(); });
		this.input.addEventListener('input', function () { self.input.classList.remove('sito-picker__input--invalid'); });
		this.input.addEventListener('change', function () { self.syncFromInput(); });
		this.input.addEventListener('blur', function () { self.syncFromInput(); });
		this.input.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' || e.keyCode === 27) {
				self.close();
			}
		});
		if (this.toggle) {
			this.toggle.addEventListener('click', function (e) {
				e.preventDefault();
				if (self.isOpen()) {
					self.close();
				} else {
					self.open();
				}
			});
		}
		if (this.clear) {
			this.clear.addEventListener('click', function (e) {
				e.preventDefault();
				self.input.value = '';
				self.selected = null;
				self.input.classList.remove('sito-picker__input--invalid');
				if (self.isOpen()) {
					self.render();
				}
			});
		}

		this.popup.addEventListener('click', function (e) {
			var nav = closest(e.target, '[data-sito-nav]');
			if (nav) {
				e.preventDefault();
				self.navigate(nav.getAttribute('data-sito-nav'));
				return;
			}
			var day = closest(e.target, '[data-sito-day]');
			if (day) {
				e.preventDefault();
				self.pickDay(parseInt(day.getAttribute('data-sito-day'), 10));
				return;
			}
			if (closest(e.target, '[data-sito-today]')) {
				e.preventDefault();
				if (self.today) {
					self.viewYear = self.today.jy;
					self.viewMonth = self.today.jm;
					self.selected = { jy: self.today.jy, jm: self.today.jm, jd: self.today.jd };
					self.readTimeFromSelects();
					self.writeInput();
					self.render();
				}
				return;
			}
			if (closest(e.target, '[data-sito-apply]')) {
				e.preventDefault();
				self.syncFromInput();
				self.close();
			}
			if (closest(e.target, '[data-sito-close]')) {
				e.preventDefault();
				self.close();
			}
		});
		this.popup.addEventListener('change', function (e) {
			var target = e.target;
			if (!target) {
				return;
			}
			if (target.hasAttribute('data-sito-month')) {
				self.viewMonth = parseInt(target.value, 10) || 1;
				self.render();
			} else if (target.hasAttribute('data-sito-year')) {
				self.viewYear = parseInt(target.value, 10) || self.viewYear;
				self.render();
			} else if (target.hasAttribute('data-sito-hour') || target.hasAttribute('data-sito-minute')) {
				self.readTimeFromSelects();
				if (self.selected) {
					self.writeInput();
					self.render();
				}
			}
		});

		document.addEventListener('mousedown', function (e) {
			if (!self.isOpen()) {
				return;
			}
			if (e.target === self.popup || closest(e.target, '[data-sito-picker-owner="' + self.id + '"]')) {
				return;
			}
			if (self.wrapper.contains(e.target)) {
				return;
			}
			self.close();
		});
		document.addEventListener('keydown', function (e) {
			if (self.isOpen() && (e.key === 'Escape' || e.keyCode === 27)) {
				self.close();
			}
		});
		window.addEventListener('resize', function () {
			if (self.isOpen()) {
				self.position();
			}
		});
		window.addEventListener('scroll', function () {
			if (self.isOpen()) {
				self.position();
			}
		}, true);

		this.ready = true;
	};

	Picker.prototype.isOpen = function () {
		return !!this.popup && !this.popup.hidden;
	};

	Picker.prototype.readInput = function () {
		var parsed = parseField(this.input);
		if (parsed) {
			this.selected = { jy: parsed.jy, jm: parsed.jm, jd: parsed.jd };
			this.viewYear = parsed.jy;
			this.viewMonth = parsed.jm;
			this.hours = parsed.hour;
			this.minutes = parsed.minute;
			this.input.classList.remove('sito-picker__input--invalid');
		} else if ('' === this.input.value.trim()) {
			this.selected = null;
		}
	};

	Picker.prototype.syncFromInput = function () {
		var text = this.input.value.trim();
		if ('' === text) {
			this.selected = null;
			this.input.classList.remove('sito-picker__input--invalid');
			if (this.isOpen()) {
				this.render();
			}
			return;
		}
		var parsed = parseField(this.input);
		if (!parsed) {
			this.input.classList.add('sito-picker__input--invalid');
			return;
		}
		this.selected = { jy: parsed.jy, jm: parsed.jm, jd: parsed.jd };
		this.viewYear = parsed.jy;
		this.viewMonth = parsed.jm;
		this.hours = parsed.hour;
		this.minutes = parsed.minute;
		this.writeInput();
		if (this.isOpen()) {
			this.render();
		}
	};

	Picker.prototype.readTimeFromSelects = function () {
		if (!this.popup) {
			return;
		}
		var h = this.popup.querySelector('[data-sito-hour]');
		var m = this.popup.querySelector('[data-sito-minute]');
		if (h) {
			this.hours = parseInt(h.value, 10) || 0;
		}
		if (m) {
			this.minutes = parseInt(m.value, 10) || 0;
		}
	};

	Picker.prototype.writeInput = function () {
		if (!this.selected) {
			return;
		}
		this.input.value = J.format(this.selected.jy, this.selected.jm, this.selected.jd, this.hours, this.minutes, true);
		this.input.classList.remove('sito-picker__input--invalid');
	};

	Picker.prototype.pickDay = function (day) {
		if (!J.isValidJalaliDate(this.viewYear, this.viewMonth, day)) {
			return;
		}
		this.readTimeFromSelects();
		this.selected = { jy: this.viewYear, jm: this.viewMonth, jd: day };
		this.writeInput();
		this.render();
	};

	Picker.prototype.navigate = function (dir) {
		if ('prev-month' === dir) {
			this.viewMonth--;
			if (this.viewMonth < 1) {
				this.viewMonth = 12;
				this.viewYear = Math.max(J.minYear, this.viewYear - 1);
			}
		} else if ('next-month' === dir) {
			this.viewMonth++;
			if (this.viewMonth > 12) {
				this.viewMonth = 1;
				this.viewYear = Math.min(J.maxYear, this.viewYear + 1);
			}
		} else if ('prev-year' === dir) {
			this.viewYear = Math.max(J.minYear, this.viewYear - 1);
		} else if ('next-year' === dir) {
			this.viewYear = Math.min(J.maxYear, this.viewYear + 1);
		}
		this.render();
	};

	Picker.prototype.render = function () {
		if (!this.popup) {
			return;
		}
		var html = '';
		html += '<div class="sito-picker__header">';
		html += '<button type="button" class="button-link sito-picker__nav" data-sito-nav="prev-year" aria-label="سال قبل">«</button>';
		html += '<button type="button" class="button-link sito-picker__nav" data-sito-nav="prev-month" aria-label="ماه قبل">‹</button>';
		html += '<select class="sito-picker__select" data-sito-month aria-label="ماه">';
		for (var m = 1; m <= 12; m++) {
			html += '<option value="' + m + '"' + (m === this.viewMonth ? ' selected' : '') + '>' + J.monthNames[m - 1] + '</option>';
		}
		html += '</select>';
		html += '<select class="sito-picker__select" data-sito-year aria-label="سال">' + buildYearOptions(this.selected ? this.selected.jy : this.viewYear, this.viewYear) + '</select>';
		html += '<button type="button" class="button-link sito-picker__nav" data-sito-nav="next-month" aria-label="ماه بعد">›</button>';
		html += '<button type="button" class="button-link sito-picker__nav" data-sito-nav="next-year" aria-label="سال بعد">»</button>';
		html += '</div>';

		html += '<div class="sito-picker__weekdays">';
		for (var w = 0; w < J.weekdayNames.length; w++) {
			html += '<span class="sito-picker__weekday">' + J.weekdayNames[w] + '</span>';
		}
		html += '</div>';

		var firstWeekday = J.weekdayIndex(this.viewYear, this.viewMonth, 1);
		var length = J.jalaliMonthLength(this.viewYear, this.viewMonth);
		html += '<div class="sito-picker__grid">';
		for (var b = 0; b < firstWeekday; b++) {
			html += '<span class="sito-picker__blank" aria-hidden="true"></span>';
		}
		for (var d = 1; d <= length; d++) {
			var classes = 'sito-picker__day';
			var isSelected = this.selected && this.selected.jy === this.viewYear && this.selected.jm === this.viewMonth && this.selected.jd === d;
			var isToday = this.today && this.today.jy === this.viewYear && this.today.jm === this.viewMonth && this.today.jd === d;
			if (isSelected) {
				classes += ' is-selected';
			}
			if (isToday) {
				classes += ' is-today';
			}
			html += '<button type="button" class="' + classes + '" data-sito-day="' + d + '"' + (isSelected ? ' aria-pressed="true"' : '') + '>' + J.toPersianDigits(d) + '</button>';
		}
		html += '</div>';

		html += '<div class="sito-picker__time">';
		html += '<label>ساعت <select class="sito-picker__select" data-sito-hour aria-label="ساعت">';
		for (var h = 0; h <= 23; h++) {
			html += '<option value="' + h + '"' + (h === this.hours ? ' selected' : '') + '>' + J.toPersianDigits(pad(h)) + '</option>';
		}
		html += '</select></label>';
		html += '<label>دقیقه <select class="sito-picker__select" data-sito-minute aria-label="دقیقه">';
		for (var mi = 0; mi <= 59; mi++) {
			html += '<option value="' + mi + '"' + (mi === this.minutes ? ' selected' : '') + '>' + J.toPersianDigits(pad(mi)) + '</option>';
		}
		html += '</select></label>';
		html += '<button type="button" class="button sito-picker__apply" data-sito-apply>تأیید</button>';
		html += '<button type="button" class="button-link sito-picker__today" data-sito-today>امروز</button>';
		html += '<button type="button" class="button-link sito-picker__close" data-sito-close aria-label="بستن">بستن</button>';
		html += '</div>';

		this.popup.innerHTML = html;
		this.position();
	};

	Picker.prototype.position = function () {
		if (!this.input || !this.popup) {
			return;
		}
		var rect = this.input.getBoundingClientRect();
		var popupWidth = this.popup.offsetWidth || 300;
		var popupHeight = this.popup.offsetHeight || 330;
		var vw = window.innerWidth || document.documentElement.clientWidth || 1024;
		var vh = window.innerHeight || document.documentElement.clientHeight || 768;
		var left = rect.left;
		if (left + popupWidth > vw - 8) {
			left = vw - popupWidth - 8;
		}
		if (left < 8) {
			left = 8;
		}
		var top = rect.bottom + 4;
		if (top + popupHeight > vh - 8) {
			top = rect.top - popupHeight - 4;
			if (top < 8) {
				top = Math.max(8, vh - popupHeight - 8);
			}
		}
		this.popup.style.position = 'fixed';
		this.popup.style.left = left + 'px';
		this.popup.style.top = top + 'px';
		this.popup.style.zIndex = '100000';
	};

	Picker.prototype.open = function () {
		if (this.ready && active && active !== this) {
			active.close();
		}
		active = this;
		this.readInput();
		if (!this.selected && this.today) {
			this.viewYear = this.selected ? this.selected.jy : this.today.jy;
			this.viewMonth = this.selected ? this.selected.jm : this.today.jm;
		}
		this.render();
		this.popup.hidden = false;
		this.position();
	};

	Picker.prototype.close = function () {
		if (this.popup) {
			this.popup.hidden = true;
		}
		if (active === this) {
			active = null;
		}
	};

	function init() {
		var wrappers = document.querySelectorAll('[data-sito-picker]');
		for (var i = 0; i < wrappers.length; i++) {
			if (!wrappers[i].__sitoPicker) {
				wrappers[i].__sitoPicker = new Picker(wrappers[i]);
			}
		}
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	window.SitoAdminPicker = { init: init };
}(window, document));
