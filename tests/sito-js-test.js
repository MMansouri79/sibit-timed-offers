'use strict';
/* Behavioural test for sibit-timed-offers/assets/js/countdown.js using a minimal fake DOM. */
const fs = require('fs');
const vm = require('vm');

const path = require('path');
const SCRIPT = process.argv[2] || path.join(__dirname, '..', 'sibit-timed-offers', 'assets', 'js', 'countdown.js');
const code = fs.readFileSync(SCRIPT, 'utf8');

let pass = 0, fail = 0;
function ok(cond, name) {
	if (cond) { pass++; console.log('PASS: ' + name); }
	else { fail++; console.log('FAIL: ' + name); }
}

// ---- fake timers / clock ----
let nowMs = 1700000000000;
let nextId = 1;
const intervals = new Map();
const timeouts = new Map();

function makeIntervals(cb, ms) { const id = nextId++; intervals.set(id, { cb, ms }); return id; }
function clearIntervalFn(id) { intervals.delete(id); }
function makeTimeout(cb, ms) { const id = nextId++; timeouts.set(id, { cb, ms }); return id; }
function clearTimeoutFn(id) { timeouts.delete(id); }
function runTimeouts() {
	const list = Array.from(timeouts.entries());
	timeouts.clear();
	for (const [, t] of list) t.cb();
}
function tickIntervals() {
	for (const [, t] of Array.from(intervals.entries())) t.cb();
}

// ---- fake DOM ----
class El {
	constructor(tag, attrs = {}, parent = null) {
		this.tagName = tag.toUpperCase();
		this.nodeType = 1;
		this.attrs = Object.assign({}, attrs);
		this.children = [];
		this.parent = parent;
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

function makeCountdown(start, end, units = ['days', 'hours', 'minutes', 'seconds']) {
	const el = new El('div', { 'data-sito-countdown': '', 'data-start': String(start), 'data-end': String(end) });
	for (const u of units) {
		const box = new El('span', {}, el);
		el.children.push(box);
		const num = new El('span', { 'data-sito-unit': u }, box);
		box.children.push(num);
	}
	return el;
}

const root = new El('html');
root.isConnected = true;
const body = new El('body', {}, root);
body.isConnected = true;
root.children.push(body);

let mutationCallback = null;
let observerOptions = null;
let observedTarget = null;

const documentObj = {
	readyState: 'complete',
	documentElement: root,
	querySelectorAll(sel) { return root.querySelectorAll(sel); },
	querySelector(sel) { return root.querySelector(sel); },
	addEventListener() {},
};

class MutationObserver {
	constructor(cb) { mutationCallback = cb; }
	observe(target, options) { observedTarget = target; observerOptions = options; }
}

const windowObj = {
	MutationObserver,
	addEventListener() {},
};

const context = {
	window: windowObj,
	document: documentObj,
	MutationObserver,
	Date: { now: () => nowMs },
	setInterval: makeIntervals,
	clearInterval: clearIntervalFn,
	setTimeout: makeTimeout,
	clearTimeout: clearTimeoutFn,
	Math, parseInt, isFinite, String, console,
};
vm.createContext(context);
vm.runInContext(code, context);

const S = Math.floor(nowMs / 1000);

// 1. Init registers nothing when no countdown exists -> no interval.
ok(intervals.size === 0, 'no interval when page has no countdowns');
ok(typeof windowObj.SitoCountdown === 'object' && typeof windowObj.SitoCountdown.refresh === 'function', 'public refresh() API exposed');
ok(mutationCallback && observedTarget === root && observerOptions && observerOptions.childList && observerOptions.subtree, 'MutationObserver observes documentElement childList subtree');

// 2. Future countdown: hidden before start, one interval.
const c1 = makeCountdown(S + 10, S + 20);
body.appendChild(c1);
windowObj.SitoCountdown.refresh();
ok(c1.hidden === true, 'future countdown hidden before start');
ok(intervals.size === 1, 'single interval started for countdown');
const firstIntervalId = Array.from(intervals.keys())[0];
ok(intervals.get(firstIntervalId).ms === 1000, 'interval is 1000ms');

// 3. At start: visible and values correct. S+10 -> remain 10 -> 00d 00h 00m 10s
nowMs = (S + 10) * 1000;
tickIntervals();
const val = (el, u) => el.querySelector('[data-sito-unit="' + u + '"]').textContent;
ok(c1.hidden === false, 'countdown shown at start');
ok(val(c1, 'days') === '00' && val(c1, 'hours') === '00' && val(c1, 'minutes') === '00' && val(c1, 'seconds') === '10', 'units at start are 00d 00h 00m 10s');

// 4. Mid-window: S+10 start, end S+20; at S+13 => remain 7
nowMs = (S + 13) * 1000;
tickIntervals();
ok(val(c1, 'seconds') === '07', 'seconds update while running (07)');

// 5. Multi-day values: new countdown in future added dynamically via MutationObserver
const start2 = S + 13, end2 = S + 13 + 2 * 86400 + 3 * 3600 + 4 * 60 + 5;
const c2 = makeCountdown(start2, end2);
body.appendChild(c2);
mutationCallback([{ addedNodes: [c2] }]);
ok(timeouts.size === 1, 'element insertion queues a debounced scan');
// A pure text-node mutation must not queue another scan.
const timeoutsBefore = timeouts.size;
mutationCallback([{ addedNodes: [{ nodeType: 3 }] }]);
ok(timeouts.size === timeoutsBefore, 'text-node mutations are ignored');
runTimeouts();
ok(c2.hidden === false, 'dynamically inserted countdown visible immediately');
ok(val(c2, 'days') === '02' && val(c2, 'hours') === '03' && val(c2, 'minutes') === '04' && val(c2, 'seconds') === '05', 'dynamic countdown renders 02d 03h 04m 05s');
ok(intervals.size === 1 && intervals.has(firstIntervalId), 'still exactly one shared interval for both countdowns');

// 5b. Targeted observer: unrelated inserted subtree is ignored; wrapper containing a countdown is scanned.
const unrelated = new El('div', { class: 'promo' });
body.appendChild(unrelated);
mutationCallback([{ addedNodes: [unrelated] }]);
ok(timeouts.size === 0, 'unrelated inserted subtree queues no scan');
const wrapper = new El('div', { class: 'card-wrap' });
const c3 = makeCountdown(S + 13, S + 73);
wrapper.appendChild(c3);
body.appendChild(wrapper);
mutationCallback([{ addedNodes: [wrapper] }]);
ok(timeouts.size === 1, 'wrapper insertion containing countdown queues a scan');
runTimeouts();
ok(c3.hidden === false && val(c3, 'seconds') === '00' && val(c3, 'minutes') === '01', 'countdown nested in inserted wrapper is discovered and rendered');
body.removeChild(wrapper);

// 6. Expiry: c1 ends at S+20.
nowMs = (S + 20) * 1000;
tickIntervals();
ok(c1.hidden === true && c1.__sitoExpired === true && !c1.__sitoEntry, 'expired countdown hidden and marked expired');
ok(c2.hidden === false && intervals.size === 1, 'other countdown keeps running on shared interval');

// 7. Removed element is dropped from entries; when it is the last one, interval stops.
body.removeChild(c2);
tickIntervals();
ok(intervals.size === 0, 'interval stops when last live countdown leaves the DOM');
ok(!c2.__sitoEntry, 'removed element entry pointer cleared');

// 8. Re-inserting an expired element stays hidden; scan does not restart interval.
body.appendChild(c1);
windowObj.SitoCountdown.refresh();
ok(c1.hidden === true && intervals.size === 0 && timeouts.size === 0, 'expired element stays hidden and starts no timer');
body.removeChild(c1);

// 9. Invalid range and already-past-end elements are hidden without starting a timer.
const bad = makeCountdown(S + 50, S + 50);
const past = makeCountdown(S - 100, S - 10);
const good = makeCountdown(S - 10, S + 100); // already active on load
body.appendChild(bad); body.appendChild(past); body.appendChild(good);
windowObj.SitoCountdown.refresh();
ok(bad.hidden === true && bad.__sitoExpired === true, 'invalid range (end <= start) hidden/expired');
ok(past.hidden === true && past.__sitoExpired === true, 'already-past countdown hidden/expired');
ok(good.hidden === false && intervals.size === 1, 'active countdown on load is visible and starts timer');
ok(val(good, 'days') === '00' && val(good, 'hours') === '00' && val(good, 'minutes') === '01' && val(good, 'seconds') === '20', 'active on-load countdown shows 00d 00h 01m 20s');

// 10. Hidden before start when inserted in future and crossing start later.
const late = makeCountdown(S + 200, S + 205);
body.appendChild(late);
windowObj.SitoCountdown.refresh();
ok(late.hidden === true, 'future element hidden on scan');
nowMs = (S + 202) * 1000;
tickIntervals();
ok(late.hidden === false && val(late, 'seconds') === '03', 'future element appears at start from shared tick');

// 11. Only requested units are updated (missing unit elements do not throw).
const partial = makeCountdown(S + 200, S + 263, ['minutes', 'seconds']);
body.appendChild(partial);
windowObj.SitoCountdown.refresh();
ok(partial.hidden === false && val(partial, 'minutes') === '01' && val(partial, 'seconds') === '01', 'partial unit set (minutes/seconds only) works without error');

// 12. pageshow listener registered.
ok(typeof windowObj.SitoCountdown.refresh === 'function', 'refresh API callable after all operations');

// 13. Tick at exact end boundary hides.
nowMs = (S + 205) * 1000;
tickIntervals();
ok(late.hidden === true && late.__sitoExpired === true, 'exact end boundary treated as expired');

console.log('\nJS RESULT pass=' + pass + ' fail=' + fail);
process.exit(fail ? 1 : 0);
