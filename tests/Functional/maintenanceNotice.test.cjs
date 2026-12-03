// Maintenance mode (tpv:maintenance, Ajustes → Acerca de): only administrators use the
// TPV. Anyone else whose call is answered 503 `maintenance` is sent to the till page,
// where the server shows the maintenance page. An administrator sees a persistent
// banner while it is on, and Ajustes → Acerca de turns it on and off.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { hasCacheVersionSince } = require('./support/cacheVersion.cjs');

const ROOT = path.resolve(__dirname, '../..');
const read = (file) => fs.readFileSync(path.join(ROOT, file), 'utf8');
const MAINTENANCE = { error: 'El TPV está en mantenimiento. Vuelve a intentarlo en unos minutos.', code: 'maintenance' };

function respond(status, body) {
    return { ok: status >= 200 && status < 300, status, json: async () => body, text: async () => JSON.stringify(body) };
}

function load(answer, session = null) {
    const calls = [];
    const location = {};
    const watchers = [];
    // A minimal Vue.watch: flush() re-reads every source and calls back on a change.
    const watch = (source, callback, options = {}) => {
        let current = source();
        watchers.push(() => { const next = source(); if (next !== current) { const old = current; current = next; callback(next, old); } });
        if (options.immediate) callback(current, undefined);
    };
    const context = {
        Vue: { reactive: (v) => v, computed: (fn) => ({ get value() { return fn(); } }), watch },
        window: { TPV_BASE: '/tpv', addEventListener() {}, location },
        navigator: { onLine: true },
        fetch: async (url, opts) => { calls.push([opts.method, url, opts.body]); return answer(url, opts); },
        Promise, Error, JSON, URLSearchParams, console, Object, String, Array, Date,
    };
    if (session) context.useSession = { session };
    context.globalThis = context;
    vm.runInNewContext(
        `${read('public/assets/js/components/MaintenanceNotice.js')}\n${read('public/assets/js/api.js')}\nglobalThis.__api = ApiClient; globalThis.__maintenance = useMaintenance; globalThis.__notice = MaintenanceNotice;`,
        context,
        { filename: 'maintenance-notice.js' },
    );
    const flush = () => watchers.forEach((check) => check());
    return { api: context.__api, maintenance: context.__maintenance, notice: context.__notice, calls, location, flush };
}

test('a call answered 503 maintenance sends the till to the maintenance page and keeps its error', async () => {
    const { api, location } = load(() => respond(503, MAINTENANCE));

    const error = await api.cashMovement({ type: 'out', amount: 5 }).catch((e) => e);

    assert.equal(location.href, '/tpv/app/pos');
    assert.equal(error.status, 503);
    assert.deepEqual(error.body, MAINTENANCE);
});

test('a refused cashier login is sent there too', async () => {
    const { api, location } = load(() => respond(503, MAINTENANCE));
    await api.post('/api/auth/login', { type: 'employee', user_id: 3, pin: '12345678' }).catch(() => {});
    assert.equal(location.href, '/tpv/app/pos');
});

test('other errors do not navigate', async () => {
    for (const [status, body] of [[503, { error: 'Service unavailable' }], [500, { error: 'x' }], [423, { code: 'fiscal_journal_behind' }]]) {
        const { api, location } = load(() => respond(status, body));
        await api.post('/api/cash/open', {}).catch(() => {});
        assert.equal(location.href, undefined, String(status));
    }
});

test('the maintenance answers set the banner state', async () => {
    let enabled = true;
    const { api, maintenance } = load((url) => (url === '/tpv/api/settings/maintenance'
        ? respond(200, { data: { enabled, since: enabled ? '2026-12-03T10:00:00+01:00' : null } })
        : respond(200, { data: {} })));
    assert.equal(maintenance.state.enabled, false);

    await api.maintenanceStatus();
    assert.equal(maintenance.state.enabled, true);
    assert.equal(maintenance.state.since, '2026-12-03T10:00:00+01:00');

    enabled = false;
    await api.setMaintenance(false);
    assert.equal(maintenance.state.enabled, false);
    assert.equal(maintenance.state.since, null);
});

test('setMaintenance sends PUT {enabled}', async () => {
    const { api, calls } = load(() => respond(200, { data: { enabled: true, since: null } }));
    await api.setMaintenance(true);
    assert.deepEqual(calls[0], ['PUT', '/tpv/api/settings/maintenance', JSON.stringify({ enabled: true })]);
});

test('the banner asks the state only for a signed-in administrator', async () => {
    const admin = load(() => respond(200, { data: { enabled: true, since: '2026-12-03T10:00:00+01:00' } }), { user: { id: 1 }, role: 'admin' });
    const state = admin.notice.setup();
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(admin.calls.map(([m, u]) => [m, u]), [['GET', '/tpv/api/settings/maintenance']]);
    assert.equal(state.enabled.value, true);

    for (const session of [{ user: { id: 3 }, role: 'cashier' }, { user: null, role: 'cashier' }]) {
        const other = load(() => respond(200, {}), session);
        other.notice.setup();
        assert.deepEqual(other.calls, [], JSON.stringify(session));
    }
});

test('the banner asks the state when an administrator signs in after it was mounted', async () => {
    const session = { user: null, role: 'cashier' };
    const app = load(() => respond(200, { data: { enabled: true, since: '2026-12-03T10:00:00+01:00' } }), session);
    const state = app.notice.setup();
    assert.deepEqual(app.calls, []);

    session.user = { id: 1 };
    session.role = 'admin';
    app.flush();
    await new Promise((resolve) => setImmediate(resolve));

    assert.deepEqual(app.calls.map(([m, u]) => [m, u]), [['GET', '/tpv/api/settings/maintenance']]);
    assert.equal(state.enabled.value, true);

    // A cashier signing in after the administrator signed out asks nothing.
    session.user = null;
    app.flush();
    session.user = { id: 3 };
    session.role = 'cashier';
    app.flush();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(app.calls.length, 1);
});

test('the banner says what is going on', () => {
    const { notice } = load(() => respond(200, {}));
    const template = notice.template.replace(/\s+/g, ' ');
    assert.match(template, /v-if="enabled"/);
    assert.match(template, /role="status"/);
    assert.match(template, /Modo mantenimiento activo: solo pueden entrar administradores/);
});

test('the banner is on every screen and the page loads the new scripts', () => {
    const app = read('public/assets/js/app.js');
    assert.match(app, /<maintenance-notice \/>/);
    assert.match(app, /app\.component\('maintenance-notice', MaintenanceNotice\)/);

    const page = read('templates/pos.html.twig');
    for (const file of ['api.js', 'app.js', 'components/MaintenanceNotice.js', 'components/SettingsModal.js']) {
        assert.ok(hasCacheVersionSince(page, file, '20261203'), file);
    }
    assert.ok(page.indexOf('components/MaintenanceNotice.js') < page.indexOf('assets/js/app.js'));
});

// Ajustes → Acerca de
function ref(value) { return { value }; }

function loadSettings(api, confirmAnswer = true) {
    const SOURCE = read('public/assets/js/components/SettingsModal.js');
    const confirms = [];
    const context = {
        Vue: { ref, reactive: (v) => v, onMounted() {}, computed: (fn) => ({ get value() { return fn(); } }) },
        ApiClient: Object.assign({ get: async () => ({ data: [] }), terminalGet: async () => ({ data: {} }), terminalUpdate: async () => ({}) }, api),
        useSession: { session: { terminalId: 1 }, startStockSyncTimer() {}, startStockPushTimer() {} },
        window: { confirm: (text) => { confirms.push(text); return confirmAnswer; } },
        setTimeout, clearTimeout, Promise, Number, String, Math, JSON, console, Array, Object, Date,
    };
    context.globalThis = context;
    vm.runInNewContext(`${SOURCE}\nglobalThis.__modal = SettingsModal;`, context, { filename: 'SettingsModal.js' });
    return { s: context.__modal.setup({}, { emit() {} }), confirms, SOURCE };
}

test('Acerca de: the scheduled task says «En mantenimiento» instead of stopped while it is on', () => {
    const { s, SOURCE } = loadSettings({});
    const cron = { last_run_at: '2026-11-14T12:00:10+01:00', running: false, jobs: [] };
    assert.equal(s.cronState(cron, { enabled: true, since: '2026-12-03T10:00:00+01:00' }), 'maintenance');
    assert.equal(s.cronState(cron, { enabled: false, since: null }), 'stopped');
    assert.equal(s.cronState(cron), 'stopped', 'an older server without «maintenance»');
    assert.match(SOURCE, /cronState\(provisioning\.cron, provisioning\.maintenance\) === 'maintenance'/);
    assert.match(SOURCE, /En mantenimiento/);
});

test('Acerca de: turning it on asks first, explains who stops, and saves', async () => {
    const puts = [];
    const { s, confirms } = loadSettings({ setMaintenance: async (enabled) => { puts.push(enabled); return { data: { enabled, since: enabled ? '2026-12-03T10:00:00+01:00' : null } }; } });

    await s.toggleMaintenance(true);

    assert.equal(confirms.length, 1);
    assert.match(confirms[0], /cajeros/);
    assert.match(confirms[0], /agentes de impresión/);
    assert.match(confirms[0], /hasta que lo desactives/);
    assert.deepEqual(puts, [true]);
    assert.equal(s.maintenance.enabled, true);
    assert.equal(s.maintenance.since, '2026-12-03T10:00:00+01:00');

    await s.toggleMaintenance(false);
    assert.deepEqual(puts, [true, false]);
    assert.equal(s.maintenance.enabled, false);
});

test('Acerca de: a cancelled confirmation changes nothing; an error is shown', async () => {
    const puts = [];
    const cancelled = loadSettings({ setMaintenance: async (enabled) => { puts.push(enabled); return { data: { enabled } }; } }, false);
    await cancelled.s.toggleMaintenance(true);
    assert.deepEqual(puts, []);
    assert.equal(cancelled.s.maintenance.enabled, false);

    const failing = loadSettings({ setMaintenance: async () => { throw new Error('HTTP 403: {"error":"Acceso denegado — solo administradores"}'); } });
    await failing.s.toggleMaintenance(true);
    assert.equal(failing.s.maintenance.error, 'Acceso denegado — solo administradores');
    assert.equal(failing.s.maintenance.saving, false);
});

test('Acerca de: the state comes with the installation status', async () => {
    const { s } = loadSettings({ get: async (url) => (url === '/api/settings/provisioning'
        ? { data: { complete: true, steps: [], maintenance: { enabled: true, since: '2026-12-03T10:00:00+01:00' } } }
        : { data: [] }) });

    await s.loadProvisioning();

    assert.equal(s.maintenance.enabled, true);
    assert.equal(s.maintenance.since, '2026-12-03T10:00:00+01:00');
});
