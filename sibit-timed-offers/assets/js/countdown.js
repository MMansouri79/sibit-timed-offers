/**
 * Sibit Timed Offers countdown engine.
 *
 * One shared interval drives every countdown on the page; a MutationObserver picks up
 * dynamically inserted cards (Elementor Loop Grid/Carousel, pagination, AJAX) and
 * stale entries are dropped as soon as their element leaves the document.
 *
 * Server time is synchronized once per page through a lightweight non-cacheable
 * endpoint and then advanced with a monotonic clock, so a wrong visitor clock or a
 * cached page cannot distort the remaining time. If synchronization fails the engine
 * falls back gracefully to the device clock.
 */
(function (window, document) {
	'use strict';

	var SELECTOR = '[data-sito-countdown]';
	var UNITS = ['days', 'hours', 'minutes', 'seconds'];
	var entries = [];
	var observer = null;
	var intervalId = null;
	var scanTimer = null;
	var pendingRoots = [];
	var fullScanQueued = false;
	var PERSIAN_DIGITS = '۰۱۲۳۴۵۶۷۸۹';

	var config = (window.SitoCountdownConfig && typeof window.SitoCountdownConfig === 'object') ? window.SitoCountdownConfig : null;
	var sync = {
		status: (config && config.ajaxUrl && config.action) ? 'idle' : 'unavailable',
		anchorServerMs: 0,
		anchorMono: 0,
		anchorWall: 0
	};

	function monoNow() {
		if (window.performance && typeof window.performance.now === 'function') {
			var value = window.performance.now();
			if (isFinite(value)) {
				return value;
			}
		}
		return Date.now();
	}

	function isAuthoritative() {
		return sync.status === 'synced' || sync.status === 'failed' || sync.status === 'unavailable';
	}

	/* Authoritative server clock once synchronized; device clock only as a fallback. */
	function nowSeconds() {
		if (sync.status === 'synced') {
			var monoElapsed = monoNow() - sync.anchorMono;
			var wallElapsed = Date.now() - sync.anchorWall;
			// If a suspended tab paused performance.now() while wall time kept moving,
			// prefer the larger elapsed span. A wrong clock offset cancels out because
			// only elapsed time since synchronization is used.
			var elapsed = (isFinite(wallElapsed) && wallElapsed > monoElapsed + 2000) ? wallElapsed : monoElapsed;
			return (sync.anchorServerMs + elapsed) / 1000;
		}
		return Date.now() / 1000;
	}

	function requestServerTime() {
		if (sync.status !== 'idle' || !config) {
			return;
		}
		sync.status = 'pending';
		var sentMono = monoNow();
		var sentWall = Date.now();
		var finished = false;
		var timeoutId = null;

		function finish(ok, serverMs) {
			if (finished) {
				return;
			}
			finished = true;
			if (timeoutId) {
				clearTimeout(timeoutId);
				timeoutId = null;
			}
			if (ok && isFinite(serverMs) && serverMs > 0) {
				var recvMono = monoNow();
				var rtt = Math.max(0, recvMono - sentMono);
				sync.anchorServerMs = serverMs + (rtt / 2);
				sync.anchorMono = recvMono;
				sync.anchorWall = Date.now();
				sync.status = 'synced';
			} else {
				sync.status = 'failed';
			}
			tick();
		}

		function consume(json) {
			if (!json) {
				finish(false);
				return;
			}
			var data = (json.data && typeof json.data === 'object') ? json.data : json;
			var ts = Number(data.timestamp);
			if (!isFinite(ts) || ts <= 0) {
				finish(false);
				return;
			}
			if (ts < 1000000000000) {
				ts *= 1000;
			}
			finish(true, ts);
		}

		var url = String(config.ajaxUrl);
		url += (url.indexOf('?') === -1 ? '?' : '&') + 'action=' + encodeURIComponent(String(config.action)) + '&_=' + Date.now();
		if (typeof setTimeout === 'function') {
			timeoutId = setTimeout(function () { finish(false); }, 10000);
		}

		if (typeof window.fetch === 'function') {
			try {
				window.fetch(url, {
					credentials: 'omit',
					cache: 'no-store',
					headers: { 'Cache-Control': 'no-store' }
				}).then(function (response) {
					if (!response || (response.ok === false)) {
						finish(false);
						return null;
					}
					return typeof response.json === 'function' ? response.json() : response;
				}).then(function (json) {
					if (json !== null && typeof json !== 'undefined') {
						consume(json);
					}
				})['catch'](function () {
					finish(false);
				});
			} catch (e) {
				finish(false);
			}
			return;
		}

		if (typeof window.XMLHttpRequest === 'function') {
			try {
				var xhr = new window.XMLHttpRequest();
				xhr.open('GET', url, true);
				if (xhr.setRequestHeader) {
					xhr.setRequestHeader('Cache-Control', 'no-store');
				}
				xhr.onreadystatechange = function () {
					if (xhr.readyState !== 4) {
						return;
					}
					if (xhr.status && (xhr.status < 200 || xhr.status >= 300)) {
						finish(false);
						return;
					}
					try {
						consume(JSON.parse(xhr.responseText));
					} catch (e) {
						finish(false);
					}
				};
				xhr.onerror = function () { finish(false); };
				xhr.send(null);
			} catch (e) {
				finish(false);
			}
			return;
		}

		finish(false);
	}

	function pad(value) {
		var text = String(value);
		return text.length < 2 ? '0' + text : text;
	}

	function persianNumber(value) {
		return String(value).replace(/[0-9]/g, function (digit) {
			return PERSIAN_DIGITS.charAt(Number(digit));
		});
	}

	function collectUnits(el) {
		var units = {};
		for (var i = 0; i < UNITS.length; i++) {
			units[UNITS[i]] = el.querySelector('[data-sito-unit="' + UNITS[i] + '"]');
		}
		return units;
	}

	function register(el) {
		if (!el || el.__sitoEntry || el.__sitoExpired) {
			return;
		}
		var start = parseInt(el.getAttribute('data-start'), 10);
		var end = parseInt(el.getAttribute('data-end'), 10);
		if (!isFinite(start) || !isFinite(end) || end <= start) {
			el.hidden = true;
			el.__sitoExpired = true;
			return;
		}
		var entry = {
			el: el,
			start: start,
			end: end,
			units: collectUnits(el),
			persian: el.getAttribute('data-sito-persian-digits') === '1'
		};
		el.__sitoEntry = entry;
		entries.push(entry);
		requestServerTime();
	}

	function tick() {
		var now = Math.floor(nowSeconds());
		var authoritative = isAuthoritative();
		var alive = [];
		for (var i = 0; i < entries.length; i++) {
			var entry = entries[i];
			var el = entry.el;
			if (!el.isConnected) {
				el.__sitoEntry = null;
				continue;
			}
			if (now >= entry.end) {
				el.hidden = true;
				if (authoritative) {
					el.__sitoExpired = true;
					el.__sitoEntry = null;
					continue;
				}
				// Before synchronization settles, a device clock ahead by hours must not
				// permanently expire a live countdown; hide provisionally and keep it.
				alive.push(entry);
				continue;
			}
			if (now < entry.start) {
				el.hidden = true;
				alive.push(entry);
				continue;
			}
			el.hidden = false;
			var remain = entry.end - now;
			var units = entry.units;
			var text;
			if (units.days) {
				text = pad(Math.floor(remain / 86400));
				units.days.textContent = entry.persian ? persianNumber(text) : text;
			}
			if (units.hours) {
				text = pad(Math.floor((remain % 86400) / 3600));
				units.hours.textContent = entry.persian ? persianNumber(text) : text;
			}
			if (units.minutes) {
				text = pad(Math.floor((remain % 3600) / 60));
				units.minutes.textContent = entry.persian ? persianNumber(text) : text;
			}
			if (units.seconds) {
				text = pad(remain % 60);
				units.seconds.textContent = entry.persian ? persianNumber(text) : text;
			}
			alive.push(entry);
		}
		entries = alive;
		if (!entries.length && intervalId) {
			clearInterval(intervalId);
			intervalId = null;
		}
	}

	function finalize() {
		for (var k = entries.length - 1; k >= 0; k--) {
			if (!entries[k].el.isConnected) {
				entries[k].el.__sitoEntry = null;
				entries.splice(k, 1);
			}
		}
		if (entries.length) {
			tick();
			if (!intervalId) {
				intervalId = setInterval(tick, 1000);
			}
		} else if (intervalId) {
			clearInterval(intervalId);
			intervalId = null;
		}
	}

	function scan(root) {
		var scope = root && root.querySelectorAll ? root : document;
		if (scope.nodeType === 1 && scope.matches && scope.matches(SELECTOR)) {
			register(scope);
		}
		var nodes = scope.querySelectorAll(SELECTOR);
		for (var i = 0; i < nodes.length; i++) {
			register(nodes[i]);
		}
		finalize();
	}

	/* Scan only the newly inserted subtrees instead of the whole document. */
	function scanRoots(roots) {
		for (var r = 0; r < roots.length; r++) {
			var root = roots[r];
			if (!root || !root.isConnected) {
				continue;
			}
			if (root.matches && root.matches(SELECTOR)) {
				register(root);
			}
			if (root.querySelectorAll) {
				var nodes = root.querySelectorAll(SELECTOR);
				for (var i = 0; i < nodes.length; i++) {
					register(nodes[i]);
				}
			}
		}
		finalize();
	}

	function scheduleFlush() {
		if (scanTimer) {
			return;
		}
		scanTimer = setTimeout(function () {
			scanTimer = null;
			var roots = pendingRoots;
			var full = fullScanQueued;
			pendingRoots = [];
			fullScanQueued = false;
			if (full) {
				scan(document);
			} else {
				scanRoots(roots);
			}
		}, 50);
	}

	function onMutations(records) {
		var found = false;
		for (var i = 0; i < records.length; i++) {
			var added = records[i].addedNodes;
			for (var j = 0; j < added.length; j++) {
				var node = added[j];
				// Text-node changes come from our own number updates; only element insertions matter.
				if (!node || node.nodeType !== 1) {
					continue;
				}
				// Ignore inserted elements that contain no countdown at all.
				if ((node.matches && node.matches(SELECTOR)) || (node.querySelector && node.querySelector(SELECTOR))) {
					pendingRoots.push(node);
					found = true;
				}
			}
		}
		if (found) {
			scheduleFlush();
		}
	}

	function queueFullScan() {
		fullScanQueued = true;
		scheduleFlush();
	}

	function onResume() {
		// Recalculate immediately after backgrounding/suspension, then rescan dynamic content.
		if (entries.length) {
			tick();
		}
		queueFullScan();
	}

	function init() {
		scan(document);
		if (window.MutationObserver && document.documentElement) {
			observer = new MutationObserver(onMutations);
			observer.observe(document.documentElement, { childList: true, subtree: true });
		}
		window.addEventListener('pageshow', function () {
			onResume();
		});
		document.addEventListener('visibilitychange', function () {
			if (!document.hidden) {
				onResume();
			}
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	window.SitoCountdown = {
		refresh: function () { scan(document); },
		now: function () { return Math.floor(nowSeconds()); }
	};
}(window, document));
