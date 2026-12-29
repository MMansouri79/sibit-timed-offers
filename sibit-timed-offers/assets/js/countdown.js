/**
 * Sibit Timed Offers countdown engine.
 * One shared interval drives every countdown on the page; a MutationObserver picks up
 * dynamically inserted cards (Elementor Loop Grid/Carousel, pagination, AJAX) and
 * stale entries are dropped as soon as their element leaves the document.
 */
(function () {
	'use strict';

	var SELECTOR = '[data-sito-countdown]';
	var UNITS = ['days', 'hours', 'minutes', 'seconds'];
	var entries = [];
	var observer = null;
	var intervalId = null;
	var scanTimer = null;
	var pendingRoots = [];
	var fullScanQueued = false;

	function pad(value) {
		var text = String(value);
		return text.length < 2 ? '0' + text : text;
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
		if (Math.floor(Date.now() / 1000) >= end) {
			el.hidden = true;
			el.__sitoExpired = true;
			return;
		}
		var entry = { el: el, start: start, end: end, units: collectUnits(el) };
		el.__sitoEntry = entry;
		entries.push(entry);
	}

	function tick() {
		var now = Math.floor(Date.now() / 1000);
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
				el.__sitoExpired = true;
				el.__sitoEntry = null;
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
			if (units.days) {
				units.days.textContent = pad(Math.floor(remain / 86400));
			}
			if (units.hours) {
				units.hours.textContent = pad(Math.floor((remain % 86400) / 3600));
			}
			if (units.minutes) {
				units.minutes.textContent = pad(Math.floor((remain % 3600) / 60));
			}
			if (units.seconds) {
				units.seconds.textContent = pad(remain % 60);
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

	function init() {
		scan(document);
		if (window.MutationObserver && document.documentElement) {
			observer = new MutationObserver(onMutations);
			observer.observe(document.documentElement, { childList: true, subtree: true });
		}
		window.addEventListener('pageshow', queueFullScan);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}

	window.SitoCountdown = { refresh: function () { scan(document); } };
}());
