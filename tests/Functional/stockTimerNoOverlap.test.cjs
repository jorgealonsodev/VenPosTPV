// The POS stock timer calls /api/sync/now every minute. A call still running when
// the next tick comes must not be joined by another one: on 2026-12-04 overlapping
// calls filled every PHP worker of the hosting and hung the TPV.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const read = (rel) => fs.readFileSync(path.resolve(__dirname, '../../public/assets/js', rel), 'utf8');
const settle = async () => { for (let i = 0; i < 6; i++) await Promise.resolve(); };

function loadSession() {
    const pending = [];
    let tick = null;
    const window = { __SESSION__: { user_id: 1, role: 'cashier', device_linked: true, terminal_id: 1, stock_sync_interval_seconds: 60 }, TPV_BASE: '', addEventListener() {}, location: {} };
    const context = {
        window,
        navigator: { onLine: true },
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        document: { documentElement: { setAttribute() {} } },
        Vue: { reactive: (v) => v, ref: (value) => ({ value }), computed: (fn) => ({ get value() { return fn(); } }), onMounted() {} },
        ApiClient: {
            cashCurrent: () => Promise.resolve({ data: { open: false } }),
            post: () => Promise.resolve({}),
            syncStatus: () => Promise.resolve({}),
            syncNow: () => new Promise((resolve, reject) => pending.push({ resolve, reject })),
        },
        setTimeout() { return 1; }, clearTimeout() {},
        setInterval(fn) { tick = fn; return 7; }, clearInterval() {},
        console,
    };
    context.globalThis = context;
    vm.runInNewContext(`${read('stores/useSession.js')}\nglobalThis.__store = useSession;`, context, { filename: 'useSession.js' });
    const store = context.__store;
    store.session.user = store.session.user || { id: 1 };
    store.session.online = true;
    return { store, pending, tickNow: () => tick() };
}

async function testATickWhileACallIsRunningSendsNothing() {
    const { store, pending, tickNow } = loadSession();
    store.startStockSyncTimer();
    assert.equal(pending.length, 1, 'the first call on start');
    tickNow();
    tickNow();
    assert.equal(pending.length, 1, 'no second call while the first one runs');
    pending[0].resolve({ data: {} });
    await settle();
    tickNow();
    assert.equal(pending.length, 2, 'once it answered, the next tick calls again');
}

async function testAFailedCallFreesTheNextTick() {
    const { store, pending, tickNow } = loadSession();
    store.startStockSyncTimer();
    pending[0].reject(new Error('HTTP 504'));
    await settle();
    tickNow();
    assert.equal(pending.length, 2);
}

(async () => {
    await testATickWhileACallIsRunningSendsNothing();
    await testAFailedCallFreesTheNextTick();
    console.log('stockTimerNoOverlap: ok');
})().catch((err) => { console.error(err); process.exit(1); });
