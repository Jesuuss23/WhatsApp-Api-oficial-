/** Formatos compartidos (Perú: soles, es-PE). */
const rtf = new Intl.RelativeTimeFormat('es', { numeric: 'auto' });

export function money(value, decimals = 2) {
    const n = Number(value || 0);
    return 'S/ ' + n.toLocaleString('es-PE', { minimumFractionDigits: decimals, maximumFractionDigits: decimals });
}

export function number(value) {
    return Number(value || 0).toLocaleString('es-PE');
}

/** "hace 5 min", "ayer"… */
export function relative(iso) {
    if (!iso) return '';
    const diff = (new Date(iso).getTime() - Date.now()) / 1000;
    const abs = Math.abs(diff);
    if (abs < 45) return 'ahora';
    if (abs < 3600) return rtf.format(Math.round(diff / 60), 'minute');
    if (abs < 86400) return rtf.format(Math.round(diff / 3600), 'hour');
    if (abs < 86400 * 7) return rtf.format(Math.round(diff / 86400), 'day');
    return dateShort(iso);
}

/** Hora si es hoy, "Ayer", día de la semana o fecha corta (lista de chats). */
export function chatTime(iso) {
    if (!iso) return '';
    const d = new Date(iso);
    const today = new Date();
    const startOf = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
    const days = Math.round((startOf(today) - startOf(d)) / 86400000);
    if (days === 0) return d.toLocaleTimeString('es-PE', { hour: '2-digit', minute: '2-digit' });
    if (days === 1) return 'Ayer';
    if (days < 7) return d.toLocaleDateString('es-PE', { weekday: 'short' });
    return d.toLocaleDateString('es-PE', { day: '2-digit', month: '2-digit', year: '2-digit' });
}

export function dateShort(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleDateString('es-PE', { day: 'numeric', month: 'short', year: 'numeric' });
}

export function dateTime(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString('es-PE', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

/** Etiqueta del separador de fecha del chat (fecha Y-m-d). */
export function dayLabel(date) {
    if (!date) return '';
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const d = new Date(date + 'T00:00:00');
    const diff = Math.round((today - d) / 86400000);
    if (diff === 0) return 'Hoy';
    if (diff === 1) return 'Ayer';
    if (diff < 7) return d.toLocaleDateString('es-PE', { weekday: 'long' });
    return d.toLocaleDateString('es-PE', { day: 'numeric', month: 'long', year: 'numeric' });
}

export function fileSize(bytes) {
    if (!bytes) return '';
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(1024));
    return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + sizes[i];
}

/** Estados de pedido → texto y tono del sistema de diseño. */
export const orderStatus = {
    pendiente_pago: { label: 'Pendiente de pago', tone: 'warning' },
    pago_revision: { label: 'Pago por validar', tone: 'info' },
    aprobado_delivery: { label: 'Listo para delivery', tone: 'accent' },
    en_ruta: { label: 'En ruta', tone: 'primary' },
    entregado: { label: 'Entregado', tone: 'success' },
    cancelado: { label: 'Cancelado', tone: 'neutral' },
    rechazado: { label: 'Rechazado', tone: 'danger' },
};

export function statusOf(status) {
    return orderStatus[status] ?? { label: status, tone: 'neutral' };
}
