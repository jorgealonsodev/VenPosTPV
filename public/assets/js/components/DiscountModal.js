/**
 * DiscountModal — percentage or amount discount input, for the whole ticket or,
 * with a `line`, for that line only (0 removes the line's discount).
 */
const DiscountModal = {
    props: { line: { type: Object, default: null } },
    emits: ['apply', 'close'],
    setup(props, { emit }) {
        const type = Vue.ref((props.line && props.line.discount_type) || 'pct');
        const val = Vue.ref((props.line && props.line.discount_value) || '');

        function apply() {
            if (val.value || props.line) {
                emit('apply', type.value, parseFloat(val.value) || 0);
            }
        }

        return { type, val, apply };
    },
    template: `
        <div class="modal-backdrop" style="backdrop-filter:blur(3px); -webkit-backdrop-filter:blur(3px);">
            <div class="tpv-fit-card" style="background:var(--surface); border:1px solid var(--border); border-radius:20px; padding:32px; width:320px; display:flex; flex-direction:column; gap:20px;" @click.stop>
                <div>
                    <div style="font-size:16px; font-weight:600;">{{ line ? 'Descuento del producto' : 'Descuento global' }}</div>
                    <div v-if="line" style="font-size:13px; color:var(--text2); margin-top:4px;">{{ line.name }}</div>
                    <div v-if="line && type === 'amt' && line.qty > 1" style="font-size:12px; color:var(--text3); margin-top:4px;">Importe total para las {{ line.qty }} unidades</div>
                </div>
                <div style="display:flex; gap:8px;">
                    <button v-for="t in [{id:'pct',label:'Porcentaje %'},{id:'amt',label:'Importe €'}]" :key="t.id"
                        @click="type = t.id"
                        style="flex:1; padding:9px; border-radius:8px; border:1px solid; cursor:pointer; font-family:inherit; font-size:13px; transition:all .1s;"
                        :style="{ borderColor: type===t.id ? 'var(--amber)' : 'var(--border)', background: type===t.id ? 'var(--amber-bg)' : 'transparent', color: type===t.id ? 'var(--amber)' : 'var(--text2)' }">
                        {{ t.label }}
                    </button>
                </div>
                <input v-model="val" autofocus type="number" :placeholder="type==='pct'?'10':'5.00'"
                    style="background:var(--surface2); border:1px solid var(--border2); border-radius:10px; padding:13px 16px; color:var(--text); font-family:'IBM Plex Mono'; font-size:22px; outline:none;" />
                <button v-if="line && line.discount > 0" @click="$emit('apply', type, 0)"
                    style="padding:10px; border-radius:10px; border:1px solid var(--border); background:transparent; color:var(--red); cursor:pointer; font-family:inherit; font-size:13px;">
                    Quitar descuento
                </button>
                <div style="display:flex; gap:8px;">
                    <button @click="$emit('close')"
                        style="flex:1; padding:12px; border-radius:10px; border:1px solid var(--border); background:transparent; color:var(--text2); cursor:pointer; font-family:inherit; font-size:14px;">
                        Cancelar
                    </button>
                    <button @click="apply"
                        style="flex:2; padding:12px; border-radius:10px; border:none; background:var(--amber); color:#000; cursor:pointer; font-family:inherit; font-size:14px; font-weight:700;">
                        Aplicar descuento
                    </button>
                </div>
            </div>
        </div>
    `
};
