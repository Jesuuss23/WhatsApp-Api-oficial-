<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Settings } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiEmpty } from '@/Components/ui';
import { useAbilities } from '@/composables/useAbilities';
import { sections } from '@/Layouts/navigation';

const { can } = useAbilities();
const items = computed(() => (sections.find((s) => s.key === 'configuracion')?.items ?? []).filter((i) => !i.can || can(i.can)));
</script>

<template>
    <AuthenticatedLayout title="Configuración">
        <PageHeader title="Configuración" description="Conexiones, usuarios y ajustes del sistema." />
        <div v-if="items.length" class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <Link
                v-for="item in items"
                :key="item.route"
                :href="route(item.route)"
                class="flex items-start gap-3 rounded-xl border border-line bg-surface p-4 shadow-card transition-colors hover:border-line-strong hover:bg-subtle/40"
            >
                <span class="rounded-lg bg-primary-soft p-2 text-primary"><component :is="item.icon" class="h-5 w-5" /></span>
                <span class="min-w-0">
                    <span class="block font-medium text-fg">{{ item.label }}</span>
                    <span v-if="item.hint" class="mt-0.5 block text-sm text-fg-muted">{{ item.hint }}</span>
                </span>
            </Link>
        </div>
        <UiEmpty v-else :icon="Settings" title="No tienes opciones de configuración" description="Pide acceso a un administrador si lo necesitas." />
    </AuthenticatedLayout>
</template>
