import {
    Webhook, ContactRound, NotebookText, ClipboardCheck, ListChecks,
    ArrowLeftRight, Bell, BellRing, Bot, BookOpen, Boxes, Brain, ClipboardList, CloudDownload, CreditCard, FileClock, FolderOpen, Gauge, LayoutDashboard,
    LineChart, Megaphone, MessageCircle, QrCode, MessageCircleHeart, MessageSquareHeart, Server, HardDrive, MessagesSquare, Download, Receipt, ScrollText, Settings2, ShieldCheck, Smartphone,
    CalendarClock, CalendarDays, Phone, PhoneCall, ChartNoAxesColumn, Settings, Tags, Target, Truck, Users, UsersRound, Wallet, Workflow, Zap,
} from 'lucide-vue-next';

/**
 * Menú del panel, agrupado por función. Cada entrada se muestra solo si el
 * usuario tiene el permiso (`can`). `match` es el patrón de ruta (Ziggy) que la
 * marca como activa. `hub`: el grupo se muestra como una sola entrada que abre
 * esa página (Configuración); sus opciones siguen apareciendo en la búsqueda.
 */
export const sections = [
    {
        key: 'inicio',
        label: null,
        items: [
            { label: 'Inicio', route: 'dashboard', match: 'dashboard', icon: LayoutDashboard },
        ],
    },
    {
        key: 'atencion',
        label: 'Atención',
        items: [
            { label: 'Chats', route: 'chat.index', match: 'chat.*', icon: MessageCircle, can: 'chat', badge: 'unreadChats' },
            { label: 'Llamadas', route: 'calls.index', match: 'calls.*', icon: PhoneCall, can: 'calls' },
            { label: 'Equipo', route: 'internal-chat.index', match: 'internal-chat.*', icon: MessagesSquare },
            { label: 'Mis compromisos', route: 'commitments.mine', match: 'commitments.*', icon: ListChecks, can: 'chat' },
            { label: 'Turnos de chats', route: 'chat-routing.index', match: 'chat-routing.*', icon: CalendarClock, can: 'chat.routing' },
            { label: 'Respuestas rápidas', route: 'admin.quick-replies.index', match: 'admin.quick-replies.*', icon: Zap, can: 'quick-replies.manage' },
            { label: 'Etiquetas', route: 'tags.index', match: 'tags.*', icon: Tags, can: 'tags.manage' },
            { label: 'Reglas de etiquetas', route: 'admin.tag-rules.index', match: 'admin.tag-rules.*', icon: Target, can: 'tags.manage' },
            { label: 'Alertas', route: 'ai-alerts.index', match: 'ai-alerts.*', icon: BellRing, can: 'alerts' },
        ],
    },
    {
        key: 'ventas',
        label: 'Ventas',
        items: [
            { label: 'Pedidos', route: 'orders.index', match: 'orders.*', icon: ClipboardList, can: 'orders' },
            { label: 'Pagos', route: 'payments.index', match: 'payments.*', icon: Receipt, can: 'payments' },
            { label: 'Productos', route: 'admin.products.index', match: 'admin.products.*', icon: Boxes, can: 'products.manage' },
            { label: 'Catálogo externo', route: 'catalog.index', match: 'catalog.*', icon: CloudDownload, can: 'catalog.manage' },
            { label: 'Sistema de pedidos', route: 'order-sync.edit', match: 'order-sync.*', icon: ArrowLeftRight, can: 'catalog.manage' },
            { label: 'Campañas', route: 'campaigns.index', match: 'campaigns.*', icon: Megaphone, can: 'campaigns.manage' },
        ],
    },
    {
        key: 'delivery',
        label: 'Delivery',
        items: [
            { label: 'Mis repartos', route: 'delivery.index', match: 'delivery.index', icon: Truck, can: 'delivery' },
            { label: 'Despacho diario', route: 'delivery.dispatch', match: 'delivery.dispatch*', icon: CalendarClock, can: 'delivery.settle' },
            { label: 'Horarios de delivery', route: 'delivery.schedules', match: 'delivery.schedules', icon: CalendarDays, can: 'delivery.settle' },
            { label: 'Caja del reparto', route: 'delivery.settlement', match: 'delivery.settlement', icon: Wallet, can: 'delivery.settle' },
            { label: 'Métricas de delivery', route: 'delivery.metrics', match: 'delivery.metrics', icon: ChartNoAxesColumn, can: 'delivery.settle' },
        ],
    },
    {
        key: 'ia',
        label: 'IA y automatización',
        items: [
            { label: 'Motor de IA', route: 'ai-settings.index', match: 'ai-settings.*', icon: Bot, can: 'ai.manage' },
            { label: 'Prompt y simulador', route: 'ai-prompt.edit', match: 'ai-prompt.*', icon: Brain, can: 'ai.manage' },
            { label: 'Recursos de la IA', route: 'ia-sections.index', match: 'ia-sections.*', icon: BookOpen, can: 'ai.manage' },
            { label: 'Registro de la IA', route: 'ai-turns.index', match: 'ai-turns.*', icon: ScrollText, can: 'ai.manage' },
            { label: 'Flujos', route: 'flows.index', match: 'flows.*', icon: Workflow, can: 'automations.manage' },
            { label: 'Avisos automáticos', route: 'customer-messages.edit', match: 'customer-messages.*', icon: MessageSquareHeart, can: 'campaigns.manage' },
        ],
    },
    {
        key: 'reportes',
        label: 'Reportes',
        items: [
            { label: 'Reportes', route: 'reports.index', match: 'reports.index', icon: LineChart, can: 'reports' },
            { label: 'Sesiones de auditoría', route: 'audits.index', match: 'audits.*', icon: ClipboardList, can: 'audit' },
            { label: 'Auditoría', route: 'audit.index', match: 'audit.*', icon: ClipboardCheck, can: 'audit' },
            { label: 'Resúmenes diarios', route: 'reports.summaries.index', match: 'reports.summaries.*', icon: NotebookText, can: 'audit' },
            { label: 'Rendimiento de la IA', route: 'reports.ai', match: 'reports.ai', icon: Gauge, can: 'reports' },
            { label: 'Exportar datos', route: 'admin.exports.index', match: 'admin.exports.*', icon: Download, can: 'contacts.export' },
            { label: 'Archivos', route: 'files.index', match: 'files.*', icon: FolderOpen, can: 'files' },
        ],
    },
    {
        key: 'configuracion',
        label: 'Configuración',
        hub: { label: 'Configuración', route: 'settings.index', match: 'settings.index', icon: Settings },
        items: [
            { label: 'Conexión WhatsApp', route: 'settings.whatsapp.edit', match: 'settings.whatsapp.*', icon: Smartphone, can: 'whatsapp.manage', hint: 'Línea oficial (API de Meta), plantillas y webhook' },
            { label: 'WhatsApp personal (QR)', route: 'personal-whatsapp.index', match: 'personal-whatsapp.*', icon: QrCode, can: 'personal_whatsapp', hint: 'Números conectados con Evolution' },
            { label: 'Grupos de WhatsApp', route: 'groups.index', match: 'groups.*', icon: UsersRound, can: 'whatsapp.manage', hint: 'Grupos para avisos internos' },
            { label: 'Facebook e Instagram', route: 'settings.meta.edit', match: 'settings.meta.*', icon: MessageCircleHeart, can: 'whatsapp.manage', hint: 'Mensajes de Messenger e Instagram' },
            { label: 'Usuarios', route: 'admin.users.index', match: 'admin.users.*', icon: Users, can: 'users.manage', hint: 'Cuentas, roles y permisos' },
            { label: 'Reglas de alertas', route: 'settings.alerts.edit', match: 'settings.alerts.*', icon: Settings2, can: 'alerts.manage', hint: 'Quién recibe cada aviso y por qué canal' },
            { label: 'Pasarela Culqi', route: 'settings.culqi.edit', match: 'settings.culqi.*', icon: CreditCard, can: 'payments.manage', hint: 'Cobros con tarjeta y enlaces de pago' },
            { label: 'Telefonía', route: 'settings.telephony.edit', match: 'settings.telephony.*', icon: Phone, can: 'telephony.manage', hint: 'Llamadas con tu cuenta de Twilio o Telnyx' },
            { label: 'Google Contacts', route: 'settings.google-contacts.edit', match: 'settings.google-contacts.*', icon: ContactRound, can: 'google_contacts.manage', hint: 'Guarda los contactos de WhatsApp en Google' },
            { label: 'API e integraciones', route: 'settings.api.index', match: 'settings.api.*', icon: Webhook, can: 'api.manage', hint: 'Tokens de la API y webhooks' },
            { label: 'Almacenamiento', route: 'settings.storage.index', match: 'settings.storage.*', icon: HardDrive, can: 'storage.manage', hint: 'Dónde se guardan fotos y archivos' },
            { label: 'Sistema', route: 'system.index', match: 'system.*', icon: Server, can: 'system.manage', hint: 'Estado del servidor, colas y copias' },
        ],
    },
];

/** Barra inferior en el celular: lo más usado por asesores y repartidores. */
export const mobileTabs = [
    { label: 'Inicio', route: 'dashboard', match: 'dashboard', icon: LayoutDashboard },
    { label: 'Chats', route: 'chat.index', match: 'chat.*', icon: MessageCircle, can: 'chat', badge: 'unreadChats' },
    { label: 'Delivery', route: 'delivery.index', match: 'delivery.*', icon: Truck, can: 'delivery' },
    { label: 'Pedidos', route: 'orders.index', match: 'orders.*', icon: ClipboardList, can: 'orders' },
    { label: 'Alertas', route: 'notifications.index', match: 'notifications.*', icon: Bell },
];

export const extraIcons = { ShieldCheck, FileClock };

export function visibleSections(can) {
    return sections
        .map((s) => ({ ...s, items: s.items.filter((i) => !i.can || can(i.can)) }))
        .filter((s) => s.items.length);
}
