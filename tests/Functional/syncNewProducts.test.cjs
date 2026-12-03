// «Sincronizar ahora» brings the products created in PrestaShop that the till does
// not have yet, a bounded batch per click: the message says how many came and, when
// more remain, asks to press the button again.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { hasCacheVersionSince } = require('./support/cacheVersion.cjs');

const ROOT = path.resolve(__dirname, '../..');

function loadApiClient() {
    const window = { TPV_BASE: '', addEventListener() {}, location: {} };
    const context = {
        window,
        navigator: { onLine: true },
        fetch: () => Promise.resolve({ status: 200, ok: true, json: () => Promise.resolve({ data: {} }) }),
        JSON, Promise, Error, Object, Array, String, Number, URLSearchParams, encodeURIComponent, console,
    };
    context.globalThis = context;
    const source = fs.readFileSync(path.join(ROOT, 'public/assets/js/api.js'), 'utf8');
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, context, { filename: 'api.js' });
    return context.__api;
}

function testTheMessageSaysHowManyCameAndHowManyRemain() {
    const text = loadApiClient().newProductsText;
    assert.equal(text({ new_products: { imported: 3, remaining: 0 } }), '3 productos nuevos traídos de PrestaShop');
    assert.equal(text({ new_products: { imported: 1, remaining: 0 } }), '1 producto nuevo traído de PrestaShop');
    assert.equal(text({ new_products: { imported: 50, remaining: 12 } }), '50 productos nuevos traídos de PrestaShop. Quedan 12: vuelve a pulsar Sincronizar');
    assert.equal(text({ new_products: { imported: 0, remaining: 4 } }), 'Quedan 4 productos nuevos: vuelve a pulsar Sincronizar');
    assert.equal(text({ new_products: { imported: 0, remaining: 0 } }), '');
    // The server sends fixed Spanish messages (never a raw error), shown as they come.
    assert.equal(text({ new_products_error: 'No se pudieron traer los productos nuevos de PrestaShop', new_products_error_code: 'import_failed' }), 'No se pudieron traer los productos nuevos de PrestaShop');
    assert.equal(text({ new_products_error: 'No ha dado tiempo a traer los productos nuevos: vuelve a pulsar Sincronizar', new_products_error_code: 'click_deadline' }), 'No ha dado tiempo a traer los productos nuevos: vuelve a pulsar Sincronizar');
    assert.equal(text({ new_products: { imported: 2, remaining: 0, deferred: 1 } }), '2 productos nuevos traídos de PrestaShop. 1 producto con muchas tallas o colores llegará con la carga de la noche');
    assert.equal(text({ new_products: { imported: 0, remaining: 0, deferred: 3 } }), '3 productos con muchas tallas o colores llegarán con la carga de la noche');
    assert.equal(text({ new_products_error: 'Se está cargando el catálogo: vuelve a pulsar en unos minutos', new_products_busy: true }), 'Se está cargando el catálogo: vuelve a pulsar en unos minutos');
    assert.equal(text({}), '', 'the timer response has no report');
}

// The header button's notice: the new products are reported even when the stock
// refresh failed; any problem turns it orange.
function testTheHeaderNoticeAlwaysCarriesTheNewProducts() {
    const notice = loadApiClient().syncNowNotice;
    assert.deepEqual(
        { ...notice({ outbox: { uploaded: 2 }, new_products: { imported: 3, remaining: 0 } }) },
        { text: 'Sincronizado: 2 operaciones subidas. 3 productos nuevos traídos de PrestaShop', warning: false },
    );
    assert.deepEqual(
        { ...notice({ catalog_error: 'x', new_products: { imported: 3, remaining: 0 } }) },
        { text: 'Sin conexión con PrestaShop: las ventas pendientes se subirán solas. 3 productos nuevos traídos de PrestaShop', warning: true },
    );
    assert.deepEqual({ ...notice({ catalog_error: 'x' }) }, { text: 'Sin conexión con PrestaShop: las ventas pendientes se subirán solas', warning: true });
    assert.deepEqual({ ...notice({}) }, { text: 'Sincronizado', warning: false });
    assert.equal(notice({ new_products_busy: true, new_products_error: 'Se está cargando el catálogo: vuelve a pulsar en unos minutos' }).warning, true);
}

function testBothSyncButtonsAreManualAndShowTheMessage() {
    const sale = fs.readFileSync(path.join(ROOT, 'public/assets/js/components/SaleScreen.js'), 'utf8');
    const handler = sale.match(/async function handleSyncNow\(\) \{[\s\S]*?\n        \}\n/);
    assert.ok(handler, 'SaleScreen.handleSyncNow is present');
    assert.match(handler[0], /ApiClient\.syncNow\(true\)/);
    assert.match(handler[0], /ApiClient\.syncNowNotice\(data\)/);

    const settings = fs.readFileSync(path.join(ROOT, 'public/assets/js/components/SettingsModal.js'), 'utf8');
    const syncNow = settings.match(/async function syncNow\(\) \{[\s\S]*?\n        \}\n/);
    assert.ok(syncNow, 'SettingsModal.syncNow is present');
    assert.match(syncNow[0], /ApiClient\.syncNow\(true\)/);
    assert.match(syncNow[0], /ApiClient\.newProductsText\(/);
}

function testThePageLoadsTheNewVersions() {
    const page = fs.readFileSync(path.join(ROOT, 'templates/pos.html.twig'), 'utf8');
    for (const file of ['api.js', 'components/SaleScreen.js', 'components/SettingsModal.js']) {
        assert.ok(hasCacheVersionSince(page, file, '20261203'), file);
    }
    assert.doesNotMatch(page, /js\/api\.js\?v=20261203-(maintenance-v1|new-products-v1|new-products-v2)"/);
    assert.doesNotMatch(page, /SaleScreen\.js\?v=20261(119-gift-ticket-v1|203-new-products-v1)"/);
    assert.doesNotMatch(page, /SettingsModal\.js\?v=20261203-maintenance-v1"/);
}

testTheMessageSaysHowManyCameAndHowManyRemain();
testTheHeaderNoticeAlwaysCarriesTheNewProducts();
testBothSyncButtonsAreManualAndShowTheMessage();
testThePageLoadsTheNewVersions();
console.log('syncNewProducts: OK');
