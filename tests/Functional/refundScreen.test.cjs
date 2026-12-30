const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function ref(value) { return { value }; }

function load(refundOrder, refundRetry = async () => ({ data: {} }), opened = [], extra = {}) {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    const context = {
        Vue: { ref, ...(extra.vue || {}) },
        ApiClient: { refundOrder, refundRetry, refundPdf: (id) => opened.push(id), searchOrders: async () => ({ data: [] }), ...(extra.api || {}) },
        useSession: { session: { online: true } }, Number, Math, JSON, parseInt, Boolean, Promise, Error, Array, String, RegExp, console,
        decodeURIComponent, atob,
        ...(extra.globals || {}),
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__screen = RefundScreen;`, context, { filename: 'RefundScreen.js' });
    const emitted = [];
    const state = context.__screen.setup(extra.props || {}, { emit: (...args) => emitted.push(args) });
    return { state, emitted };
}

/** Loads the screen with lifecycle hooks and a fake scanner; returns a scan(code) helper. */
function loadWithScanner(api) {
    const hooks = { mounted: [], unmounted: [] };
    const scanner = { cb: null, onScan(cb) { this.cb = cb; }, offScan() { this.cb = null; } };
    const searches = [];
    const verified = [];
    const doc = { activeElement: null };
    const loaded = load(async () => ({ data: {} }), undefined, [], {
        vue: { onMounted: (fn) => hooks.mounted.push(fn), onUnmounted: (fn) => hooks.unmounted.push(fn) },
        api: {
            searchOrders: async (q) => { searches.push(q); return api.searchOrders(q); },
            ticketVerify: async (token) => { verified.push(token); return api.ticketVerify(token); },
        },
        globals: { useBarcode: scanner, document: doc },
    });
    hooks.mounted.forEach((fn) => fn());
    return {
        ...loaded, hooks, scanner, searches, verified, doc,
        scan: (code) => scanner.cb(code),
    };
}

function jwt(claims) {
    const b64 = (o) => Buffer.from(JSON.stringify(o)).toString('base64').replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    return `${b64({ alg: 'HS256', typ: 'JWT' })}.${b64(claims)}.signature`;
}

const ORDER = {
    ps_order_id: 42, reference: 'REF42', payment_method: 'mixed', tender: { cash: 25, card: 35 },
    lines: [
        { name: 'Camisa M', product_id: 3, id_product_attribute: 7, qty: 1, paid_total: 24.18, refundable_qty: 1 },
        { name: 'Calcetines', product_id: 4, id_product_attribute: 0, qty: 2, paid_total: 35.82, refundable_qty: 1 },
        { name: 'Venta antigua', qty: 1, price: 5, line_total: 5 },
    ],
};

async function testRequestCarriesOnlyIndexesQuantitiesRestockReasonAndConfirmation() {
    const calls = [];
    const { state, emitted } = load(async (id, request) => { calls.push([id, request]); return { data: { refunded_amount: 24.18, cash_amount: 10.08, card_amount: 14.1 } }; });
    state.selectOrder(ORDER);

    assert.equal(state.selectedLines.value[1].refundable, 1, 'refundable quantity comes from the server');
    state.toggleLine(2);
    assert.equal(state.selectedLines.value[2].checked, false, 'legacy lines without product ids cannot be selected');

    state.toggleLine(0);
    assert.equal(state.validationError(), 'Elige el motivo de la devolución');
    state.setReason('defective');
    assert.equal(state.selectedLines.value[0].restock, false, 'defective unticks restock by default');
    state.selectedLines.value[0].restock = true; // the cashier can still restock
    assert.deepEqual(JSON.parse(JSON.stringify(state.estimatedSplit())), { cash: 10.08, card: 14.1 });
    assert.equal(state.validationError(), 'Confirma que has hecho la devolución en el datáfono');
    state.cardConfirmed.value = true;
    assert.equal(state.validationError(), '');

    await state.confirmRefund();
    assert.equal(calls.length, 1);
    assert.equal(calls[0][0], 42);
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0][1])), {
        lines: [{ line_index: 0, quantity: 1, restock: true }],
        reason_code: 'defective', reason_text: '', card_confirmed: true,
    });
    assert.match(emitted.at(-1)[1], /24\.18 €/);
}

async function testAFreeItemCanBeRefundedAndNeverOffersRestock() {
    const calls = [];
    const { state } = load(async (id, request) => { calls.push([id, request]); return { data: { refunded_amount: 20, cash_amount: 20 } }; });
    state.selectOrder({
        ps_order_id: 18842, reference: 'A26001529', payment_method: 'cash', tender: { cash: 20, card: 0 },
        lines: [
            { free_item: true, name: 'KRAKEN L NAVY', product_id: 0, id_product_attribute: 0, qty: 1, paid_total: 20, vat_rate: 21, refundable_qty: 1 },
            { free_item: true, name: 'Sin importe', product_id: 0, qty: 1 },
            { name: 'Sin producto', product_id: 0, qty: 1, paid_total: 5 },
        ],
    });
    assert.deepEqual(state.selectedLines.value.map((l) => l.refundable_ok).join(), 'true,false,false', 'only a sale without the data is refused');
    state.toggleLine(0);
    assert.equal(state.selectedLines.value[0].checked, true);
    state.setReason('size');
    assert.equal(state.selectedLines.value[0].restock, false, 'choosing a reason does not turn restock on');
    assert.equal(state.validationError(), '');
    assert.equal(state.buildExchangeRequest().return_lines[0].restock, false);
    await state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0][1].lines)), [{ line_index: 0, quantity: 1, restock: false }]);

    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /<button v-if="!line\.free_item" class="tpv-toggle"[^>]*:aria-checked="line\.restock/, 'the restock switch is hidden on a free item');
}

async function testOtherReasonNeedsTextAndQuantityIsCappedAtRefundable() {
    const { state } = load(async () => ({ data: {} }));
    state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    state.toggleLine(1);
    state.updateRefundQty(1, '5');
    assert.equal(state.selectedLines.value[1].refundQty, 1);
    state.setReason('other');
    assert.equal(state.validationError(), 'Escribe el motivo');
    state.reasonText.value = '  Talla equivocada ';
    assert.equal(state.validationError(), '', 'cash-only refunds need no card confirmation');
    assert.equal(state.buildRequest().reason_text, 'Talla equivocada');
    assert.equal(state.buildRequest().card_confirmed, false);
}

async function testServerErrorsAreShownInSpanishWithDetail() {
    const { state, emitted } = load(async () => { throw new Error('HTTP 422: {"error":"Refund validation failed: Only 0 unit(s) of line 1 are left to refund","retry":false}'); });
    state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    state.toggleLine(0);
    state.setReason('size');
    await state.confirmRefund();
    assert.equal(emitted.at(-1)[1], 'No se puede devolver: Refund validation failed: Only 0 unit(s) of line 1 are left to refund');
    assert.ok(state.selectedOrder.value, 'stays on the order after an error');
}

async function testABlockedTillShowsTheServerMessageAsIs() {
    // fiscal-journal S5: the database is behind the fiscal journal; nothing was refunded.
    const message = 'Caja bloqueada: la base de datos se ha restaurado desde una copia anterior a los últimos documentos. Avisa al administrador (Ajustes → VERI*FACTU → Diario fiscal).';
    const { state, emitted } = load(async () => { throw new Error('HTTP 423: ' + JSON.stringify({ error: message, code: 'fiscal_journal_behind', retry: false })); });
    state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    state.toggleLine(0);
    state.setReason('size');
    await state.confirmRefund();
    assert.equal(emitted.at(-1)[1], message);
    assert.ok(state.selectedOrder.value, 'stays on the order');
}

async function testPendingRefundBlocksNewOnesAndCanBeRetried() {
    const retried = [];
    const { state, emitted } = load(async () => { throw new Error('must not create a new refund'); }, async (id) => { retried.push(id); return { data: { refunded_amount: 24.18, cash_amount: 24.18 } }; });
    state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 }, pending_refund: { id: 5, total: 24.18 } });
    state.toggleLine(1);
    state.setReason('size');
    assert.equal(state.validationError(), 'Hay una devolución pendiente de confirmar: reinténtala primero');
    await state.retryPending();
    assert.deepEqual(retried, [5]);
    assert.match(emitted.at(-1)[1], /24\.18 € en efectivo/);
    assert.equal(state.selectedOrder.value, null);
}

async function testCreditNotePdfOpensWhenNotPrinted() {
    const opened = [];
    const { state, emitted } = load(async () => ({ data: { refund_id: 9, credit_note_number: 'R2026-000009', refunded_amount: 24.18, cash_amount: 24.18, print_status: 'pdf' } }), undefined, opened);
    state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    state.toggleLine(0);
    state.setReason('size');
    await state.confirmRefund();
    assert.deepEqual(opened, [9]);
    assert.match(emitted.at(-1)[1], /^Abono R2026-000009: 24\.18 €/);

    const printed = [];
    const second = load(async () => ({ data: { refund_id: 10, print_status: 'printed' } }), undefined, printed);
    second.state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    second.state.toggleLine(0);
    second.state.setReason('size');
    await second.state.confirmRefund();
    assert.deepEqual(printed, [], 'no PDF when the printer printed it');

    const none = [];
    const third = load(async () => ({ data: { refund_id: 11, print_status: 'none', saga_error: true } }), undefined, none);
    third.state.selectOrder({ ...ORDER, tender: { cash: 60, card: 0 } });
    third.state.toggleLine(0);
    third.state.setReason('size');
    await third.state.confirmRefund();
    assert.deepEqual(none, [], 'no PDF while the refund is incomplete');
}


async function testScanningTheQrResolvesTheTokenAndOpensTheOrder() {
    const token = jwt({ order_id: 42, reference: 'REF42' });
    const t = loadWithScanner({
        ticketVerify: async () => ({ data: { order_id: 42, reference: 'REF42' } }),
        searchOrders: async (q) => ({ data: q === '42' ? [ORDER] : [] }),
    });
    assert.ok(t.scanner.cb, 'scanner registered when the screen is mounted');

    await t.scan('https://tpv.example/api/ticket/verify?token=' + encodeURIComponent(token));

    assert.deepEqual(t.verified, [token]);
    assert.deepEqual(t.searches, ['42'], 'searches by the order id of the token');
    assert.equal(t.state.selectedOrder.value.ps_order_id, 42, 'opens the order directly');
    assert.equal(t.state.searchQuery.value, 'REF42');

    t.hooks.unmounted.forEach((fn) => fn());
    assert.equal(t.scanner.cb, null, 'scanner released when the screen is unmounted');
}

async function testExpiredQrTokenStillFindsTheOrderFromItsClaims() {
    const token = jwt({ order_id: 42, reference: 'REF42', exp: 1 });
    const t = loadWithScanner({
        ticketVerify: async () => { throw new Error('HTTP 401: {"error":"Invalid or expired token"}'); },
        searchOrders: async (q) => ({ data: q === '42' ? [ORDER] : [] }),
    });

    await t.scan('http://tpv/api/ticket/verify?token=' + token);

    assert.deepEqual(t.searches, ['42']);
    assert.equal(t.state.selectedOrder.value.ps_order_id, 42);
}

async function testUnreadableQrShowsAnErrorAndSearchesNothing() {
    const t = loadWithScanner({
        ticketVerify: async () => { throw new Error('HTTP 401'); },
        searchOrders: async () => ({ data: [ORDER] }),
    });

    await t.scan('http://tpv/api/ticket/verify?token=garbage');

    assert.deepEqual(t.searches, []);
    assert.equal(t.state.selectedOrder.value, null);
    assert.equal(t.emitted.at(-1)[1], 'No se reconoce el código del ticket');
}

async function testScanningAPlainReferenceWithOneMatchOpensIt() {
    const t = loadWithScanner({ ticketVerify: async () => { throw new Error('unused'); }, searchOrders: async () => ({ data: [ORDER] }) });

    await t.scan('REF42');

    assert.deepEqual(t.verified, []);
    assert.deepEqual(t.searches, ['REF42']);
    assert.equal(t.state.searchQuery.value, 'REF42');
    assert.equal(t.state.selectedOrder.value.ps_order_id, 42);
}

async function testSeveralMatchesShowTheListWithoutOpeningAny() {
    const other = { ...ORDER, ps_order_id: 43 };
    const t = loadWithScanner({ ticketVerify: async () => ({}), searchOrders: async () => ({ data: [ORDER, other] }) });

    await t.scan('REF4');

    assert.equal(t.state.searchResults.value.length, 2);
    assert.equal(t.state.selectedOrder.value, null);
}

async function testEnterInTheSearchBoxAcceptsAPastedQrPayload() {
    const t = loadWithScanner({
        ticketVerify: async () => ({ data: { order_id: 42, reference: 'REF42' } }),
        searchOrders: async (q) => ({ data: q === '42' ? [ORDER] : [] }),
    });
    t.state.searchQuery.value = 'http://tpv/api/ticket/verify?token=' + jwt({ order_id: 42 });

    await t.state.handleSearch();

    assert.equal(t.state.selectedOrder.value.ps_order_id, 42);
}


async function testScanIntoAFocusedFieldIsLeftToThatField() {
    const t = loadWithScanner({ ticketVerify: async () => ({}), searchOrders: async () => ({ data: [ORDER] }) });
    t.doc.activeElement = { tagName: 'INPUT' };

    await t.scan('REF42');

    assert.deepEqual(t.searches, [], 'the focused input gets the keystrokes and its own Enter handles them');
}

async function testExpiredTicketTokenDoesNotLogTheCashierOut() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/api.js'), 'utf8');
    const location = { href: '' };
    const context = {
        window: { TPV_BASE: '', addEventListener: () => {}, location },
        navigator: { onLine: true },
        fetch: async () => ({ ok: false, status: 401, text: async () => '' }),
        Promise, Error, JSON, URLSearchParams, encodeURIComponent, console,
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, context, { filename: 'api.js' });

    await assert.rejects(() => context.__api.ticketVerify('expired.jwt'), /Unauthorized/);
    assert.equal(location.href, '', 'a rejected ticket token is not a lost session');

    await assert.rejects(() => context.__api.searchOrders('REF42'), /Unauthorized/);
    assert.equal(location.href, '/app/login', 'other 401s still go to the login screen');
}

const CAMISA = { id: 3, name: 'Camisa', price: 24.2, has_combinations: true };
const CAMISA_DETAIL = { id: 3, name: 'Camisa', price: 24.2, combinations: [{ id: 7, price_impact: 6.05, attributes: [{ group_name: 'Talla', attribute_name: 'M' }] }] };
const CALCETINES = { id: 4, name: 'Calcetines', price: 12.5, has_combinations: false };

/** Loads the screen in "Sin ticket" mode with a fake catalog and refund API. */
async function loadNoTicket(refundNoTicket, extraApi = {}) {
    const searched = [];
    const opened = [];
    const loaded = load(async () => { throw new Error('refunds with ticket are not used here'); }, async (id) => ({ data: { refund_id: id, refunded_amount: 12.5, cash_amount: 12.5 } }), opened, {
        api: {
            searchCatalog: async (q) => { searched.push(q); return { data: [CAMISA, CALCETINES] }; },
            catalogProduct: async (id) => ({ data: id === 3 ? CAMISA_DETAIL : CALCETINES }),
            refundNoTicket,
            refundPendingNoTicket: async () => ({ data: [] }),
            ...extraApi,
        },
    });
    await loaded.state.openNoTicket();
    return { ...loaded, searched, opened };
}

async function testNoTicketPicksProductsAndCombinationsAndSendsOnlyIdsQuantitiesRestockAndMethod() {
    const calls = [];
    const t = await loadNoTicket(async (request) => { calls.push(request); return { data: { refund_id: 21, credit_note_number: 'R2026-000021', refunded_amount: 55.25, cash_amount: 55.25, print_status: 'pdf' } }; });

    t.state.productQuery.value = 'cam';
    await t.state.searchProducts();
    assert.deepEqual(t.searched, ['cam'], 'reuses the catalog search API');
    assert.equal(t.state.productResults.value.length, 2);

    await t.state.pickProduct(CAMISA);
    assert.equal(t.state.combinationChoice.value.id, 3, 'a product with combinations asks which one');
    t.state.pickCombination(CAMISA_DETAIL.combinations[0]);
    assert.equal(t.state.combinationChoice.value, null);
    await t.state.pickProduct(CALCETINES);
    await t.state.pickProduct(CALCETINES);
    assert.equal(t.state.noTicketLines.value.length, 2, 'picking the same product again adds a unit');
    assert.equal(t.state.noTicketLines.value[0].name, 'Camisa (Talla: M)');
    assert.equal(t.state.noTicketLines.value[1].quantity, 2);
    assert.equal(t.state.noTicketTotal(), 55.25, 'estimate at the current price');

    assert.equal(t.state.validationError(), 'Elige el motivo de la devolución');
    t.state.setReason('defective');
    assert.equal(t.state.noTicketLines.value[0].restock, false, 'defective unticks restock by default');
    t.state.noTicketLines.value[1].restock = true;
    assert.equal(t.state.validationError(), 'Elige cómo se devuelve: efectivo, tarjeta o vale');
    t.state.setMethod('cash');
    assert.equal(t.state.validationError(), '');

    await t.state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls)), [{
        lines: [
            { product_id: 3, id_product_attribute: 7, quantity: 1, restock: false },
            { product_id: 4, id_product_attribute: 0, quantity: 2, restock: true },
        ],
        method: 'cash', reason_code: 'defective', reason_text: '', card_confirmed: false,
    }], 'no price leaves the browser');
    assert.deepEqual(t.opened, [21], 'the credit note PDF opens when not printed');
    assert.match(t.emitted.at(-1)[1], /^Abono R2026-000021: 55\.25 € · 55\.25 € en efectivo/);
    assert.equal(t.state.noTicketLines.value.length, 0, 'ready for the next customer');
}

async function testNoTicketCardNeedsConfirmationAndVoucherShowsTheCode() {
    const calls = [];
    const t = await loadNoTicket(async (request) => { calls.push(request); return { data: { refund_id: 22, refunded_amount: 25, voucher_code: 'VALE2345', print_status: 'printed' } }; });
    await t.state.pickProduct(CALCETINES);
    await t.state.pickProduct(CALCETINES);
    t.state.setReason('size');

    t.state.setMethod('card');
    assert.equal(t.state.needsCardConfirmation(), true);
    assert.equal(t.state.validationError(), 'Confirma que has hecho la devolución en el datáfono');
    t.state.cardConfirmed.value = true;
    assert.equal(t.state.validationError(), '');

    t.state.setMethod('voucher');
    assert.equal(t.state.needsCardConfirmation(), false, 'a voucher needs no card confirmation');
    assert.equal(t.state.cardConfirmed.value, false, 'changing the method clears the card confirmation');
    await t.state.confirmRefund();

    assert.equal(calls[0].method, 'voucher');
    assert.equal(calls[0].card_confirmed, false);
    assert.equal(t.state.lastVoucher.value.code, 'VALE2345');
    assert.match(t.emitted.at(-1)[1], /Vale VALE2345/);
}

async function testNoTicketQuantityRemoveAndOtherReason() {
    const t = await loadNoTicket(async () => ({ data: {} }));
    assert.equal(t.state.validationError(), 'Añade al menos un producto');
    await t.state.pickProduct(CALCETINES);
    t.state.updateNoTicketQty(0, '0');
    assert.equal(t.state.noTicketLines.value[0].quantity, 1, 'at least one unit');
    t.state.updateNoTicketQty(0, '3');
    assert.equal(t.state.noTicketLines.value[0].quantity, 3);
    t.state.setReason('other');
    t.state.setMethod('cash');
    assert.equal(t.state.validationError(), 'Escribe el motivo');
    t.state.removeNoTicketLine(0);
    assert.equal(t.state.noTicketLines.value.length, 0);
}

async function testNoTicketPendingRefundsAreShownAndCanBeRetried() {
    const retried = [];
    const pending = [{ id: 30, total: 12.5, method: 'cash', created_at: '2026-11-03 10:00:00', error: null, voucher_unknown: false }];
    let pendingCalls = 0;
    const t = await loadNoTicket(async () => { throw new Error('HTTP 502: {"error":"PrestaShop refund service unavailable: timeout","retry":true}'); }, {
        refundPendingNoTicket: async () => { pendingCalls += 1; return { data: pendingCalls === 1 ? pending : [] }; },
    });
    assert.equal(t.state.pendingNoTicket.value[0].id, 30, 'pending refunds without ticket are listed on entry');

    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /Sin ticket/);

    const r = load(async () => ({ data: {} }), async (id) => { retried.push(id); return { data: { refund_id: id, refunded_amount: 12.5, cash_amount: 12.5 } }; }, [], {
        api: { refundPendingNoTicket: async () => ({ data: pending }), refundNoTicket: async () => ({ data: {} }) },
    });
    await r.state.openNoTicket();
    await r.state.retryNoTicket(30);
    assert.deepEqual(retried, [30]);
    assert.match(r.emitted.at(-1)[1], /12\.50 € en efectivo/);

    await t.state.pickProduct(CALCETINES);
    t.state.setReason('size');
    t.state.setMethod('cash');
    await t.state.confirmRefund();
    assert.match(t.emitted.at(-1)[1], /^PrestaShop no ha confirmado la devolución\. No entregues dinero/);
    assert.equal(t.state.noTicketLines.value.length, 1, 'the lines stay after an error');
}

async function testNoTicketApiCallsTheNewEndpoints() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/api.js'), 'utf8');
    const requests = [];
    const context = {
        window: { TPV_BASE: '', addEventListener: () => {}, location: { href: '' } },
        navigator: { onLine: true },
        fetch: async (url, opts) => { requests.push([url, opts.method, opts.body]); return { ok: true, status: 200, json: async () => ({ data: [] }) }; },
        Promise, Error, JSON, URLSearchParams, encodeURIComponent, console,
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, context, { filename: 'api.js' });

    await context.__api.refundNoTicket({ method: 'cash', lines: [] });
    await context.__api.refundPendingNoTicket();
    await context.__api.searchCatalog('cam isa');
    await context.__api.catalogProduct(3);

    assert.deepEqual(requests.map((r) => [r[0], r[1]]), [
        ['/api/refund/no-ticket', 'POST'],
        ['/api/refund/pending-no-ticket', 'GET'],
        ['/api/catalog/search?q=cam+isa&limit=20', 'GET'],
        ['/api/catalog/product/3', 'GET'],
    ]);
    assert.deepEqual(JSON.parse(requests[0][2]), { method: 'cash', lines: [] });
}


const PANTALON_ORDER = {
    ps_order_id: 42, reference: 'REF42', payment_method: 'cash', tender: { cash: 40, card: 0 },
    lines: [{ name: 'Pantalón', product_id: 5, id_product_attribute: 0, qty: 1, paid_total: 40, refundable_qty: 1 }],
};
const CHAQUETA = { id: 6, name: 'Chaqueta', price: 55, has_combinations: false };
const CINTURON = { id: 7, name: 'Cinturón', price: 25, has_combinations: false };

/** Loads the screen on a selected order in exchange mode, with a fake catalog and exchange API. */
function loadExchange(order, exchangeOrder, extraApi = {}, extra = {}) {
    const opened = [];
    const loaded = load(async () => { throw new Error('a plain refund must not be sent'); }, undefined, opened, {
        api: {
            searchCatalog: async () => ({ data: [CHAQUETA, CINTURON] }),
            catalogProduct: async () => ({ data: null }),
            exchangeOrder,
            ...extraApi,
        },
        ...extra,
    });
    loaded.state.selectOrder(order);
    loaded.state.startExchange();
    return { ...loaded, opened };
}

async function testExchangeFortyForFiftyFiveCollectsTheBalanceAndShowsBothDocuments() {
    const calls = [];
    const t = loadExchange(PANTALON_ORDER, async (id, request) => {
        calls.push([id, request]);
        return { data: { exchange_id: 3, status: 'done', credit: 40, new_total: 55, balance: 15,
            refund: { refund_id: 9, credit_note_number: 'R2026-000009', cash_amount: 0, card_amount: 0, print_status: 'pdf' },
            sale: { ps_order_id: 990, reference: 'NEWREF', payable: 15, change_due: 5, print_status: 'dispatched' } } };
    });

    assert.equal(t.state.exchangeMode.value, true);
    assert.equal(t.state.validationError(), 'Selecciona al menos una línea a devolver');
    t.state.toggleLine(0);
    assert.equal(t.state.validationError(), 'Añade al menos un artículo nuevo');
    t.state.productQuery.value = 'cha';
    await t.state.searchProducts();
    assert.equal(t.state.productResults.value.length, 2, 'reuses the catalog search');
    await t.state.pickProduct(CHAQUETA);
    assert.equal(t.state.exchangeLines.value.length, 1, 'picked items go to the exchange, not to a refund without ticket');
    assert.equal(t.state.noTicketLines.value.length, 0);
    assert.equal(t.state.exchangeCredit(), 40);
    assert.equal(t.state.exchangeNewTotal(), 55);
    assert.equal(t.state.exchangeBalance(), 15);

    assert.equal(t.state.validationError(), 'Elige el motivo de la devolución');
    t.state.setReason('size');
    assert.equal(t.state.validationError(), 'Elige cómo paga la diferencia');
    t.state.setExchangePayment('cash');
    t.state.exchangeTendered.value = '10';
    assert.equal(t.state.validationError(), 'El efectivo entregado no cubre la diferencia');
    t.state.exchangeTendered.value = '20';
    assert.equal(t.state.needsCardConfirmation(), false);
    assert.equal(t.state.validationError(), '');

    await t.state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls)), [[42, {
        return_lines: [{ line_index: 0, quantity: 1, restock: true }],
        reason_code: 'size', reason_text: '',
        new_cart_data: { lines: [{ product_id: 6, id_product_attribute: 0, qty: 1, price: 55, name: 'Chaqueta' }], total: 55 },
        payment_method: 'cash', amount_tendered: 20, card_confirmed: false,
    }]]);
    assert.deepEqual(t.opened, [9], 'the credit note PDF opens when not printed');
    assert.deepEqual(JSON.parse(JSON.stringify(t.state.lastExchange.value)), {
        creditNote: 'R2026-000009', saleOrderId: 990, saleReference: 'NEWREF', balance: 15, changeDue: 5, cashBack: 0, cardBack: 0,
    });
    assert.match(t.emitted.at(-1)[1], /Abono R2026-000009/);
    assert.match(t.emitted.at(-1)[1], /NEWREF/);
    assert.match(t.emitted.at(-1)[1], /cobrar 15\.00 €/);
    assert.equal(t.state.selectedOrder.value, null, 'ready for the next customer');
    assert.equal(t.state.exchangeMode.value, false);
}

const FREE_ITEM = {
    props: { freeItemSettings: { enabled: true, role: 'all', max_price: 1000, vat_rates: [21, 10], allowed: true } },
    globals: { FreeItemModal: {} },
};

async function testFreeItemsAreNewItemsOfAnExchangeSentAsTheCheckoutDoes() {
    const calls = [];
    const t = loadExchange(PANTALON_ORDER, async (id, request) => { calls.push(request); return { data: { status: 'done', refund: {}, sale: {} } }; }, {}, FREE_ITEM);
    t.state.toggleLine(0);
    t.state.setReason('size');
    assert.equal(t.state.freeItemAllowed(), true);
    t.state.showFreeItem.value = true;
    t.state.addFreeItem({ concept: 'Arreglo', price: 25, vatRate: 21, qty: 1 });
    t.state.addFreeItem({ concept: 'Curso', price: 30, vatRate: 10, qty: 1 });
    await t.state.pickProduct(CINTURON);
    assert.equal(t.state.noTicketLines.value.length, 0);
    assert.equal(t.state.exchangeNewTotal(), 80);
    assert.equal(t.state.exchangeBalance(), 40);

    t.state.setExchangePayment('card');
    assert.equal(t.state.validationError(), '');
    await t.state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0].new_cart_data)), {
        lines: [
            { free_item: true, concept: 'Arreglo', name: 'Arreglo', product_id: 0, id_product_attribute: 0, qty: 1, price: 25, vat_rate: 21, discount: 0 },
            { free_item: true, concept: 'Curso', name: 'Curso', product_id: 0, id_product_attribute: 0, qty: 1, price: 30, vat_rate: 10, discount: 0 },
            { product_id: 7, id_product_attribute: 0, qty: 1, price: 25, name: 'Cinturón' },
        ],
        total: 80,
    });
}

async function testTwoFreeLinesOfAnExchangeNeverCollide() {
    const t = loadExchange(PANTALON_ORDER, async () => ({ data: {} }), {}, FREE_ITEM);
    const same = { concept: 'Arreglo', price: 10, vatRate: 21, qty: 1 };
    t.state.addFreeItem(same);
    t.state.addFreeItem(same);
    await t.state.pickProduct(CINTURON);
    await t.state.pickProduct(CINTURON);
    const lines = t.state.exchangeLines.value;
    assert.deepEqual([...lines.map((l) => l.quantity)], [1, 1, 2], 'free lines are never merged, catalog ones still are');
    assert.equal(new Set(lines.map((l) => l.key)).size, 3, 'each line has its own key');
    assert.ok(lines.every((l) => l.key));

    t.state.stepNoTicketQty(1, 1);
    assert.deepEqual([...lines.map((l) => l.quantity)], [1, 2, 2]);
    assert.equal(t.state.exchangeNewTotal(), 80);
    const kept = lines[1].key;
    t.state.removeNoTicketLine(0);
    assert.equal(t.state.exchangeLines.value[0].key, kept);
    assert.equal(t.state.exchangeNewTotal(), 70);
    t.state.updateNoTicketQty(0, 5000);
    assert.equal(t.state.exchangeLines.value[0].quantity, 999, 'the most the server takes for a free item');

    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /in exchangeLines" :key="line\.key"/);
}

async function testTheFreeItemButtonOfAnExchangeFollowsTheSaleScreen() {
    const allowed = (extra) => loadExchange(PANTALON_ORDER, async () => ({ data: {} }), {}, extra).state.freeItemAllowed();
    assert.equal(allowed(FREE_ITEM), true);
    assert.equal(allowed({ ...FREE_ITEM, props: { freeItemSettings: null } }), false, 'not allowed, switched off or not loaded');
    assert.equal(allowed({ ...FREE_ITEM, globals: {} }), false, 'without FreeItemModal.js the exchange still works');

    const t = loadExchange(PANTALON_ORDER, async () => ({ data: {} }), {}, FREE_ITEM);
    t.state.showFreeItem.value = true;
    t.state.cancelExchange();
    assert.equal(t.state.showFreeItem.value, false, 'the window closes with the exchange');

    const read = (file) => fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/' + file), 'utf8');
    assert.match(read('SaleScreen.js'), /<refund-screen [^>]*:free-item-settings="freeItemAllowed \? freeItemSettings : null"/);
    const source = read('RefundScreen.js');
    assert.match(source, /v-if="freeItemAllowed\(\)" @click="showFreeItem = true"/);
    assert.match(source, /<free-item-modal v-if="exchangeMode && showFreeItem && freeItemAllowed\(\)" :settings="freeItemSettings" :receive="addFreeItem" @close="showFreeItem = false" \/>/);

    const template = fs.readFileSync(path.resolve(__dirname, '../../templates/pos.html.twig'), 'utf8');
    for (const file of ['FreeItemModal', 'SaleScreen', 'RefundScreen']) {
        assert.match(template, new RegExp(file + '\\.js\\?v=(20261224-free-item-[a-z]+|20261230-line-discount)-v\\d+"'), file + ': the tills load the new file');
    }
}

async function testExchangeFiftyFiveForFortyRefundsTheDifferenceByTheOriginalCard() {
    const calls = [];
    const order = { ...PANTALON_ORDER, payment_method: 'card', tender: { cash: 0, card: 55 }, lines: [{ ...PANTALON_ORDER.lines[0], name: 'Chaqueta', paid_total: 55 }] };
    const t = loadExchange(order, async (id, request) => { calls.push(request); return { data: { exchange_id: 4, status: 'done', balance: -15, refund: { refund_id: 10, credit_note_number: 'R2026-000010', cash_amount: 0, card_amount: 15, print_status: 'printed' }, sale: { ps_order_id: 991, reference: 'NEW2', payable: 0, change_due: 0 } } }; });
    t.state.toggleLine(0);
    await t.state.pickProduct({ id: 5, name: 'Pantalón', price: 40, has_combinations: false });
    t.state.setReason('size');
    assert.equal(t.state.exchangeBalance(), -15);
    assert.deepEqual(JSON.parse(JSON.stringify(t.state.exchangePayoutSplit())), { cash: 0, card: 15 });
    assert.equal(t.state.needsCardConfirmation(), true);
    assert.equal(t.state.validationError(), 'Confirma que has hecho la devolución en el datáfono');
    t.state.cardConfirmed.value = true;
    assert.equal(t.state.validationError(), '', 'no payment is collected when the shop owes the difference');

    await t.state.confirmRefund();
    assert.equal(calls[0].payment_method, '');
    assert.equal(calls[0].amount_tendered, 0);
    assert.equal(calls[0].card_confirmed, true);
    assert.deepEqual(t.opened, [], 'printed: no PDF');
    assert.match(t.emitted.at(-1)[1], /15\.00 € a tarjeta/);
}

async function testMixedBalanceSendsTheCashPart() {
    const calls = [];
    const t = loadExchange(PANTALON_ORDER, async (id, request) => { calls.push(request); return { data: { status: 'done', refund: {}, sale: {} } }; });
    t.state.toggleLine(0);
    await t.state.pickProduct(CHAQUETA);
    t.state.setReason('size');
    t.state.setExchangePayment('mixed');
    t.state.exchangeCash.value = '15';
    assert.equal(t.state.validationError(), 'El efectivo del pago mixto debe ser menor que la diferencia');
    t.state.exchangeCash.value = '5';
    assert.equal(t.state.validationError(), '');
    await t.state.confirmRefund();
    assert.equal(calls[0].payment_method, 'mixed');
    assert.equal(calls[0].cash_amount, 5);
    assert.equal(calls[0].amount_tendered, 5);
}

async function testFailedNewSaleKeepsTheCreditOpenAndTheExchangeCanBeRetried() {
    const retried = [];
    const t = loadExchange(PANTALON_ORDER, async () => ({ data: { exchange_id: 5, status: 'credit_open', credit: 40, new_total: 55, balance: 15,
        refund: { refund_id: 11, credit_note_number: 'R2026-000011', cash_amount: 0, print_status: 'printed' }, sale: null, sale_error: 'timeout', sale_outcome_unknown: true } }), {
        exchangeRetry: async (id) => { retried.push(id); return { data: { exchange_id: id, status: 'done', balance: 15, refund: { refund_id: 11, print_status: 'none' }, sale: { ps_order_id: 992, reference: 'NEW3', payable: 15, change_due: 0 } } }; },
    });
    t.state.toggleLine(0);
    await t.state.pickProduct(CHAQUETA);
    t.state.setReason('size');
    t.state.setExchangePayment('card');

    await t.state.confirmRefund();
    assert.match(t.emitted.at(-1)[1], /^Abono R2026-000011 emitido, pero la venta nueva no se ha creado/);
    assert.match(t.emitted.at(-1)[1], /comprueba en PrestaShop/);
    assert.ok(t.state.selectedOrder.value, 'stays on the order');
    assert.equal(t.state.selectedOrder.value.open_exchange.id, 5);
    assert.equal(t.state.exchangeMode.value, false);
    assert.equal(t.state.validationError(), 'Hay un cambio pendiente: complétalo primero');

    await t.state.retryExchange();
    assert.deepEqual(retried, [5]);
    assert.match(t.emitted.at(-1)[1], /NEW3/);
    assert.equal(t.state.lastExchange.value.saleReference, 'NEW3');
    assert.equal(t.state.selectedOrder.value, null);
}

async function testOrderWithAnOpenExchangeOffersOnlyItsRetry() {
    const t = loadExchange({ ...PANTALON_ORDER, pending_refund: { id: 7, total: 40 }, open_exchange: { id: 6, status: 'pending', credit_applied: 40, new_total: 55, balance: 15, error: null } }, async () => { throw new Error('no new exchange'); });
    t.state.toggleLine(0);
    await t.state.pickProduct(CHAQUETA);
    t.state.setReason('size');
    t.state.setExchangePayment('card');
    assert.equal(t.state.validationError(), 'Hay un cambio pendiente: complétalo primero');
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /selectedOrder\.pending_refund && !selectedOrder\.open_exchange/, 'the refund retry banner gives way to the exchange one');
    assert.match(source, />Cambiar</);
}

async function testExchangeApiCallsAreNeverQueuedOffline() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/api.js'), 'utf8');
    const requests = [];
    const context = {
        window: { TPV_BASE: '', addEventListener: () => {}, location: { href: '' } },
        navigator: { onLine: true },
        fetch: async (url, opts) => { requests.push([url, opts.method, opts.body]); return { ok: true, status: 200, json: async () => ({ data: {} }) }; },
        Promise, Error, JSON, URLSearchParams, encodeURIComponent, console,
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, context, { filename: 'api.js' });

    await context.__api.exchangeOrder(42, { return_lines: [] });
    await context.__api.exchangeRetry(5);
    await context.__api.exchangeVoucher(5);
    assert.deepEqual(requests.map((r) => [r[0], r[1]]), [['/api/exchange', 'POST'], ['/api/exchange/5/retry', 'POST'], ['/api/exchange/5/voucher', 'POST']]);
    assert.deepEqual(JSON.parse(requests[0][2]), { return_lines: [], ps_order_id: 42 });

    const offline = { ...context, navigator: { onLine: false }, fetch: async () => { throw new Error('must not be sent'); } };
    offline.globalThis = offline;
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, offline, { filename: 'api.js' });
    await assert.rejects(() => offline.__api.exchangeOrder(42, {}), /not sent or queued/);
    await assert.rejects(() => offline.__api.exchangeVoucher(5), /not sent or queued/);
}

async function testRefundOfASalePaidWithExchangeCreditShowsTheVoucherPart() {
    const { state } = load(async () => ({ data: {} }));
    state.selectOrder({ ...PANTALON_ORDER, payment_method: 'exchange', tender: { cash: 15, card: 0, exchange_credit: 40 },
        lines: [{ name: 'Chaqueta', product_id: 6, id_product_attribute: 0, qty: 1, paid_total: 55, refundable_qty: 1 }] });
    state.toggleLine(0);
    // Same three-way rule as the server: 55 x 15/55 in cash, the credit share as a voucher.
    assert.deepEqual(JSON.parse(JSON.stringify(state.estimatedSplit())), { cash: 15, card: 0, voucher: 40 });
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /En vale \(PrestaShop\): \{\{ estimatedSplit\(\)\.voucher\.toFixed\(2\) \}\} €/);
}

async function testCreditOpenExchangeCanBeClosedWithAVoucherAfterConfirming() {
    const closed = [];
    const t = loadExchange({ ...PANTALON_ORDER, open_exchange: { id: 6, status: 'credit_open', credit_applied: 40, new_total: 55, balance: 15, error: 'Product not found' } }, async () => { throw new Error('no new exchange'); }, {
        exchangeVoucher: async (id) => { closed.push(id); return { data: { exchange_id: id, status: 'closed_voucher', voucher_code: 'CAMB1XYZ', voucher_amount: 40 } }; },
    });

    t.state.closeExchangeWithVoucher();
    assert.deepEqual(closed, [], 'asks before issuing the voucher');
    assert.equal(t.state.exchangeVoucherConfirm.value, true);

    await t.state.confirmExchangeVoucher();
    assert.deepEqual(closed, [6]);
    assert.match(t.emitted.at(-1)[1], /Cambio #6 cerrado con vale CAMB1XYZ de 40\.00 €/);
    assert.equal(t.emitted.at(-1)[2], 'var(--green)');
    assert.deepEqual(JSON.parse(JSON.stringify(t.state.exchangeVoucher.value)), { code: 'CAMB1XYZ', amount: 40 });
    assert.equal(t.state.selectedOrder.value.open_exchange, null);
    assert.equal(t.state.exchangeVoucherConfirm.value, false);

    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /v-if="selectedOrder\.open_exchange\.status === 'credit_open'" @click="closeExchangeWithVoucher"[^>]*>Cerrar con vale</);
}

async function testVoucherCloseErrorsKeepTheOpenCreditAndPendingExchangesCannotBeClosed() {
    const closed = [];
    const t = loadExchange({ ...PANTALON_ORDER, open_exchange: { id: 6, status: 'credit_open', credit_applied: 40, new_total: 55, balance: 15, error: null } }, async () => { throw new Error('no new exchange'); }, {
        exchangeVoucher: async (id) => { closed.push(id); throw new Error('HTTP 409: {"error":"a voucher is never created twice automatically"}'); },
    });
    t.state.closeExchangeWithVoucher();
    await t.state.confirmExchangeVoucher();
    assert.deepEqual(closed, [6]);
    assert.match(t.emitted.at(-1)[1], /never created twice automatically/);
    assert.equal(t.state.selectedOrder.value.open_exchange.id, 6, 'the banner stays');
    assert.equal(t.state.exchangeVoucher.value, null);

    const pending = loadExchange({ ...PANTALON_ORDER, open_exchange: { id: 7, status: 'pending', credit_applied: 40, new_total: 55, balance: 15, error: null } }, async () => { throw new Error('no new exchange'); }, {
        exchangeVoucher: async () => { throw new Error('must not close a pending exchange'); },
    });
    pending.state.closeExchangeWithVoucher();
    assert.equal(pending.state.exchangeVoucherConfirm.value, false);
}

async function testTouchSteppersMoveQuantitiesWithinTheSameLimits() {
    const calls = [];
    const { state } = load(async (id, request) => { calls.push(request); return { data: { refunded_amount: 0 } }; });
    state.selectOrder({ ...ORDER, lines: [{ name: 'Camisetas', product_id: 3, id_product_attribute: 0, qty: 3, paid_total: 30, refundable_qty: 2 }] });
    state.toggleLine(0);
    assert.equal(state.selectedLines.value[0].refundQty, 2, 'starts at everything still refundable');
    state.stepRefundQty(0, 1);
    assert.equal(state.selectedLines.value[0].refundQty, 2, '+ never goes over the refundable quantity');
    state.stepRefundQty(0, -1);
    assert.equal(state.selectedLines.value[0].refundQty, 1);
    state.stepRefundQty(0, -1);
    assert.equal(state.selectedLines.value[0].refundQty, 1, '− never goes under one unit');
    state.stepRefundQty(5, 1); // unknown line: no-op
    state.setReason('size');
    state.cardConfirmed.value = true;
    await state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0].lines)), [{ line_index: 0, quantity: 1, restock: true }], 'the stepped quantity is what is sent');

    const t = await loadNoTicket(async () => ({ data: {} }));
    await t.state.pickProduct(CALCETINES);
    t.state.stepNoTicketQty(0, 1);
    t.state.stepNoTicketQty(0, 1);
    assert.equal(t.state.noTicketLines.value[0].quantity, 3);
    t.state.stepNoTicketQty(0, -1);
    t.state.stepNoTicketQty(0, -1);
    t.state.stepNoTicketQty(0, -1);
    assert.equal(t.state.noTicketLines.value[0].quantity, 1, 'no-ticket − stops at one unit');

    const x = loadExchange(PANTALON_ORDER, async () => ({ data: {} }));
    await x.state.pickProduct(CINTURON);
    x.state.stepNoTicketQty(0, 1);
    assert.equal(x.state.exchangeLines.value[0].quantity, 2, 'in an exchange + moves the new item');
    assert.equal(x.state.exchangeNewTotal(), 50);

    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /@click\.stop="stepRefundQty\(idx, -1\)"/, 'refund lines have a − button');
    assert.match(source, /@click\.stop="stepRefundQty\(idx, 1\)"/, 'refund lines have a + button');
    assert.equal((source.match(/@click="stepNoTicketQty\(idx, -1\)"/g) || []).length, 2, 'no-ticket and exchange lines have a − button');
    assert.equal((source.match(/@click="stepNoTicketQty\(idx, 1\)"/g) || []).length, 2, 'no-ticket and exchange lines have a + button');
    assert.doesNotMatch(source, /type="number" :value="line\./, 'quantities are no longer typed');
    assert.doesNotMatch(source, /blue/, 'no blue in the refund screen');
}

const ONLINE_ORDER = {
    ps_order_id: 77, online: true, reference: 'XKBKNABJK', payment_method: 'online', tender: null, total: 37,
    customer_name: 'Ana Pérez', state: 'Entregado', created_at: '2026-10-20 10:00:00', delivered_at: '2026-10-30 12:00:00',
    lines: [
        { name: 'Camisa - Talla: M', product_id: 3, id_product_attribute: 7, qty: 1, paid_total: 27, refundable_qty: 1 },
        { name: 'Calcetines', product_id: 4, id_product_attribute: 0, qty: 3, paid_total: 10, refundable_qty: 3 },
    ],
};

async function testOnlineOrderRefundPaysNothingAndLeavesTheWebRefundPending() {
    const calls = [];
    const { state, emitted } = load(async (id, request) => {
        calls.push([id, request]);
        return { data: { refund_id: 11, credit_note_number: 'R2026-000011', refunded_amount: 27, cash_amount: 0, card_amount: 0, online: true, web_refund_amount: 27 } };
    });
    state.selectOrder(ONLINE_ORDER);
    assert.equal(state.isOnline(), true);
    assert.equal(state.deliveredLabel(), 'Entregado el 30/10/2026');
    state.toggleLine(0);
    state.setReason('size');

    assert.deepEqual(JSON.parse(JSON.stringify(state.estimatedSplit())), { cash: 0, card: 0, web: 27 });
    assert.equal(state.needsCardConfirmation(), false, 'nothing is refunded on the payment terminal');
    assert.equal(state.validationError(), '');

    await state.confirmRefund();
    assert.deepEqual(JSON.parse(JSON.stringify(calls)), [[77, { lines: [{ line_index: 0, quantity: 1, restock: true }], reason_code: 'size', reason_text: '', card_confirmed: false }]]);
    const message = emitted.at(-1)[1];
    assert.match(message, /^Abono R2026-000011: 27\.00 €/);
    assert.match(message, /reembolso pendiente en la web 27\.00 €/);
    assert.doesNotMatch(message, /efectivo|tarjeta/);
}

async function testTpvSaleIsNotMarkedOnline() {
    const { state } = load(async () => ({ data: {} }));
    state.selectOrder(ORDER);
    assert.equal(state.isOnline(), false);
    assert.equal(state.deliveredLabel(), '');
    state.toggleLine(0);
    assert.deepEqual(JSON.parse(JSON.stringify(state.estimatedSplit())), { cash: 10.08, card: 14.1 }, 'TPV sales keep the tender split');
}

async function testUndeliveredOrTpvMadeOnlineOrdersAreBlocked() {
    const { state } = load(async () => { throw new Error('must not be sent'); });
    state.selectOrder({ ...ONLINE_ORDER, delivered_at: null, state: 'Enviado' });
    assert.equal(state.deliveredLabel(), 'Sin entregar (Enviado)');
    state.toggleLine(0);
    state.setReason('size');
    assert.equal(state.validationError(), 'Pedido online sin entregar: no se puede devolver ni cambiar');
    state.startExchange();
    assert.equal(state.validationError(), 'Pedido online sin entregar: no se puede devolver ni cambiar');

    state.selectOrder({ ...ONLINE_ORDER, created_by_tpv: true });
    state.toggleLine(0);
    state.setReason('size');
    assert.equal(state.validationError(), 'Pedido de un TPV sin registro aquí: devuélvelo desde el back office de PrestaShop');
}

async function testOnlineExchangeOwedToTheCustomerIsAPendingWebRefund() {
    const calls = [];
    const t = loadExchange(ONLINE_ORDER, async (id, request) => {
        calls.push([id, request]);
        return { data: { exchange_id: 4, status: 'done', credit: 27, new_total: 25, balance: -2,
            refund: { refund_id: 12, credit_note_number: 'R2026-000012', cash_amount: 0, card_amount: 0, online: true, web_refund_amount: 2 },
            sale: { ps_order_id: 991, reference: 'NEWREF', payable: 0, change_due: 0 } } };
    });
    t.state.toggleLine(0);
    await t.state.pickProduct(CINTURON);
    t.state.setReason('size');
    assert.equal(t.state.exchangeBalance(), -2);
    assert.deepEqual(JSON.parse(JSON.stringify(t.state.exchangePayoutSplit())), { cash: 0, card: 0, web: 2 });
    assert.equal(t.state.needsCardConfirmation(), false);
    assert.equal(t.state.validationError(), '');

    await t.state.confirmRefund();
    assert.equal(calls[0][0], 77);
    assert.equal(calls[0][1].payment_method, '');
    assert.equal(calls[0][1].card_confirmed, false);
    assert.match(t.emitted.at(-1)[1], /reembolso pendiente en la web 2\.00 €/);
    assert.equal(t.state.lastExchange.value.webBack, 2);
}

async function testOnlineExchangeWithBalanceForTheShopIsCollectedNormally() {
    const t = loadExchange(ONLINE_ORDER, async () => ({ data: {} }));
    t.state.toggleLine(0);
    await t.state.pickProduct(CHAQUETA);
    t.state.setReason('size');
    assert.equal(t.state.exchangeBalance(), 28);
    assert.equal(t.state.validationError(), 'Elige cómo paga la diferencia');
    t.state.setExchangePayment('card');
    assert.equal(t.state.validationError(), '');
}

async function testTemplateShowsTheOnlineBadgeDeliveryAndWebRefundSummary() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/RefundScreen.js'), 'utf8');
    assert.match(source, /<span v-if="order\.online" class="tpv-tag">Pedido online<\/span>/, 'online badge in the results');
    assert.match(source, /<span v-if="isOnline\(\)" class="tpv-tag">Pedido online<\/span>/, 'online badge on the selected order');
    assert.match(source, /\{\{ deliveredLabel\(\) \}\}/);
    assert.match(source, /Reembolso pendiente en la web: \{\{ euros\(estimatedSplit\(\)\.web\) \}\}/);
    assert.match(source, /Reembolso pendiente en la web: \{\{ euros\(exchangePayoutSplit\(\)\.web\) \}\}/);
    const css = fs.readFileSync(path.resolve(__dirname, '../../public/assets/css/app.css'), 'utf8');
    const tag = /\.tpv-tag\s*\{([^}]*)\}/.exec(css);
    assert.ok(tag, '.tpv-tag is defined');
    assert.match(tag[1], /color:\s*var\(--amber\)/, 'amber on amber-bg: a pair the contrast guard checks');
    assert.match(tag[1], /background:\s*var\(--amber-bg\)/);
}

// PRD venta-local-primero D1: a sale stored locally but not uploaded yet has no
// PrestaShop order id; it is refunded and exchanged by its local order_id.
const LOCAL_SALE = {
    order_id: 15, ps_order_id: null, synced: false, reference: 'A26000015', payment_method: 'cash', tender: { cash: 30, card: 0 },
    lines: [{ name: 'Camisa', product_id: 3, id_product_attribute: 0, qty: 1, paid_total: 30, refundable_qty: 1 }],
};

async function testSaleNotUploadedYetIsRefundedByItsLocalIdAndLabelledByItsTicketCode() {
    const calls = [];
    const { state, emitted } = load(async (id, request) => {
        calls.push([id, request]);
        return { data: { refund_id: 21, credit_note_number: 'R2026-000021', refunded_amount: 30, cash_amount: 30, card_amount: 0, queued: true, order_id: 15, ps_order_id: null } };
    });
    state.selectOrder(LOCAL_SALE);
    assert.equal(state.orderLabel(LOCAL_SALE), 'A26000015', 'no "#null": the ticket code names it');
    assert.equal(state.orderLabel(ORDER), '#42');
    assert.equal(state.orderKey(LOCAL_SALE), 'sale-15');
    state.toggleLine(0);
    state.setReason('size');
    assert.equal(state.validationError(), '');

    await state.confirmRefund();

    assert.equal(calls.length, 1);
    assert.equal(calls[0][0], null);
    assert.deepEqual(JSON.parse(JSON.stringify(calls[0][1])), {
        lines: [{ line_index: 0, quantity: 1, restock: true }],
        reason_code: 'size', reason_text: '', card_confirmed: false, order_id: 15,
    });
    assert.match(emitted.at(-1)[1], /R2026-000021/);
    assert.match(emitted.at(-1)[1], /se sube a PrestaShop/);
    assert.equal(state.selectedOrder.value, null, 'done: back to the search');
}

async function testVoucherPrestaShopCannotCreateOffersCashOrCardInstead() {
    const calls = [];
    const offline = 'HTTP 503: {"error":"Sin conexión con PrestaShop: el vale no se puede crear ahora. Elige efectivo o tarjeta.","code":"voucher_unavailable","retry":false}';
    const { state, emitted } = load(async (id, request) => {
        calls.push([id, request]);
        if (calls.length === 1) throw new Error(offline);
        return { data: { refund_id: 22, credit_note_number: 'R2026-000022', refunded_amount: 18.33, cash_amount: 18.33 } };
    });
    state.selectOrder({ ...LOCAL_SALE, tender: { cash: 15, card: 0, exchange_credit: 40 } });
    state.toggleLine(0);
    state.setReason('size');

    await state.confirmRefund();

    assert.equal(emitted.at(-1)[1], 'Sin conexión con PrestaShop: el vale no se puede crear ahora. Elige efectivo o tarjeta.');
    assert.equal(state.voucherUnavailable.value, true);
    assert.ok(state.selectedOrder.value, 'stays on the sale to choose another tender');

    await state.refundVoucherShareAs('cash');

    assert.equal(calls.length, 2);
    assert.equal(calls[1][1].voucher_fallback, 'cash');
    assert.equal(calls[1][1].order_id, 15);
    assert.equal(state.voucherUnavailable.value, false);
}

async function testNoTicketVoucherOfflineShowsTheMessageAndAsksForAnotherMethod() {
    const t = await loadNoTicket(async () => {
        throw new Error('HTTP 503: {"error":"Sin conexión con PrestaShop: el vale no se puede crear ahora. Elige efectivo o tarjeta.","code":"voucher_unavailable","retry":false}');
    });
    t.state.setMethod('voucher');
    await t.state.confirmRefund();

    assert.equal(t.emitted.at(-1)[1], 'Sin conexión con PrestaShop: el vale no se puede crear ahora. Elige efectivo o tarjeta.');
    assert.equal(t.state.refundMethod.value, '', 'the cashier picks cash or card');
}

async function testExchangeOfASaleNotUploadedYetSendsItsLocalId() {
    const calls = [];
    const t = loadExchange(LOCAL_SALE, async (id, request) => {
        calls.push([id, request]);
        return { data: { exchange_id: 4, status: 'done', credit: 30, new_total: 55, balance: 25,
            refund: { refund_id: 23, credit_note_number: 'R2026-000023', cash_amount: 0, card_amount: 0, print_status: 'printed' },
            sale: { order_id: 16, ps_order_id: null, reference: 'A26000016', payable: 25, change_due: 0, print_status: 'dispatched' } } };
    });
    t.state.toggleLine(0);
    await t.state.pickProduct(CHAQUETA);
    t.state.setReason('size');
    t.state.setExchangePayment('card');

    await t.state.confirmRefund();

    assert.equal(calls.length, 1);
    assert.equal(calls[0][0], null);
    assert.equal(calls[0][1].order_id, 15);
    assert.equal(t.state.lastExchange.value.saleReference, 'A26000016');
}

async function testCheckoutAndRefundsAreNeverReplayedTwiceFromTheOfflineQueue() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/api.js'), 'utf8');
    const requests = [];
    let fail = true;
    const context = {
        window: { TPV_BASE: '', addEventListener: () => {}, location: { href: '' } },
        navigator: { onLine: true },
        fetch: async (url, opts) => {
            requests.push([url, opts.body]);
            if (fail) throw new TypeError('Failed to fetch');
            return { ok: true, status: 200, json: async () => ({ data: {} }) };
        },
        Promise, Error, JSON, URLSearchParams, encodeURIComponent, console,
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__api = ApiClient;`, context, { filename: 'api.js' });

    await assert.rejects(context.__api.checkout({ payment_method: 'cash', request_id: 'attempt-1' }));
    await assert.rejects(context.__api.refundOrder(null, { order_id: 15, lines: [] }));
    assert.equal(context.__api.pendingCount(), 1, 'only the checkout is queued: it carries its request_id');
    fail = false;
    await context.__api.flush();
    assert.deepEqual(requests.map((r) => [r[0], JSON.parse(r[1]).request_id || null]), [
        ['/api/checkout', 'attempt-1'],
        ['/api/refund', null],
        ['/api/checkout', 'attempt-1'],
    ], 'the replay repeats the same request_id, so the server returns the same sale');
    assert.deepEqual(JSON.parse(requests[1][1]), { order_id: 15, lines: [], ps_order_id: null });
}

async function testTicketListNamesASaleNotUploadedYetByItsTicketCode() {
    const source = fs.readFileSync(path.resolve(__dirname, '../../public/assets/js/components/TicketListPanel.js'), 'utf8');
    const context = {
        Vue: { ref, computed: (fn) => ({ get value() { return fn(); } }), watch() {}, onMounted() {} },
        useParkedTickets: { state: { tickets: [] }, refresh: async () => {}, removeTicket: async () => {} },
        ApiClient: { searchOrders: async () => ({ data: [] }) },
    };
    context.globalThis = context;
    vm.runInNewContext(`${source}\nglobalThis.__panel = TicketListPanel;`, context, { filename: 'TicketListPanel.js' });
    const state = context.__panel.setup({}, { emit: () => {} });

    assert.equal(state.orderLabel(LOCAL_SALE), 'A26000015');
    assert.equal(state.orderLabel(ORDER), '#42 — REF42');
    assert.equal(state.orderKey(LOCAL_SALE), 'sale-15');
    assert.equal(state.orderKey(ORDER), 'ps-42');
    assert.doesNotMatch(context.__panel.template, /:key="order\.ps_order_id"/, 'unsynced sales all have a null ps_order_id');
}

(async () => {
    await testTicketListNamesASaleNotUploadedYetByItsTicketCode();
    await testSaleNotUploadedYetIsRefundedByItsLocalIdAndLabelledByItsTicketCode();
    await testVoucherPrestaShopCannotCreateOffersCashOrCardInstead();
    await testNoTicketVoucherOfflineShowsTheMessageAndAsksForAnotherMethod();
    await testExchangeOfASaleNotUploadedYetSendsItsLocalId();
    await testCheckoutAndRefundsAreNeverReplayedTwiceFromTheOfflineQueue();
    await testTouchSteppersMoveQuantitiesWithinTheSameLimits();
    await testExchangeApiCallsAreNeverQueuedOffline();
    await testExchangeFortyForFiftyFiveCollectsTheBalanceAndShowsBothDocuments();
    await testExchangeFiftyFiveForFortyRefundsTheDifferenceByTheOriginalCard();
    await testFreeItemsAreNewItemsOfAnExchangeSentAsTheCheckoutDoes();
    await testTwoFreeLinesOfAnExchangeNeverCollide();
    await testTheFreeItemButtonOfAnExchangeFollowsTheSaleScreen();
    await testMixedBalanceSendsTheCashPart();
    await testFailedNewSaleKeepsTheCreditOpenAndTheExchangeCanBeRetried();
    await testOrderWithAnOpenExchangeOffersOnlyItsRetry();
    await testRefundOfASalePaidWithExchangeCreditShowsTheVoucherPart();
    await testCreditOpenExchangeCanBeClosedWithAVoucherAfterConfirming();
    await testVoucherCloseErrorsKeepTheOpenCreditAndPendingExchangesCannotBeClosed();
    await testNoTicketApiCallsTheNewEndpoints();
    await testNoTicketPicksProductsAndCombinationsAndSendsOnlyIdsQuantitiesRestockAndMethod();
    await testNoTicketCardNeedsConfirmationAndVoucherShowsTheCode();
    await testNoTicketQuantityRemoveAndOtherReason();
    await testNoTicketPendingRefundsAreShownAndCanBeRetried();
    await testExpiredTicketTokenDoesNotLogTheCashierOut();
    await testScanIntoAFocusedFieldIsLeftToThatField();
    await testScanningTheQrResolvesTheTokenAndOpensTheOrder();
    await testExpiredQrTokenStillFindsTheOrderFromItsClaims();
    await testUnreadableQrShowsAnErrorAndSearchesNothing();
    await testScanningAPlainReferenceWithOneMatchOpensIt();
    await testSeveralMatchesShowTheListWithoutOpeningAny();
    await testEnterInTheSearchBoxAcceptsAPastedQrPayload();
    await testCreditNotePdfOpensWhenNotPrinted();
    await testPendingRefundBlocksNewOnesAndCanBeRetried();
    await testAFreeItemCanBeRefundedAndNeverOffersRestock();
    await testRequestCarriesOnlyIndexesQuantitiesRestockReasonAndConfirmation();
    await testOtherReasonNeedsTextAndQuantityIsCappedAtRefundable();
    await testServerErrorsAreShownInSpanishWithDetail();
    await testABlockedTillShowsTheServerMessageAsIs();
    await testOnlineOrderRefundPaysNothingAndLeavesTheWebRefundPending();
    await testTpvSaleIsNotMarkedOnline();
    await testUndeliveredOrTpvMadeOnlineOrdersAreBlocked();
    await testOnlineExchangeOwedToTheCustomerIsAPendingWebRefund();
    await testOnlineExchangeWithBalanceForTheShopIsCollectedNormally();
    await testTemplateShowsTheOnlineBadgeDeliveryAndWebRefundSummary();
    console.log('refundScreen tests passed');
})().catch((err) => { console.error(err); process.exit(1); });
