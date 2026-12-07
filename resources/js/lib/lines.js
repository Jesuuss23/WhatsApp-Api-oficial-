import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Líneas de WhatsApp activas. Con una sola no se muestra nada; con varias, la
 * bandeja dice por cuál número va cada chat (sin línea guardada = la principal).
 */
export function useLines() {
    const page = usePage();
    const lines = computed(() => page.props.inbox?.lines ?? []);
    const multi = computed(() => lines.value.length > 1);
    const lineName = (id) => {
        const line = lines.value.find((l) => l.id === id) ?? lines.value.find((l) => l.is_default) ?? lines.value[0];
        return line?.name ?? '';
    };
    const lineLabel = (id) => {
        const line = lines.value.find((l) => l.id === id) ?? lines.value.find((l) => l.is_default) ?? lines.value[0];
        return line?.label ?? '';
    };
    // Números personales (Evolution) que atiende el usuario.
    const personal = computed(() => page.props.inbox?.personal ?? []);
    const personalName = (id) => personal.value.find((p) => p.id === id)?.name ?? 'Número personal';
    // Pestañas de líneas: solo si hay más de una entre oficiales y personales.
    const tabs = computed(() => [
        ...lines.value.map((l) => ({ key: `o${l.id}`, kind: 'official', id: l.id, name: l.name, label: l.label })),
        ...personal.value.map((p) => ({ key: `p${p.id}`, kind: 'personal', id: p.id, name: p.name, label: p.phone ? `${p.name} · +${p.phone}` : p.name, connected: p.connected })),
    ]);
    return { lines, multi, lineName, lineLabel, personal, personalName, tabs };
}

export const CHANNELS = { whatsapp: 'WhatsApp', messenger: 'Messenger', instagram: 'Instagram', group: 'Grupo de WhatsApp' };

/** «+51987…» en WhatsApp; el nombre del canal en Messenger e Instagram (no hay teléfono). */
export function contactHandle(conv) {
    const channel = conv?.channel ?? 'whatsapp';
    return channel === 'whatsapp' ? `+${conv?.whatsapp_id ?? ''}` : CHANNELS[channel];
}
