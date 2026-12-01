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
    return { lines, multi, lineName, lineLabel };
}

export const CHANNELS = { whatsapp: 'WhatsApp', messenger: 'Messenger', instagram: 'Instagram', group: 'Grupo de WhatsApp' };

/** «+51987…» en WhatsApp; el nombre del canal en Messenger e Instagram (no hay teléfono). */
export function contactHandle(conv) {
    const channel = conv?.channel ?? 'whatsapp';
    return channel === 'whatsapp' ? `+${conv?.whatsapp_id ?? ''}` : CHANNELS[channel];
}
