/**
 * SaleScreen — main 3-zone layout shell with header, catalog, ticket, and action bar.
 */
const SaleScreen = {
    // FreeItemModal.js is loaded before this file (templates/pos.html.twig); without it
    // the sale screen still works and «Artículo libre» stays hidden.
    components: typeof FreeItemModal !== 'undefined' ? { 'free-item-modal': FreeItemModal } : {},
    props: ['cashierName', 'storeName'],
    emits: ['cashClose', 'notify'],
    setup(props, { emit }) {
        const { session, toggleTheme, logout } = useSession;
        const { cart, add, remove, updateQty, clear, applyDiscount, applyLineDiscount, setCustomer } = useCart;
        const { catalog, setSearch, setCategory, loadMore, setOnlyInStock, setSearchInCategory } = useCatalog;
        const {
            state: parkedState,
            refresh: refreshParked,
            parkCart,
            restoreWithSwap,
            clearAll: clearAllParked,
        } = useParkedTickets;

        const showPayment = Vue.ref(false);
        const showDiscount = Vue.ref(false);
        // docs/prd/articulo-libre.md A1.1: «Artículo libre» only when the server says
        // this cashier may use it. Hidden until the first answer; a failed load is tried
        // again on its own, waiting longer each time, and keeps the last known answer.
        const showFreeItem = Vue.ref(false);
        const freeItemSettings = Vue.ref(null);
        const freeItemAllowed = Vue.computed(() => {
            const s = freeItemSettings.value;
            return !!(typeof FreeItemModal !== 'undefined' && s && s.enabled === true && s.allowed === true && Array.isArray(s.vat_rates) && s.vat_rates.length > 0);
        });
        const FREE_ITEM_RETRY_MS = [5000, 15000, 30000, 60000];
        let freeItemRetry = null;
        let freeItemFailures = 0;
        let freeItemRequest = 0;
        function stopFreeItemRetry() {
            clearTimeout(freeItemRetry);
            freeItemRetry = null;
            freeItemRequest += 1; // the answer of a request still on its way is ignored
        }
        function loadFreeItemSettings() {
            if (typeof ApiClient === 'undefined' || !ApiClient || typeof ApiClient.freeItemSettings !== 'function') {
                return Promise.resolve();
            }
            stopFreeItemRetry();
            const current = freeItemRequest;
            return ApiClient.freeItemSettings()
                .then((response) => {
                    if (!response || !response.data) throw new Error('No free item settings in the answer');
                    if (current !== freeItemRequest) return;
                    freeItemFailures = 0;
                    freeItemSettings.value = response.data;
                })
                .catch(() => {
                    if (current !== freeItemRequest) return;
                    const wait = FREE_ITEM_RETRY_MS[Math.min(freeItemFailures, FREE_ITEM_RETRY_MS.length - 1)];
                    freeItemFailures += 1;
                    freeItemRetry = setTimeout(loadFreeItemSettings, wait);
                });
        }
        if (typeof Vue.onUnmounted === 'function') {
            Vue.onUnmounted(stopFreeItemRetry);
        }
        const showCustomer = Vue.ref(false);
        const showCouponCreation = Vue.ref(false);
        // «Cupones»: the coupons created from the till and their state.
        const showCouponList = Vue.ref(false);
        const showCashClose = Vue.ref(false);
        const showRefund = Vue.ref(false);
        const showSettings = Vue.ref(false);
        /** Ajustes may have changed the free item: the button follows without a reload. */
        function closeSettings() {
            showSettings.value = false;
            loadFreeItemSettings();
        }
        const showLogoutConfirm = Vue.ref(false);
        const showSyncPanel = Vue.ref(false);
        const showTickets = Vue.ref(false);
        const showIncidents = Vue.ref(false);
        // PRD L2: the "Etiquetas" screen.
        const showLabels = Vue.ref(false);
        // docs/prd/informes-ventas.md I5: «Informes», administrators only.
        const showReports = Vue.ref(false);
        // Local stock of each added product/combination ("<product>:<combination>"), so
        // the ticket marks lines the TPV has no stock for (PRD V4: warn, never block).
        const stockByKey = Vue.reactive({});
        const stockNotice = Vue.ref('');
        const showParkModal = Vue.ref(false);
        const parkNote = Vue.ref('');
        const showVoidConfirm = Vue.ref(false);
        const notification = Vue.ref(null);
        const listView = Vue.ref(false);
        const lastAdded = Vue.ref(null);
        const ticketCount = Vue.ref(127);
        const lastCompletedOrder = Vue.ref(null);
        // The last sale shown with its delivery choice when «Reimprimir» finds no printer.
        const shareOrder = Vue.ref(null);

        const parkedCount = Vue.computed(() => (parkedState.tickets ? parkedState.tickets.length : 0));

        const timeStr = Vue.ref('');
        function updateTime() {
            const now = new Date();
            timeStr.value = now.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' });
        }
        updateTime();
        setInterval(updateTime, 30000);

        Vue.onMounted(() => {
            refreshParked();
            loadFreeItemSettings();
            // The cart is restored from localStorage with the prices captured when
            // each line was added; re-price them so a stale snapshot never reaches
            // the checkout, which validates against the current catalog.
            if (typeof useCart.reprice === 'function') {
                useCart.reprice().catch(() => {
                    // A failed re-price keeps the stored prices; the checkout still validates.
                });
            }
        });

        function notify(msg, color) {
            notification.value = { msg, color };
            setTimeout(() => { notification.value = null; }, 2000);
        }

        function addProduct(p) {
            if (p.stock !== undefined && p.stock !== null && p.stock <= 0) {
                notify('Sin stock en el TPV: se vende igualmente', 'var(--orange)');
            }
            const combinationId = p.selected_combination_id || 0;
            const combination = combinationId && Array.isArray(p.combinations)
                ? p.combinations.find((c) => c && c.id === combinationId)
                : null;
            const stock = combination && combination.stock !== undefined ? combination.stock : p.stock;
            if (stock !== undefined && stock !== null) {
                stockByKey[p.id + ':' + combinationId] = Number(stock);
            }
            const ok = add(p);
            if (ok) {
                lastAdded.value = p.id;
                setTimeout(() => { lastAdded.value = null; }, 400);
            }
        }

        /** PRD V4: the products of the sale the TPV had no stock for, named for the cashier. */
        function stockWarningText(warnings, lines) {
            if (!Array.isArray(warnings) || warnings.length === 0) return '';
            const names = warnings.map((w) => {
                const line = Array.isArray(lines) ? lines[w.line_index] : null;
                return line && line.name ? line.name : 'producto ' + String(w.product_id);
            });
            return 'Sin stock en el TPV: ' + names.join(', ') + ' — revisa el inventario';
        }

        function handlePaymentComplete(orderData) {
            showPayment.value = false;
            // Named before the cart is cleared: line_index points at its lines.
            stockNotice.value = stockWarningText(orderData && orderData.stock_warnings, cart.lines);
            clear();
            ticketCount.value++;
            lastCompletedOrder.value = orderData;
            const reference = orderData && orderData.reference ? orderData.reference : '#' + ticketCount.value;
            notify('Ticket ' + reference + ' completado', 'var(--green)');
        }

        async function handleReprint() {
            const order = lastCompletedOrder.value;
            // order_id: the local sale, printable before it reaches PrestaShop.
            const saleId = order && order.order_id ? order.order_id : null;
            const psOrderId = order && order.ps_order_id ? order.ps_order_id : null;
            if (!saleId && !psOrderId) {
                notify('No hay ticket para reimprimir', 'var(--red)');
                return;
            }
            try {
                const result = saleId ? await ApiClient.ticketReprintSale(saleId) : await ApiClient.ticketReprint(psOrderId);
                if (result && result.data && result.data.print_status === 'queued' && typeof usePrintJobs !== 'undefined') {
                    // Print agent: followed until sent; a problem stays on this screen (C1, C2).
                    usePrintJobs.trackResponse(result.data, { kind: 'reprint', saleId, orderId: psOrderId });
                    notify('Imprimiendo ticket…', 'var(--blue)');
                } else if (result && result.data && result.data.printed) {
                    notify('Ticket reimpreso', 'var(--green)');
                } else if (result && result.data && result.data.fallback === 'pdf') {
                    // No printer: open the sale with the choice (PDF, email, WhatsApp).
                    shareOrder.value = order;
                    notify('No hay impresora: elige cómo entregar el ticket', 'var(--blue)');
                } else {
                    notify('Reimpresion completada', 'var(--green)');
                }
            } catch (err) {
                notify('Error al reimprimir: ' + (err.message || 'Error'), 'var(--red)');
            }
        }

        // «Ticket regalo»: the same sale without prices, on the till's printer or as PDF.
        async function handleGiftTicket() {
            const order = lastCompletedOrder.value || {};
            const saleId = order.order_id || null;
            const psOrderId = order.ps_order_id || null;
            if (!saleId && !psOrderId) return;
            try {
                const result = await ApiClient.ticketGift(saleId, psOrderId);
                const data = (result && result.data) || {};
                if (data.fallback === 'pdf') {
                    ApiClient.ticketGiftPdf(saleId, psOrderId);
                    notify('No hay impresora: se abre el PDF del ticket regalo', 'var(--blue)');
                } else if (data.print_status === 'queued') {
                    notify('Imprimiendo ticket regalo…', 'var(--blue)');
                } else {
                    notify('Ticket regalo impreso', 'var(--green)');
                }
            } catch (err) {
                notify('Error al imprimir el ticket regalo: ' + (err.message || 'Error'), 'var(--red)');
            }
        }

        function handlePark() {
            if (!cart.lines.length) return;
            parkNote.value = '';
            showParkModal.value = true;
        }

        async function confirmParkTicket() {
            if (!cart.lines.length) {
                showParkModal.value = false;
                return;
            }
            const noteText = parkNote.value.trim();
            showParkModal.value = false;
            await parkCart(cart, noteText, props.cashierName || 'Cajero');
            clear();
            notify(noteText ? ('Ticket aparcado: ' + noteText) : 'Ticket aparcado', 'var(--amber)');
        }

        function handleVoid() {
            if (!cart.lines.length) return;
            showVoidConfirm.value = true;
        }

        function confirmVoid() {
            showVoidConfirm.value = false;
            if (!cart.lines.length) return;
            clear();
            notify('Ticket anulado', 'var(--red)');
        }

        function cancelVoid() {
            showVoidConfirm.value = false;
        }

        function handleDiscount(type, value) {
            applyDiscount(type, value);
            showDiscount.value = false;
            notify('Descuento aplicado', 'var(--amber)');
        }

        const discountLineId = Vue.ref(null);
        const discountLine = Vue.computed(() => cart.lines.find((l) => l.id === discountLineId.value) || null);

        function handleLineDiscount(type, value) {
            applyLineDiscount(discountLineId.value, type, value);
            discountLineId.value = null;
            notify(value > 0 ? 'Descuento aplicado al producto' : 'Descuento del producto quitado', 'var(--amber)');
        }

        function handleCustomer(c) {
            setCustomer(c);
            showCustomer.value = false;
            notify('Cliente: ' + c.name, 'var(--blue)');
        }

        async function handleCashClose() {
            await Promise.all([refreshParked(), useSession.refreshCashTotals(), useSession.refreshOutbox()]);
            showCashClose.value = true;
        }

        function handleCashCloseBack() {
            showCashClose.value = false;
        }

        function handleCashCloseDone(countedCash) {
            showCashClose.value = false;
            emit('cashClose', countedCash);
        }

        async function handleDiscardParkedOnClose() {
            await clearAllParked();
            notify('Tickets aparcados descartados', 'var(--amber)');
        }

        function handleRefund() {
            showRefund.value = true;
        }

        function toggleTickets() {
            showTickets.value = !showTickets.value;
            if (showTickets.value) {
                refreshParked();
            }
        }

        async function handleRestoreTicket(ticket) {
            const result = await restoreWithSwap(ticket, useCart, props.cashierName || 'Cajero');
            showTickets.value = false;
            if (result.swapped) {
                notify('Ticket restaurado (el anterior quedó aparcado)', 'var(--green)');
            } else {
                notify('Ticket restaurado', 'var(--green)');
            }
        }

        function refreshOutbox() {
            useSession.refreshOutbox();
        }

        function openIncidents() {
            showSyncPanel.value = false;
            showIncidents.value = true;
        }

        function handleRefundBack() {
            showRefund.value = false;
        }

        function handleRefundNotify(msg, color) {
            notification.value = { msg, color };
            setTimeout(() => { notification.value = null; }, 2000);
        }

        function handleLogout() {
            if (cart.lines.length > 0) {
                showLogoutConfirm.value = true;
            } else {
                logout();
            }
        }

        function handleLogoutConfirmed() {
            showLogoutConfirm.value = false;
            logout();
        }

        const syncingNow = Vue.ref(false);

        /** Manual sync: uploads pending sales/refunds now, brings new products and refreshes the stock. */
        async function handleSyncNow() {
            if (syncingNow.value) return;
            syncingNow.value = true;
            try {
                const response = await ApiClient.syncNow(true);
                const data = (response && response.data) || {};
                // The new products are reported even when the stock refresh failed.
                const notice = ApiClient.syncNowNotice(data);
                notify(notice.text, notice.warning ? 'var(--orange)' : 'var(--primary)');
                useSession.refreshOutbox();
                setTimeout(async () => {
                    try {
                        const response = await ApiClient.syncStatus();
                        if (response && response.state) {
                            session.syncState = response.state;
                            session.syncData = response;
                        }
                    } catch (e) {
                        session.syncState = 'offline';
                    }
                }, 3000);
            } catch (err) {
                notify('Error al sincronizar: ' + (err.message || 'Error'), 'var(--red)');
            } finally {
                syncingNow.value = false;
            }
        }

        // docs/prd/agente-impresion.md C4: permanent notice while the till's agent is offline.
        const printAgentNotice = Vue.computed(() => (typeof useSession.printAgentNotice === 'function' ? useSession.printAgentNotice() : ''));
        const hasPrintNotice = typeof usePrintJobs !== 'undefined';

        const hasOpenSession = Vue.computed(() => {
            // session is a reactive object (not a ref): read its sessionId directly.
            return !!(session && session.sessionId);
        });

        // Below the width where the header row fits, its actions open from a menu.
        const showHeaderMenu = Vue.ref(false);
        // On a phone the catalog and the ticket are shown one at a time.
        const mobilePane = Vue.ref('catalog');
        const cartUnits = Vue.computed(() => cart.lines.reduce((sum, line) => sum + (parseInt(line.qty, 10) || 1), 0));
        const eur = (n) => (Number(n) || 0).toFixed(2).replace('.', ',') + ' €';
        // The ticket list and a finished order live in the ticket pane; an emptied ticket goes back to the catalog.
        Vue.watch(() => [showTickets.value, !!shareOrder.value, cart.lines.length], ([tickets, order, lines]) => {
            if (tickets || order) mobilePane.value = 'ticket';
            else if (lines === 0) mobilePane.value = 'catalog';
        });

        return {
            brandBase: (window.TPV_BASE || '') + '/assets/img/brand',
            showHeaderMenu, mobilePane, cartUnits, eur,
            session, cart, catalog,
            showPayment, showDiscount, showCustomer, showCouponCreation, showCouponList, showCashClose, showRefund, showSettings, closeSettings,
            showLogoutConfirm, showSyncPanel, showTickets, showParkModal, parkNote, showVoidConfirm,
            showIncidents, openIncidents, refreshOutbox, stockByKey, stockNotice, showLabels, showReports,
            parkedCount,
            notification, listView, lastAdded, ticketCount, timeStr, lastCompletedOrder,
            hasOpenSession, printAgentNotice, hasPrintNotice,
            toggleTheme,
            setSearch, setCategory, loadMore, setOnlyInStock, setSearchInCategory,
            discountLineId, discountLine, handleLineDiscount,
            addProduct, remove, updateQty,
            shareOrder, handlePaymentComplete, handlePark, confirmParkTicket, handleVoid, confirmVoid, cancelVoid, handleReprint, handleGiftTicket,
            handleDiscount, handleCustomer,
            showFreeItem, freeItemSettings, freeItemAllowed,
            handleCashClose, handleCashCloseDone, handleCashCloseBack, handleDiscardParkedOnClose,
            handleRefund, handleRefundBack, handleRefundNotify,
            handleLogout, handleLogoutConfirmed,
            handleSyncNow, syncingNow,
            toggleTickets, handleRestoreTicket,
        };
    },
    template: `
        <div v-if="showCashClose">
            <cash-close-screen
                :session="{ openingCash: session.openingCash || 0, sales: (session.cashTotals && session.cashTotals.sales) || 0, salesCard: (session.cashTotals && session.cashTotals.salesCard) || 0, refunds: (session.cashTotals && session.cashTotals.refunds) || 0, refundsCard: (session.cashTotals && session.cashTotals.refundsCard) || 0, salesTransfer: (session.cashTotals && session.cashTotals.salesTransfer) || 0, salesTransferPending: (session.cashTotals && session.cashTotals.salesTransferPending) || 0, refundsTransfer: (session.cashTotals && session.cashTotals.refundsTransfer) || 0, net: (session.cashTotals && session.cashTotals.net) || 0, expected: (session.cashTotals && session.cashTotals.expected) || null }"
                :parked-count="parkedCount"
                :outbox="session.outbox"
                @back="handleCashCloseBack"
                @close="handleCashCloseDone"
                @discard-parked="handleDiscardParkedOnClose"
            />
        </div>
        <div v-else-if="showIncidents && session.role === 'admin'" style="width:100%; height:100%;">
            <incidents-screen @back="showIncidents = false" @changed="refreshOutbox" />
        </div>
        <div v-else-if="showReports && session.role === 'admin'" style="width:100%; height:100%;">
            <reports-screen @back="showReports = false" />
        </div>
        <div v-else-if="showLabels" style="width:100%; height:100%;">
            <labels-screen @back="showLabels = false" @notify="handleRefundNotify" />
        </div>
        <div v-else-if="showRefund" style="width:100%; height:100%;">
            <refund-screen :cashier-name="cashierName" :free-item-settings="freeItemAllowed ? freeItemSettings : null" @back="handleRefundBack" @notify="handleRefundNotify" />
        </div>
        <div v-else style="width:100%; height:100%; display:flex; flex-direction:column; overflow:hidden; background:var(--bg);">
            <!-- Header -->
            <header class="pos-header">
                <!-- Without a shop name of its own the header shows the VenPosTPV logo. -->
                <div v-if="!storeName || storeName === 'VenPosTPV'" style="line-height:0; flex-shrink:0;"><img class="brand-logo--dark" :src="brandBase + '/venpostpv-logo-dark.svg'" alt="VenPosTPV" style="height:28px; width:auto;"><img class="brand-logo--light" :src="brandBase + '/venpostpv-logo.svg'" alt="VenPosTPV" style="height:28px; width:auto;"></div>
                <template v-else>
                    <img :src="brandBase + '/venpostpv-mark.svg'" alt="" style="width:30px; height:30px; flex-shrink:0;">
                    <div class="pos-header-store">{{ storeName }}</div>
                </template>
                <div class="pos-header-meta" style="width:1px; height:22px; background:var(--border);"></div>
                <div class="pos-header-cashier" style="display:flex; align-items:center; gap:7px; color:var(--text2); font-size:13px; white-space:nowrap;">
                    <icon name="user" :size="14" /> {{ (cashierName || 'Cajero').split(' ')[0] }}
                </div>
                <div class="pos-header-meta" style="display:flex; align-items:center; gap:6px; color:var(--text3); font-size:12px; white-space:nowrap;">
                    <icon name="receipt" :size="13" />
                    <span>Ticket #{{ ticketCount + 1 }}</span>
                </div>
                <div class="pos-header-meta" style="display:flex; align-items:center; gap:6px; color:var(--text3); font-size:13px; font-family:'IBM Plex Mono';">
                    {{ timeStr }}
                </div>
                <div v-if="showHeaderMenu" class="pos-header-menu-backdrop" @click="showHeaderMenu = false"></div>
                <div class="pos-header-right">
                    <sync-status-indicator
                        :state="session.syncState"
                        :data="session.syncData"
                        :outbox="session.outbox"
                        @click="showSyncPanel = true"
                    />
                    <button type="button" class="pos-header-menu-toggle" @click="showHeaderMenu = !showHeaderMenu"
                        :aria-expanded="showHeaderMenu ? 'true' : 'false'" aria-controls="pos-header-actions">
                        <icon name="list" :size="16" /> Menú
                        <span v-if="parkedCount > 0" class="pos-header-menu-badge">{{ parkedCount }}</span>
                    </button>
                    <div id="pos-header-actions" class="pos-header-actions" :class="{ 'is-open': showHeaderMenu }" @click="showHeaderMenu = false">
                    <button @click="handleSyncNow" :disabled="syncingNow" title="Sincronizar ahora con PrestaShop" aria-label="Sincronizar ahora"
                        :class="{ 'tpv-spin': syncingNow }"
                        style="min-height:44px; min-width:44px; background:transparent; border:1px solid var(--border); border-radius:8px; padding:4px 8px; color:var(--text2); cursor:pointer; display:flex; align-items:center; justify-content:center;">
                        <icon name="refresh" :size="16" /> <span class="pos-menu-label">Sincronizar</span>
                    </button>
                    <button @click="toggleTheme" style="min-height:44px; background:transparent; border:1px solid var(--border); border-radius:8px; padding:4px 8px; color:var(--text3); font-size:11px; cursor:pointer; font-family:inherit; display:flex; align-items:center; gap:4px;">
                        <icon :name="session.theme === 'dark' ? 'sun' : 'moon'" :size="13" /> <span class="pos-menu-label">{{ session.theme === 'dark' ? 'Tema claro' : 'Tema oscuro' }}</span>
                    </button>
                    <button v-if="session.role === 'admin' || session.role === 'cashier'" @click="showCouponCreation = true"
                        title="Crear cupón"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="coupon" :size="13" /> Crear cupón
                    </button>
                    <button v-if="session.role === 'admin' || session.role === 'cashier'" @click="showCouponList = true"
                        title="Ver los cupones creados y su estado"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="coupon" :size="13" /> Cupones
                    </button>
                    <button v-if="session.role === 'admin'" @click="showReports = true"
                        title="Informes de ventas"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="list" :size="13" /> Informes
                    </button>
                    <button v-if="session.role === 'admin'" @click="showSettings = true"
                        title="Ajustes: tienda, cajas, empleados y sincronización"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <span aria-hidden="true" style="font-size:15px; line-height:1;">⚙</span> Ajustes
                    </button>
                    <button @click="toggleTickets"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;"
                        :style="showTickets ? 'background:var(--surface2); border-color:var(--green); color:var(--green);' : ''">
                        <icon name="receipt" :size="13" /> Tickets
                        <span v-if="parkedCount > 0"
                            style="background:var(--amber); color:#000; font-weight:700; font-size:10px; padding:1px 6px; border-radius:999px; font-family:'IBM Plex Mono';">
                            {{ parkedCount }}
                        </span>
                    </button>
                    <button v-if="lastCompletedOrder" @click="handleReprint"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="receipt" :size="13" /> Reimprimir
                    </button>
                    <button v-if="lastCompletedOrder" @click="handleGiftTicket"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="receipt" :size="13" /> Ticket regalo
                    </button>
                    <button @click="showLabels = true" title="Imprimir etiquetas de precio"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="tag" :size="13" /> Etiquetas
                    </button>
                    <button @click="handleRefund" :disabled="!hasOpenSession"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;"
                        :style="!hasOpenSession ? 'opacity:0.5; cursor:not-allowed;' : ''">
                        <icon name="undo" :size="13" /> Devoluciones
                    </button>
                    <button @click="handleCashClose" style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="cashier" :size="13" /> Cerrar caja
                    </button>
                    <button @click="handleLogout" title="Cambiar usuario / Cerrar sesión"
                        style="min-height:44px; display:flex; align-items:center; gap:6px; padding:6px 12px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text3); cursor:pointer; font-family:inherit; font-size:12px;">
                        <icon name="logout" :size="13" /> Salir
                    </button>
                    </div>
                </div>
            </header>
            <label-pending-prompt :terminal-id="session.terminalId" @notify="handleRefundNotify" />

            <div v-if="printAgentNotice" class="tpv-banner tpv-banner-error print-agent-offline" role="alert">
                <icon name="print" :size="18" />
                <span class="print-notice-error">{{ printAgentNotice }}</span>
            </div>

            <!-- Main -->
            <div class="pos-main" :data-pane="mobilePane">
                <!-- Catalog -->
                <div class="layout-catalog">
                    <catalog-panel
                        :catalog="catalog"
                        :list-view="listView"
                        :can-edit="session.role === 'admin' || session.role === 'cashier'"
                        @set-search="setSearch"
                        @set-category="setCategory"
                        @load-more="loadMore"
                        @set-only-in-stock="setOnlyInStock"
                        @set-search-in-category="setSearchInCategory"
                        @add-product="addProduct"
                        @notify="handleRefundNotify"
                        @toggle-view="listView = !listView"
                        :last-added="lastAdded"
                    />
                </div>

                <!-- Ticket -->
                <div class="layout-ticket">
                    <button type="button" class="pos-pane-back" @click="mobilePane = 'catalog'">
                        <span aria-hidden="true">‹</span> Catálogo
                    </button>
                    <div v-if="shareOrder" style="flex:1; overflow:hidden;">
                        <order-detail-view :order="shareOrder" :start-with-choice="true" @back="shareOrder = null" @notify="notify" />
                    </div>
                    <ticket-list-panel v-else-if="showTickets"
                        :active-cart-count="cart.lines.length"
                        @back="showTickets = false"
                        @notify="notify"
                        @restore="handleRestoreTicket"
                    />
                    <ticket-panel v-else
                        :cart="cart"
                        :stock-by-key="stockByKey"
                        @remove="remove"
                        @update-qty="updateQty"
                        @show-payment="showPayment = true"
                        @show-discount="showDiscount = true"
                        @show-line-discount="discountLineId = $event"
                        :free-item-allowed="freeItemAllowed"
                        @show-free-item="showFreeItem = true"
                        @show-customer="showCustomer = true"
                        @park="handlePark"
                        @void="handleVoid"
                    />
                </div>
            </div>

            <!-- Phone: the catalog's bottom bar opens the ticket -->
            <button v-if="mobilePane === 'catalog'" type="button" class="pos-mobile-bar" @click="mobilePane = 'ticket'">
                <span class="pos-mobile-bar-count">{{ cartUnits }} {{ cartUnits === 1 ? 'artículo' : 'artículos' }}</span>
                <span class="pos-mobile-bar-total">{{ eur(cart.total) }}</span>
                <span class="pos-mobile-bar-open">Ver ticket <span aria-hidden="true">›</span></span>
            </button>

            <!-- Park Ticket Optional Note Modal -->
            <div v-if="showParkModal" style="position:fixed; inset:0; background:rgba(0,0,0,0.55); display:flex; align-items:center; justify-content:center; z-index:1000;">
                <div style="background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:24px 28px; max-width:400px; width:92%;">
                    <div style="font-size:17px; font-weight:700; color:var(--text); margin-bottom:6px;">Aparcar ticket</div>
                    <div style="color:var(--text3); font-size:13px; margin-bottom:14px;">
                        Añade una nota opcional para identificarlo rápido (ej. "Probador 2", "Señora abrigo gris").
                    </div>
                    <input
                        type="text"
                        maxlength="120"
                        v-model="parkNote"
                        @keyup.enter="confirmParkTicket"
                        placeholder="Nota opcional (pulsa Enter para aparcar)"
                        style="width:100%; padding:10px 12px; border-radius:8px; border:1px solid var(--border); background:var(--surface2); color:var(--text); font-family:inherit; font-size:13px; outline:none; margin-bottom:18px;"
                    />
                    <div style="display:flex; gap:10px; justify-content:flex-end;">
                        <button @click="showParkModal = false"
                            style="padding:8px 16px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:13px;">
                            Cancelar
                        </button>
                        <button @click="confirmParkTicket"
                            style="padding:8px 18px; border-radius:8px; border:none; background:var(--amber); color:#000; cursor:pointer; font-family:inherit; font-size:13px; font-weight:700;">
                            Aparcar ahora
                        </button>
                    </div>
                </div>
            </div>

            <!-- Void Ticket Confirmation -->
            <div v-if="showVoidConfirm" style="position:fixed; inset:0; background:rgba(0,0,0,0.55); display:flex; align-items:center; justify-content:center; z-index:1000;">
                <div style="background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:26px 30px; max-width:400px; width:92%; text-align:center;">
                    <div style="font-size:18px; font-weight:700; color:var(--text); margin-bottom:10px;">¿Anular el ticket?</div>
                    <div style="color:var(--text2); font-size:14px; margin-bottom:22px;">
                        Se eliminarán las {{ cart.lines.length }} línea{{ cart.lines.length !== 1 ? 's' : '' }} del ticket actual.
                        Si solo quieres dejarlo para después, usa <strong>Aparcar</strong>.
                    </div>
                    <div style="display:flex; gap:12px; justify-content:center;">
                        <button @click="cancelVoid"
                            style="padding:9px 22px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:14px;">
                            Cancelar
                        </button>
                        <button @click="confirmVoid"
                            style="padding:9px 22px; border-radius:8px; border:none; background:var(--danger); color:#fff; cursor:pointer; font-family:inherit; font-size:14px; font-weight:600;">
                            Anular ticket
                        </button>
                    </div>
                </div>
            </div>

            <!-- Payment Modal -->
            <payment-modal v-if="showPayment" :total="cart.total" @complete="handlePaymentComplete" @close="showPayment = false" />

            <!-- Discount Modal -->
            <discount-modal v-if="showDiscount" @apply="handleDiscount" @close="showDiscount = false" />
            <discount-modal v-if="discountLine" :line="discountLine" @apply="handleLineDiscount" @close="discountLineId = null" />

            <!-- Free item (docs/prd/articulo-libre.md A1) -->
            <free-item-modal v-if="showFreeItem && freeItemAllowed" :settings="freeItemSettings" @close="showFreeItem = false" />

            <!-- Customer Modal -->
            <customer-modal v-if="showCustomer" @select="handleCustomer" @close="showCustomer = false" />

            <!-- Coupon Creation Modal -->
            <coupon-creation-modal v-if="showCouponCreation" @close="showCouponCreation = false" />

            <!-- Coupon list («Cupones») -->
            <coupon-list-modal v-if="showCouponList" @close="showCouponList = false" />

            <!-- Toast -->
            <div v-if="notification" class="toast" :style="{ border: '1px solid ' + notification.color, color: notification.color }">
                {{ notification.msg }}
            </div>

            <!-- Sync Status Panel -->
            <sync-status-panel :data="session.syncData" :outbox="session.outbox" :is-admin="session.role === 'admin'" :open="showSyncPanel" @close="showSyncPanel = false" @sync-now="handleSyncNow" @show-incidents="openIncidents" />

            <!-- PRD V4: sold without local stock; a notice, nothing is blocked -->
            <div v-if="stockNotice" class="tpv-banner tpv-banner-warn" role="status"
                style="position:fixed; left:16px; bottom:16px; max-width:520px; z-index:950; box-shadow:0 8px 24px rgba(0,0,0,0.3);">
                <span style="flex:1; min-width:0; font-weight:600; color:var(--amber);">{{ stockNotice }}</span>
                <button class="tpv-btn" @click="stockNotice = ''">Entendido</button>
            </div>

            <!-- Settings Modal -->
            <settings-modal v-if="showSettings" @close="closeSettings" />

            <!-- Logout Confirmation -->
            <div v-if="showLogoutConfirm" style="position:fixed; inset:0; background:rgba(0,0,0,0.55); display:flex; align-items:center; justify-content:center; z-index:1000;">
                <div style="background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:28px 32px; max-width:380px; width:90%; text-align:center;">
                    <div style="font-size:18px; font-weight:700; color:var(--text); margin-bottom:10px;">¿Cerrar sesión?</div>
                    <div style="color:var(--text2); font-size:14px; margin-bottom:24px;">
                        Hay líneas en el ticket activo.<br>Al salir se perderán si no se aparcaron antes.
                    </div>
                    <div style="display:flex; gap:12px; justify-content:center;">
                        <button @click="showLogoutConfirm = false"
                            style="padding:8px 22px; border-radius:8px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:14px;">
                            Cancelar
                        </button>
                        <button @click="handleLogoutConfirmed"
                            style="padding:8px 22px; border-radius:8px; border:none; background:var(--danger); color:#fff; cursor:pointer; font-family:inherit; font-size:14px; font-weight:600;">
                            Salir igualmente
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <!-- docs/prd/agente-impresion.md C2, C3: print agent problems, also over the refund screen -->
        <print-status-notice v-if="hasPrintNotice" placement="sale" />
    `
};
