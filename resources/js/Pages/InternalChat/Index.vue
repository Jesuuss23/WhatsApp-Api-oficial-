<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { Search, Users } from 'lucide-vue-next';
import echo from '@/echo';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAvatar, UiCard, UiEmpty, UiInput } from '@/Components/ui';

const props = defineProps({ users: Array });
const page = usePage();
const query = ref('');
const users = ref([...props.users]);

const filtered = computed(() => {
    const q = query.value.toLowerCase();
    return q ? users.value.filter((u) => u.name.toLowerCase().includes(q) || u.email.toLowerCase().includes(q)) : users.value;
});

const channel = 'internal-inbox.' + page.props.auth.user.id;
onMounted(() => {
    try {
        echo.private(channel).listen('.conversation.updated', (data) => {
            const u = users.value.find((x) => x.id === data.user_id);
            if (u) Object.assign(u, { last_message: data.last_message, last_time: data.last_time, last_timestamp: data.last_timestamp, unread_count: data.unread_count });
            users.value.sort((a, b) => (b.last_timestamp || 0) - (a.last_timestamp || 0));
        });
    } catch {
        /* sin tiempo real */
    }
});
onBeforeUnmount(() => {
    try {
        echo.leave(channel);
    } catch {
        /* nada */
    }
});
</script>

<template>
    <AuthenticatedLayout title="Equipo">
        <div class="mx-auto max-w-2xl">
            <PageHeader title="Chat del equipo" description="Mensajes internos entre asesores, repartidores y supervisores." />
            <UiCard flush>
                <div class="border-b border-line p-3"><UiInput v-model="query" :icon="Search" type="search" placeholder="Buscar persona" /></div>
                <ul v-if="filtered.length" class="divide-y divide-line">
                    <li v-for="u in filtered" :key="u.id">
                        <Link :href="route('internal-chat.show', u.id)" class="flex items-center gap-3 px-4 py-3 hover:bg-subtle">
                            <UiAvatar :name="u.name" />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <span :class="['truncate text-sm text-fg', u.unread_count ? 'font-semibold' : 'font-medium']">{{ u.name }}</span>
                                    <span v-if="u.last_time" class="shrink-0 text-2xs text-fg-subtle">{{ u.last_time }}</span>
                                </span>
                                <span class="block truncate text-xs text-fg-subtle">{{ u.last_message || 'Sin mensajes' }}</span>
                            </span>
                            <span v-if="u.unread_count" class="rounded-full bg-primary px-1.5 text-2xs font-semibold text-primary-fg">{{ u.unread_count }}</span>
                        </Link>
                    </li>
                </ul>
                <UiEmpty v-else :icon="Users" compact title="Nadie con ese nombre" />
            </UiCard>
        </div>
    </AuthenticatedLayout>
</template>
