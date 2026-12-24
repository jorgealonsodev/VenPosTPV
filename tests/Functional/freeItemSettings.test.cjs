const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { hasCacheVersionSince } = require('./support/cacheVersion.cjs');

// docs/prd/articulo-libre.md A7, A8: Ajustes → Tienda → «Artículo libre», and the sale
// screen button, which comes back on its own after a failed load of the settings.
const root = path.resolve(__dirname, '../..');
const read = (file) => fs.readFileSync(path.join(root, file), 'utf8');
const SETTINGS = read('public/assets/js/components/SettingsModal.js');
const SALE = read('public/assets/js/components/SaleScreen.js');
const API = read('public/assets/js/api.js');

const ref = (value) => ({ value });
const computed = (fn) => ({ get value() { return fn(); } });
const flush = () => new Promise((resolve) => setImmediate(resolve));

function settings(api) {
    const context = {
        Vue: { ref, reactive: (v) => v, onMounted() {}, computed, nextTick: (fn) => fn() },
        ApiClient: { get: async () => ({ data: [] }), ...api },
        useSession: { session: { terminalId: null }, startStockSyncTimer() {}, startStockPushTimer() {} },
        setTimeout: () => 0, Promise, Number, String, Math, JSON, console, Array, Object, Set,
    };
    context.globalThis = context;
    vm.runInNewContext(`${SETTINGS}\nglobalThis.__s = SettingsModal;`, context, { filename: 'SettingsModal.js' });
    const emitted = [];
    return { state: context.__s.setup({}, { emit: (n) => emitted.push(n) }), emitted };
}

const STORED = { enabled: true, role: 'all', max_price: 1000, vat_rates: [21, 10], available_rates: [21, 10, 4], pending_rates: [] };

test('Ajustes → Tienda changes who, how much and which VAT rates, and says what is still being prepared', async () => {
    const sent = [];
    const { state } = settings({
        freeItemConfig: async () => ({ data: STORED }),
        saveFreeItemConfig: async (body) => { sent.push(JSON.stringify(body)); return { data: { ...STORED, ...body, pending_rates: [4] } }; },
    });
    await state.loadFreeItemConfig();
    assert.equal(state.freeItem.value.max_price, '1000,00');

    state.toggleFreeItemRate(10);
    state.toggleFreeItemRate(4);
    state.freeItem.value.role = 'admin';
    state.freeItem.value.max_price = ' 49,95 ';
    await state.saveFreeItemConfig();

    assert.deepEqual(sent, [JSON.stringify({ enabled: true, role: 'admin', max_price: 49.95, vat_rates: [21, 4] })]);
    assert.equal(state.freeItem.value.max_price, '49,95');
    assert.match(state.freeItemPending.value, /4 %/);
});

test('a refused choice shows why and keeps Ajustes open; closing saves a pending change', async () => {
    let calls = 0;
    const { state, emitted } = settings({
        freeItemConfig: async () => ({ data: STORED }),
        saveFreeItemConfig: async (body) => {
            calls += 1;
            if (body.vat_rates.length === 0) throw new Error('HTTP 422: {"error":"Deja al menos un tipo de IVA"}');
            return { data: { ...STORED, ...body } };
        },
    });
    await state.loadFreeItemConfig();
    await state.closeSettings();
    assert.equal(calls, 0, 'nothing changed, nothing saved');

    state.toggleFreeItemRate(21);
    state.toggleFreeItemRate(10);
    await state.closeSettings();
    assert.deepEqual(emitted, ['close'], 'still open after the refusal');
    assert.equal(state.freeItemError.value, 'Deja al menos un tipo de IVA');

    state.toggleFreeItemRate(21);
    await state.closeSettings();
    assert.deepEqual(emitted, ['close', 'close']);
    assert.equal(calls, 2);
});

test('a refusal at the bottom of the section is brought into view once', () => {
    const { state } = settings({});
    const scrolls = [];
    const message = { scrollIntoView: (o) => scrolls.push(o.block) };
    state.showFreeItemError(message);
    state.showFreeItemError(message); // Vue calls it again on every update: typing must not move the page
    assert.deepEqual(scrolls, ['center']);
    state.showFreeItemError(null);
    state.showFreeItemError({ scrollIntoView: (o) => scrolls.push(o.block) });
    assert.deepEqual(scrolls, ['center', 'center'], 'a new refusal is shown again');
    assert.match(SETTINGS, /v-if="freeItemError" :ref="showFreeItemError"/);
});

test('the block and its endpoints are in place, never queued offline, with new cache versions', () => {
    assert.match(SETTINGS, /v-if="freeItem"[\s\S]*Artículo libre/);
    assert.match(API, /saveFreeItemConfig: \(settings\) => request\('\/api\/settings\/free-item', \{ method: 'PUT', body: JSON\.stringify\(settings\), queueOnNetworkFailure: false \}\)/);
    const page = read('templates/pos.html.twig');
    for (const file of ['api.js', 'components/SaleScreen.js', 'components/SettingsModal.js']) {
        assert.ok(hasCacheVersionSince(page, file, '20261224'), file);
    }
});

/** The sale screen with a clock moved by hand: timers holds the waits asked for. */
function saleScreen(answers) {
    const timers = [];
    const mounted = [];
    const unmounted = [];
    let calls = 0;
    const store = new Proxy({}, { get: (_, key) => (key === 'state' ? { tickets: [] } : key === 'session' ? { role: 'admin' } : key === 'cart' || key === 'catalog' ? { lines: [] } : () => Promise.resolve())});
    const context = {
        Vue: { ref, computed, reactive: (v) => v, watch() {}, onMounted: (fn) => mounted.push(fn), onUnmounted: (fn) => unmounted.push(fn) },
        useSession: store, useCart: store, useCatalog: store, useParkedTickets: store, FreeItemModal: {},
        ApiClient: { freeItemSettings: () => { const answer = answers[Math.min(calls, answers.length - 1)]; calls += 1; return answer(); } },
        window: { addEventListener() {}, removeEventListener() {} }, document: { addEventListener() {}, removeEventListener() {} },
        setTimeout: (fn, ms) => { const timer = { fn, ms }; timers.push(timer); return timer; },
        clearTimeout: (timer) => { const at = timers.indexOf(timer); if (at >= 0) timers.splice(at, 1); },
        setInterval: () => 0, clearInterval() {}, Date, Promise, Number, String, Math, JSON, console, Array, Object, Set, Map, Error,
    };
    context.globalThis = context;
    vm.runInNewContext(`${SALE}\nglobalThis.__sale = SaleScreen;`, context, { filename: 'SaleScreen.js' });
    const state = context.__sale.setup({}, { emit() {} });
    mounted.forEach((fn) => fn());
    return {
        state, timers, calls: () => calls,
        tick: async () => { const timer = timers.shift(); timer.fn(); await flush(); },
        unmount: () => unmounted.forEach((fn) => fn()),
    };
}

const ok = (data) => async () => ({ data });
const fails = async () => { throw new Error('HTTP 500: '); };
const ALLOWED = { enabled: true, allowed: true, role: 'all', max_price: 1000, vat_rates: [21, 10] };

test('the button comes back on its own after failed loads, waiting longer each time', async () => {
    const screen = saleScreen([fails, async () => ({}), fails, fails, fails, fails, ok(ALLOWED)]);
    await flush();
    assert.equal(screen.state.freeItemAllowed.value, false);

    const waits = [];
    while (screen.timers.length > 0 && waits.length < 20) {
        assert.equal(screen.timers.length, 1, 'one retry at a time');
        waits.push(screen.timers[0].ms);
        await screen.tick();
    }
    assert.deepEqual(waits, [5000, 15000, 30000, 60000, 60000, 60000]);
    assert.equal(screen.state.freeItemAllowed.value, true);
    assert.equal(screen.calls(), 7, 'no more requests once loaded');
});

test('really disabled, or not for this cashier, stays hidden without retrying', async () => {
    for (const data of [{ ...ALLOWED, enabled: false, allowed: false }, { ...ALLOWED, role: 'admin', allowed: false }]) {
        const screen = saleScreen([ok(data)]);
        await flush();
        assert.equal(screen.state.freeItemAllowed.value, false);
        assert.equal(screen.timers.length, 0);
    }
});

test('closing Ajustes reads the settings again; a failure keeps the last known ones and leaving stops the retries', async () => {
    const screen = saleScreen([ok(ALLOWED), fails, ok({ ...ALLOWED, enabled: false, allowed: false }), fails]);
    await flush();
    screen.state.closeSettings();
    await flush();
    assert.equal(screen.state.showSettings.value, false);
    assert.equal(screen.state.freeItemAllowed.value, true, 'a failed reload does not hide it');
    await screen.tick();
    assert.equal(screen.state.freeItemAllowed.value, false, 'disabled in Ajustes');

    screen.state.closeSettings();
    await flush();
    assert.equal(screen.timers.length, 1);
    screen.unmount();
    assert.equal(screen.timers.length, 0);
    assert.match(SALE, /<settings-modal v-if="showSettings" @close="closeSettings"/);
});
