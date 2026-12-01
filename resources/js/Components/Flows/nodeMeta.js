import { BellRing, Bot, Clock, CreditCard, FileText, GitBranch, Globe, Hourglass, Image, ListChecks, MessageSquare, RefreshCw, Split, SquareMousePointer, Tag, UserCheck, Variable, Zap } from 'lucide-vue-next';

// Descripción de cada tipo de nodo para el editor (icono, color, salidas, valores iniciales).
// Las salidas deben coincidir con App\Services\Flows\NodeCatalog::outputs().

export const META = {
    trigger: { icon: Zap, color: 'bg-accent-soft text-accent', ring: 'border-accent/40' },
    send_text: { icon: MessageSquare, color: 'bg-primary-soft text-primary', ring: 'border-primary/30' },
    send_template: { icon: FileText, color: 'bg-primary-soft text-primary', ring: 'border-primary/30' },
    send_media: { icon: Image, color: 'bg-primary-soft text-primary', ring: 'border-primary/30' },
    send_buttons: { icon: SquareMousePointer, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    send_list: { icon: ListChecks, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    ai_reply: { icon: Bot, color: 'bg-accent-soft text-accent', ring: 'border-accent/40' },
    wait: { icon: Hourglass, color: 'bg-warning-soft text-warning', ring: 'border-warning/40' },
    add_tag: { icon: Tag, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    remove_tag: { icon: Tag, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    assign_agent: { icon: UserCheck, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    set_status: { icon: RefreshCw, color: 'bg-info-soft text-info', ring: 'border-info/30' },
    create_alert: { icon: BellRing, color: 'bg-danger-soft text-danger', ring: 'border-danger/30' },
    payment_link: { icon: CreditCard, color: 'bg-danger-soft text-danger', ring: 'border-danger/30' },
    http_request: { icon: Globe, color: 'bg-subtle text-fg-muted', ring: 'border-line-strong' },
    condition: { icon: GitBranch, color: 'bg-warning-soft text-warning', ring: 'border-warning/40' },
    switch: { icon: Split, color: 'bg-warning-soft text-warning', ring: 'border-warning/40' },
    set_variable: { icon: Variable, color: 'bg-warning-soft text-warning', ring: 'border-warning/40' },
    business_hours: { icon: Clock, color: 'bg-warning-soft text-warning', ring: 'border-warning/40' },
};

export const OUTPUT_LABELS = {
    next: '',
    other: 'Otra respuesta',
    timeout: 'Sin respuesta',
    reply: 'Respondió',
    yes: 'Sí',
    no: 'No',
    default: 'Ninguna',
    open: 'Abierto',
    closed: 'Cerrado',
    error: 'Error',
};

export const uid = (prefix = 'n') => `${prefix}${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;

export function outputs(node) {
    const d = node.data || {};
    const ids = (items) => (items || []).map((i) => i.id).filter(Boolean);
    switch (node.type) {
        case 'send_buttons': return [...ids(d.buttons), 'other', 'timeout'];
        case 'send_list': return [...ids(d.rows), 'other', 'timeout'];
        case 'wait': return d.mode === 'reply' ? ['reply', 'timeout'] : ['next'];
        case 'condition': return ['yes', 'no'];
        case 'switch': return [...ids(d.cases), 'default'];
        case 'business_hours': return ['open', 'closed'];
        case 'http_request':
        case 'payment_link': return ['next', 'error'];
        default: return ['next'];
    }
}

export function outputLabel(node, key) {
    const d = node.data || {};
    const item = [...(d.buttons || []), ...(d.rows || [])].find((i) => i.id === key);
    if (item) return item.title || 'Opción';
    const c = (d.cases || []).find((i) => i.id === key);
    if (c) return c.label || c.value || 'Ruta';
    return OUTPUT_LABELS[key] ?? key;
}

const weekdays = () => [1, 2, 3, 4, 5, 6, 7].map((day) => ({ day, enabled: day <= 6, from: '09:00', to: day === 6 ? '13:00' : '18:00' }));

export function defaults(type) {
    switch (type) {
        case 'send_text': return { text: '' };
        case 'send_template': return { name: '', language: 'es', params: [] };
        case 'send_media': return { media_type: 'image', path: '', caption: '' };
        case 'send_buttons': return { text: '', buttons: [{ id: uid('b'), title: 'Sí' }, { id: uid('b'), title: 'No' }], timeout_hours: 24 };
        case 'send_list': return { text: '', button: 'Ver opciones', section: 'Opciones', rows: [{ id: uid('r'), title: 'Opción 1', description: '' }], timeout_hours: 24 };
        case 'ai_reply': return { mode: 'generate', instruction: '' };
        case 'wait': return { mode: 'duration', amount: 1, unit: 'hours' };
        case 'add_tag':
        case 'remove_tag': return { tag_id: null };
        case 'assign_agent': return { mode: 'round_robin', roles: ['Asesor'], user_id: null, take_over: true };
        case 'set_status': return { target: 'conversation', value: 'humano' };
        case 'create_alert': return { title: '', body: '', severity: 'media' };
        case 'payment_link': return { text: '' };
        case 'http_request': return { method: 'POST', url: 'https://', headers: [], body: '', save_as: '' };
        case 'condition': return { match: 'all', rules: [{ field: 'mensaje', operator: 'contains', value: '' }] };
        case 'switch': return { field: 'mensaje', cases: [{ id: uid('c'), operator: 'contains', value: '', label: '' }] };
        case 'set_variable': return { name: '', value: '' };
        case 'business_hours': return { days: weekdays() };
        default: return {};
    }
}

const unitLabel = { minutes: 'min', hours: 'h', days: 'días' };
const cut = (s, n = 70) => (s && s.length > n ? s.slice(0, n) + '…' : s || '');

/** Resumen corto que se muestra dentro del nodo. */
export function summary(node, ctx) {
    const d = node.data || {};
    const tagName = (id) => ctx.tags.find((t) => t.id === Number(id))?.nombre || '—';
    switch (node.type) {
        case 'trigger': {
            const label = ctx.catalog.triggers[d.event] || 'Elige un disparador';
            if (d.event === 'keyword') return `${label}: ${(d.keywords || []).join(', ') || '—'}`;
            if (d.event === 'tag_added') return `${label}: ${(d.tag_ids || []).map(tagName).join(', ') || '—'}`;
            if (d.event === 'inactivity') return `${label}: ${d.hours || '?'} h`;
            if (d.event === 'order_status') return `${label}: ${(d.statuses || []).map((s) => ctx.catalog.orderStatuses[s]).join(', ') || '—'}`;
            if (d.event === 'scheduled') return `${label}: ${d.mode === 'once' ? (d.at || '').replace('T', ' ') : `${d.mode === 'weekly' ? 'semanal' : 'diario'} ${d.time || ''}`}`;
            return label;
        }
        case 'send_text': return cut(d.text) || 'Escribe el mensaje';
        case 'send_template': return d.name ? `Plantilla ${d.name}` : 'Elige la plantilla';
        case 'send_media': return d.filename || d.path || d.url || 'Sube el archivo';
        case 'send_buttons':
        case 'send_list': return cut(d.text, 50) || 'Escribe el mensaje';
        case 'ai_reply': return d.mode === 'agent' ? 'La IA toma la conversación' : cut(d.instruction) || 'Mensaje redactado por la IA';
        case 'wait': return d.mode === 'reply' ? `Hasta que responda (máx. ${d.amount} ${unitLabel[d.unit]})` : `${d.amount} ${unitLabel[d.unit]}`;
        case 'add_tag':
        case 'remove_tag': return tagName(d.tag_id);
        case 'assign_agent': return d.mode === 'user' ? (ctx.users.find((u) => u.id === Number(d.user_id))?.name || 'Elige el asesor') : `Reparto entre ${(d.roles || []).join(', ')}`;
        case 'set_status': return d.target === 'order' ? `Pedido → ${ctx.catalog.orderStatuses[d.value] || '—'}` : `Conversación → ${ctx.catalog.conversationStatuses[d.value] || '—'}`;
        case 'create_alert': return cut(d.title) || 'Escribe el título';
        case 'payment_link': return 'Envía el link del último pedido';
        case 'http_request': return `${d.method} ${cut(d.url, 40)}`;
        case 'condition': return `${(d.rules || []).length} regla(s) · ${d.match === 'any' ? 'alguna' : 'todas'}`;
        case 'switch': return `Según ${ctx.catalog.fields[d.field] || d.field}`;
        case 'set_variable': return d.name ? `${d.name} = ${cut(d.value, 30)}` : 'Nombre y valor';
        case 'business_hours': return 'Según el horario configurado';
        default: return '';
    }
}
