<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { CornerDownLeft, MessageCircle, Search } from 'lucide-vue-next';
import { visibleSections } from '@/Layouts/navigation';
import { useAbilities } from '@/composables/useAbilities';
import UiAvatar from '@/Components/ui/UiAvatar.vue';

/**
 * Búsqueda rápida (Ctrl+K): ir a cualquier pantalla o abrir el chat de un cliente.
 */
const { can } = useAbilities();
const open = ref(false);
const query = ref('');
const input = ref(null);
const active = ref(0);
const chats = ref([]);
let timer = null;

const pages = computed(() => {
    const q = normalize(query.value);
    return visibleSections(can)
        .flatMap((s) => s.items.map((i) => ({ ...i, section: s.label || 'Principal' })))
        .filter((i) => !q || normalize(i.label).includes(q))
        .slice(0, q ? 6 : 8);
});

const results = computed(() => [
    ...chats.value.map((c) => ({ kind: 'chat', key: 'c' + c.id, ...c })),
    ...pages.value.map((p) => ({ kind: 'page', key: 'p' + p.route, ...p })),
]);

function normalize(s) {
    return (s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
}

watch(query, (q) => {
    active.value = 0;
    clearTimeout(timer);
    if (!can('chat') || q.trim().length < 2) {
        chats.value = [];
        return;
    }
    timer = setTimeout(async () => {
        try {
            const { data } = await axios.get(route('chat.search'), { params: { q } });
            chats.value = data.slice(0, 6);
        } catch {
            chats.value = [];
        }
    }, 200);
});

function show() {
    open.value = true;
    query.value = '';
    chats.value = [];
    nextTick(() => input.value?.focus());
}

function go(item) {
    if (!item) return;
    open.value = false;
    router.visit(item.kind === 'chat' ? route('chat.show', item.id) : route(item.route));
}

function onKey(e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault();
        open.value ? (open.value = false) : show();
        return;
    }
    if (!open.value) return;
    if (e.key === 'Escape') open.value = false;
    else if (e.key === 'ArrowDown') {
        e.preventDefault();
        active.value = Math.min(active.value + 1, results.value.length - 1);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (e.key === 'Enter') {
        e.preventDefault();
        go(results.value[active.value]);
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
defineExpose({ show });
</script>

<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[80] flex items-start justify-center p-4 pt-[12vh]" role="dialog" aria-modal="true" aria-label="Búsqueda rápida">
            <div class="absolute inset-0 bg-overlay/50 backdrop-blur-[2px]" @click="open = false" />
            <div class="relative w-full max-w-xl overflow-hidden rounded-2xl border border-line bg-surface shadow-pop">
                <div class="flex items-center gap-3 border-b border-line px-4">
                    <Search class="h-4 w-4 text-fg-subtle" />
                    <input
                        ref="input"
                        v-model="query"
                        class="h-12 flex-1 border-0 bg-transparent p-0 text-sm text-fg placeholder:text-fg-subtle focus:ring-0"
                        :placeholder="can('chat') ? 'Buscar cliente, número o pantalla…' : 'Buscar pantalla…'"
                    />
                    <kbd class="ui-kbd">Esc</kbd>
                </div>
                <ul class="max-h-[50vh] overflow-y-auto p-2">
                    <li v-for="(item, i) in results" :key="item.key">
                        <button
                            type="button"
                            :class="['flex w-full items-center gap-3 rounded-lg px-3 py-2 text-left text-sm', i === active ? 'bg-subtle text-fg' : 'text-fg-muted']"
                            @mouseenter="active = i"
                            @click="go(item)"
                        >
                            <template v-if="item.kind === 'chat'">
                                <UiAvatar :name="item.name" size="sm" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate font-medium text-fg">{{ item.name }}</span>
                                    <span class="block truncate text-xs text-fg-subtle">{{ item.phone }} · {{ item.last || 'Sin mensajes' }}</span>
                                </span>
                                <MessageCircle class="h-4 w-4 text-fg-subtle" />
                            </template>
                            <template v-else>
                                <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-subtle"><component :is="item.icon" class="h-4 w-4" /></span>
                                <span class="flex-1 font-medium text-fg">{{ item.label }}</span>
                                <span class="text-xs text-fg-subtle">{{ item.section }}</span>
                            </template>
                            <CornerDownLeft v-if="i === active" class="h-3.5 w-3.5 text-fg-subtle" />
                        </button>
                    </li>
                    <li v-if="!results.length" class="px-3 py-8 text-center text-sm text-fg-subtle">Sin resultados para “{{ query }}”.</li>
                </ul>
                <div class="flex items-center gap-4 border-t border-line bg-subtle/40 px-4 py-2 text-2xs text-fg-subtle">
                    <span><kbd class="ui-kbd">↑</kbd> <kbd class="ui-kbd">↓</kbd> moverse</span>
                    <span><kbd class="ui-kbd">Enter</kbd> abrir</span>
                    <span class="ml-auto"><kbd class="ui-kbd">Ctrl</kbd> <kbd class="ui-kbd">K</kbd> abrir o cerrar</span>
                </div>
            </div>
        </div>
    </Teleport>
</template>
