'use strict';
/* v1.0.3 behavioural tests for server-synchronized countdown.js with fake DOM, fetch, clocks and timers. */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'sibit-timed-offers', 'assets', 'js', 'countdown.js');
const code = fs.readFileSync(SCRIPT, 'utf8');

let pass = 0, fail = 0;
function ok(cond, name) {
	if (cond) { pass++; console.log('PASS: ' + name); }
	else { fail++; console.log('FAIL: ' + name); }
}

class El {
	constructor(tag, attrs = {}) {
		this.tagName = tag.toUpperCase();
		this.nodeType = 1;
		this.attrs = Object.assign({}, attrs);
		this.children = [];
		this.parent = null;
		this.hidden = false;
		this.textContent = '';
		this.isConnected = false;
	}
	getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null; }
	setAttribute(name, val) { this.attrs[name] = String(val); }
	appendChild(child) { child.parent = this; this.children.push(child); child.markConnected(this.isConnected); return child; }
	removeChild(child) {
		const i = this.children.indexOf(child);
		if (i >= 0) this.children.splice(i, 1);
		child.parent = null;
		child.markConnected(false);
	}
	markConnected(state) {
		this.isConnected = state;
		for (const c of this.children) c.markConnected(state);
	}
	matches(sel) {
		if (sel === '[data-sito-countdown]') return Object.prototype.hasOwnProperty.call(this.attrs, 'data-sito-countdown');
		const m = /^\[data-sito-unit="([^"]+)"\]$/.exec(sel);
		if (m) return this.attrs['data-sito-unit'] === m[1];
		return false;
	}
	querySelectorAll(sel) {
		const out = [];
		const walk = (n) => {
			for (const c of n.children) {
				if (c.matches(sel)) out.push(c);
				walk(c);
			}
		};
		walk(this);
		return out;
	}
	querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
}

function makeCountdown(start, end, units = ['days', 'hours', 'minutes', 'seconds'], persian = false) {
	const attrs = { 'data-sito-countdown': '', 'data-start': String(start), 'data-end': String(end) };
	if (persian) attrs['data-sito-persian-digits'] = '1';
	const el = new El('div', attrs);
	const map = {};
	for (const u of units) {
		const box = new El('span', {});
		el.appendChild(box);
		const num = new El('span', { 'data-sito-unit': u });
		box.appendChild(num);
		map[u] = num;
	}
	el.units = map;
	return el;
}
function val(el, unit) { return el.units[unit].textContent; }

function createEngine(options = {}) {
	const config = Object.prototype.hasOwnProperty.call(options, 'config') ? options.config : { ajaxUrl: 'http://example.test/wp-admin/admin-ajax.php', action: 'sito_countdown_time' };
	const serverSec = options.serverSec || 1800000000;
	let wallMs = serverSec * 1000 + (options.deviceOffsetMs || 0);
	let monoMs = options.monoMs || 0;

	const root = new El('html'); root.isConnected = true;
	const body = new El('body'); root.appendChild(body);
	let nextId = 1;
	const intervals = new Map();
	const timeouts = new Map();
	const winListeners = {};
	const docListeners = {};
	let mutationCallback = null;
	const fetchCalls = [];
	const pendingFetch = [];

	const documentObj = {
		readyState: 'complete',
		documentElement: root,
		hidden: false,
		querySelectorAll(sel) { return root.querySelectorAll(sel); },
		querySelector(sel) { return root.querySelector(sel); },
		addEventListener(type, cb) { (docListeners[type] = docListeners[type] || []).push(cb); },
	};
	class MutationObserver {
		constructor(cb) { mutationCallback = cb; }
		observe() {}
	}
	const windowObj = {
		MutationObserver,
		performance: { now: () => monoMs },
		addEventListener(type, cb) { (winListeners[type] = winListeners[type] || []).push(cb); },
		fetch(url, opts) {
			fetchCalls.push({ url, opts });
			return new Promise((resolve, reject) => pendingFetch.push({ resolve, reject }));
		},
	};
	if (config) windowObj.SitoCountdownConfig = config;
	const DateObj = { now: () => wallMs };

	const context = {
		window: windowObj,
		document: documentObj,
		MutationObserver,
		Date: DateObj,
		setInterval(cb, ms) { const id = nextId++; intervals.set(id, { cb, ms }); return id; },
		clearInterval(id) { intervals.delete(id); },
		setTimeout(cb, ms) { const id = nextId++; timeouts.set(id, { cb, ms }); return id; },
		clearTimeout(id) { timeouts.delete(id); },
		encodeURIComponent,
		Math, parseInt, isFinite, String, Number, console,
	};
	vm.createContext(context);
	vm.runInContext(code, context);

	function add(el) { body.appendChild(el); return el; }
	function scan() { windowObj.SitoCountdown.refresh(); }
	function runScanTimeouts() {
		const list = Array.from(timeouts.entries());
		for (const [id, t] of list) {
			if (t.ms <= 100) { timeouts.delete(id); t.cb(); }
		}
	}
	function insertDynamic(el) {
		add(el);
		if (mutationCallback) mutationCallback([{ addedNodes: [el] }]);
		runScanTimeouts();
	}
	function tickIntervals() { for (const [, t] of Array.from(intervals.entries())) t.cb(); }
	async function resolveFetch(index, payload) {
		const p = pendingFetch[index] || pendingFetch[pendingFetch.length - 1];
		p.resolve({ ok: true, json: () => Promise.resolve(payload) });
		await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
	}
	async function rejectFetch(index) {
		const p = pendingFetch[index] || pendingFetch[pendingFetch.length - 1];
		p.reject(new Error('network down'));
		await Promise.resolve(); await Promise.resolve(); await Promise.resolve();
	}
	function dispatchVisibility(hidden) {
		documentObj.hidden = hidden;
		for (const cb of (docListeners.visibilitychange || [])) cb();
		if (!hidden) runScanTimeouts();
	}
	function dispatchPageShow() {
		for (const cb of (winListeners.pageshow || [])) cb();
		runScanTimeouts();
	}
	return {
		windowObj, documentObj, root, body, intervals, timeouts, fetchCalls,
		add, scan, runScanTimeouts, insertDynamic, tickIntervals, resolveFetch, rejectFetch, dispatchVisibility, dispatchPageShow,
		get wallMs() { return wallMs; },
		setWall(v) { wallMs = v; },
		get monoMs() { return monoMs; },
		setMono(v) { monoMs = v; },
		get pendingFetch() { return pendingFetch; },
		get settledFetch() { return pendingFetch.length; },
	};
}

(async function main() {
	// 1. No countdown => no sync request and no timer.
	{
		const e = createEngine({ serverSec: 1800000000 });
		e.scan();
		ok(e.fetchCalls.length === 0, 'no sync request on page without countdowns');
		ok(e.intervals.size === 0, 'no interval on page without countdowns');
	}

	// 2. Clock-ahead visitor: countdown is not permanently expired before sync; one shared request for multiple countdowns.
	const SC = 1800000000;
	{
		const e = createEngine({ serverSec: SC, deviceOffsetMs: 3600 * 1000 });
		const c1 = e.add(makeCountdown(SC - 10, SC + 100));
		const c2 = e.add(makeCountdown(SC - 10, SC + 200));
		e.scan();
		ok(e.fetchCalls.length === 1, 'multiple countdowns trigger exactly one initial sync request');
		ok(e.fetchCalls[0].url.indexOf('action=sito_countdown_time') !== -1 && e.fetchCalls[0].opts.cache === 'no-store' && e.fetchCalls[0].opts.credentials === 'omit', 'sync request uses non-cached action URL without credentials');
		ok(c1.hidden === true && !c1.__sitoExpired && !!c1.__sitoEntry, 'clock-ahead visitor: countdown provisionally hidden but not permanently expired before sync');
		ok(c2.hidden === true && !c2.__sitoExpired, 'clock-ahead visitor: second countdown also kept before sync');
		await e.resolveFetch(0, { success: true, data: { timestamp: SC * 1000 } });
		ok(e.fetchCalls.length === 1, 'sync response does not trigger another request');
		ok(c1.hidden === false && c2.hidden === false, 'clock-ahead visitor: both countdowns become visible after server sync');
		ok(val(c1, 'minutes') === '01' && val(c1, 'seconds') === '40', 'clock-ahead visitor: countdown uses server time (01m 40s)');
		ok(val(c2, 'minutes') === '03' && val(c2, 'seconds') === '20', 'clock-ahead visitor: second countdown uses server time (03m 20s)');
		for (let i = 0; i < 5; i++) { e.setWall(e.wallMs + 1000); e.setMono(e.monoMs + 1000); e.tickIntervals(); }
		ok(e.fetchCalls.length === 1, 'repeated ticks never issue extra sync requests');
		// Dynamically inserted countdown after sync reuses the server-synced clock and one sync request.
		// 5 seconds elapsed since sync, so end SC+60 leaves 55 seconds.
		const c3 = makeCountdown(SC - 10, SC + 60);
		e.insertDynamic(c3);
		ok(e.fetchCalls.length === 1, 'dynamic countdown reuses existing sync (no new request)');
		ok(c3.hidden === false && val(c3, 'seconds') === '55' && val(c3, 'minutes') === '00', 'dynamic countdown renders using synchronized clock (00m 55s)');
	}

	// 3. Clock-behind visitor and stale cached HTML (expired per server time).
	{
		const e = createEngine({ serverSec: SC, deviceOffsetMs: -3600 * 1000 });
		const live = e.add(makeCountdown(SC - 10, SC + 120));
		const stale = e.add(makeCountdown(SC - 200, SC - 50));
		e.scan();
		ok(e.fetchCalls.length === 1, 'clock-behind stale cache: one sync request');
		ok(live.hidden === true, 'clock-behind visitor: live countdown hidden before sync (device clock before start)');
		await e.resolveFetch(0, { success: true, data: { timestamp: SC * 1000 } });
		ok(live.hidden === false && val(live, 'minutes') === '02' && val(live, 'seconds') === '00', 'clock-behind visitor: correct server remaining time after sync (02m 00s)');
		ok(stale.hidden === true && stale.__sitoExpired === true, 'stale cached HTML past end is expired using server time even when device clock is behind');
	}

	// 4. Sync failure gracefully falls back to device clock and never retries per second/dynamic entry.
	{
		const e = createEngine({ serverSec: SC, deviceOffsetMs: 0 });
		const c = e.add(makeCountdown(SC - 10, SC + 90));
		e.scan();
		ok(e.fetchCalls.length === 1, 'sync failure scenario made one request');
		await e.rejectFetch(0);
		ok(e.fetchCalls.length === 1, 'failed sync does not retry');
		ok(c.hidden === false && val(c, 'minutes') === '01' && val(c, 'seconds') === '30', 'sync failure falls back to device clock gracefully (01m 30s)');
		e.setWall(e.wallMs + 1000);
		e.tickIntervals();
		ok(val(c, 'seconds') === '29', 'fallback countdown continues ticking with device clock');
		// Device wall advanced 1s since the scenario start, so end SC+50 leaves 49 seconds.
		const c2 = makeCountdown(SC - 10, SC + 50);
		e.insertDynamic(c2);
		ok(e.fetchCalls.length === 1, 'dynamic countdown after sync failure does not start a second request');
		ok(c2.hidden === false && val(c2, 'seconds') === '49', 'dynamic countdown after sync failure uses fallback clock (49s)');
	}

	// 5. Browser backgrounding/suspension/restoration uses wall-elapsed catch-up and immediate visibility/pageshow tick.
	{
		const e = createEngine({ serverSec: SC, deviceOffsetMs: 0, monoMs: 500 });
		const c = e.add(makeCountdown(SC - 10, SC + 100));
		e.scan();
		e.setMono(1000);
		await e.resolveFetch(0, { success: true, data: { timestamp: SC * 1000 } });
		ok(val(c, 'seconds') === '40', 'suspension scenario starts at 01m 40s');
		// Simulate suspended tab: wall clock moves 15s while performance.now() advances only 1s.
		e.setWall(e.wallMs + 15000);
		e.setMono(e.monoMs + 1000);
		e.tickIntervals();
		ok(val(c, 'minutes') === '01' && val(c, 'seconds') === '25', 'wall elapsed catches up after browser suspension (01m 25s)');
		e.setWall(e.wallMs + 5000);
		e.setMono(e.monoMs + 1000);
		e.dispatchVisibility(false);
		ok(val(c, 'seconds') === '20', 'visibilitychange restoration ticks immediately using elapsed time');
		e.setWall(e.wallMs + 5000);
		e.setMono(e.monoMs + 1000);
		e.dispatchPageShow();
		ok(val(c, 'seconds') === '15', 'pageshow restoration ticks immediately');
		ok(e.fetchCalls.length === 1, 'suspension/restoration does not issue extra sync requests');
	}

	// 6. Persian digit display updates on server-synced ticks and expiry hides.
	{
		const e = createEngine({ serverSec: SC, deviceOffsetMs: 0 });
		const c = e.add(makeCountdown(SC - 10, SC + 100, ['days', 'hours', 'minutes', 'seconds'], true));
		e.scan();
		await e.resolveFetch(0, { success: true, data: { timestamp: SC * 1000 } });
		ok(c.getAttribute('data-sito-persian-digits') === '1' && val(c, 'days') === '۰۰' && val(c, 'minutes') === '۰۱' && val(c, 'seconds') === '۴۰', 'Persian digits used for all updated units');
		e.setWall((SC + 100) * 1000);
		e.setMono(e.monoMs + 100000);
		e.tickIntervals();
		ok(c.hidden === true && c.__sitoExpired === true, 'server-synced countdown expires at server end boundary');
		ok(e.intervals.size === 0, 'interval stops when last countdown expires');
	}

	// 7. Config missing: no fetch and device-clock fallback works.
	{
		const e = createEngine({ config: null, serverSec: SC, deviceOffsetMs: 0 });
		const c = e.add(makeCountdown(SC - 10, SC + 30));
		e.scan();
		ok(e.fetchCalls.length === 0, 'missing sync config makes no request');
		ok(c.hidden === false && val(c, 'seconds') === '30', 'missing sync config falls back to device clock');
	}

	console.log('\nJS v103 RESULT pass=' + pass + ' fail=' + fail);
	process.exit(fail ? 1 : 0);
})().catch((err) => {
	console.error(err);
	process.exit(1);
});
