/**
 * MaintenanceNotice — the banner an administrator sees while maintenance mode is on
 * (tpv:maintenance, Ajustes → Acerca de). Only administrators get through then; anyone
 * else gets 503 `maintenance` and ApiClient sends them to the maintenance page.
 * ApiClient sets the state from every answer of /api/settings/maintenance (the read
 * this banner asks for when an administrator is signed in, and Ajustes' switch).
 */
const useMaintenance = (function () {
    const state = (typeof Vue !== 'undefined' && Vue.reactive) ? Vue.reactive({ enabled: false, since: null }) : { enabled: false, since: null };

    return {
        state,
        /** From an answer {enabled, since}. */
        set(data) {
            state.enabled = !!(data && data.enabled === true);
            state.since = state.enabled && data.since ? data.since : null;
        },
    };
})();

const MaintenanceNotice = {
    setup() {
        const enabled = Vue.computed(() => useMaintenance.state.enabled);
        const since = Vue.computed(() => {
            const value = useMaintenance.state.since ? new Date(useMaintenance.state.since) : null;
            return value && !isNaN(value.getTime()) ? value.toLocaleString('es-ES', { dateStyle: 'short', timeStyle: 'short' }) : '';
        });

        // Asked when an administrator is signed in: at mount, and again whenever one
        // signs in later (the in-app login screen keeps this component mounted).
        const session = typeof useSession !== 'undefined' && useSession ? useSession.session : null;
        if (session) {
            Vue.watch(() => !!(session.user && session.role === 'admin'), (isAdmin) => {
                if (isAdmin && typeof ApiClient !== 'undefined' && ApiClient.maintenanceStatus) {
                    ApiClient.maintenanceStatus().catch(() => {});
                }
            }, { immediate: true });
        }

        return { enabled, since };
    },
    template: `
        <div v-if="enabled" class="tpv-banner tpv-banner-warn" role="status" data-maintenance-notice
            style="margin:8px; flex-direction:column; align-items:flex-start; gap:4px;">
            <strong style="color:var(--amber); font-size:15px;">Modo mantenimiento activo: solo pueden entrar administradores.</strong>
            <span style="font-size:14px; color:var(--text);">Las cajas y los agentes de impresión están parados<template v-if="since"> desde el {{ since }}</template>. Desactívalo en Ajustes → Acerca de → «Modo mantenimiento».</span>
        </div>
    `
};
