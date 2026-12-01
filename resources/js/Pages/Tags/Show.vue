<script setup>
import { Link } from '@inertiajs/vue3';
import { ChevronRight, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAvatar, UiCard, UiEmpty } from '@/Components/ui';

defineProps({ tag: Object, contacts: Array });
</script>

<template>
    <AuthenticatedLayout :title="tag.nombre">
        <PageHeader :title="tag.nombre" :description="`${contacts.length} clientes con esta etiqueta`" :back="route('tags.index')" />
        <UiCard flush>
            <ul v-if="contacts.length" class="divide-y divide-line">
                <li v-for="c in contacts" :key="c.id">
                    <Link :href="c.conversacion_id ? route('chat.show', c.conversacion_id) : route('chat.index')" class="flex items-center gap-3 px-5 py-3 hover:bg-subtle">
                        <UiAvatar :name="c.nombre_whatsapp || c.whatsapp_id" size="sm" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-medium text-fg">{{ c.nombre_whatsapp || 'Sin nombre' }}</span>
                            <span class="block font-mono text-xs text-fg-subtle">{{ c.whatsapp_id }}</span>
                        </span>
                        <ChevronRight class="h-4 w-4 text-fg-subtle" />
                    </Link>
                </li>
            </ul>
            <UiEmpty v-else :icon="Users" title="Nadie tiene esta etiqueta todavía" />
        </UiCard>
    </AuthenticatedLayout>
</template>
