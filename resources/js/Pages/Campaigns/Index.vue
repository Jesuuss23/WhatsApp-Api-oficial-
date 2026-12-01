<script setup>
import { Link } from '@inertiajs/vue3';
import { Megaphone, Plus, Settings2 } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard, UiEmpty, UiPagination, UiTable } from '@/Components/ui';
import { money } from '@/lib/format';
import { pct, statusTone } from '@/Components/Messaging/campaign';

defineProps({ campaigns: Object, statuses: Object });
</script>

<template>
    <AuthenticatedLayout title="Campañas">
        <PageHeader title="Campañas" description="Mensajes con plantilla a un grupo de clientes, enviados de a pocos y sin escribir a quien pidió la baja.">
            <UiButton :href="route('customer-messages.edit')" :icon="Settings2">Avisos automáticos</UiButton>
            <UiButton variant="primary" :href="route('campaigns.create')" :icon="Plus">Nueva campaña</UiButton>
        </PageHeader>

        <UiCard flush>
            <UiEmpty v-if="!campaigns.data.length" :icon="Megaphone" title="Todavía no hay campañas" description="Crea la primera: elige una plantilla aprobada, a quién enviarla y mira cuántos la leen y compran." />
            <UiTable v-else min-width="860px">
                <thead>
                    <tr>
                        <th>Campaña</th>
                        <th>Estado</th>
                        <th class="text-right">Clientes</th>
                        <th class="text-right">Leyeron</th>
                        <th class="text-right">Respondieron</th>
                        <th class="text-right">Compraron</th>
                        <th class="text-right">Ventas</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="c in campaigns.data" :key="c.id" class="cursor-pointer hover:bg-subtle/60" @click="$inertia.visit(route('campaigns.show', c.id))">
                        <td>
                            <Link :href="route('campaigns.show', c.id)" class="font-medium text-fg hover:text-primary" @click.stop>{{ c.name }}</Link>
                            <p class="text-xs text-fg-subtle">{{ c.template_name }} · {{ c.started_at || c.scheduled_at || c.created_at }}</p>
                        </td>
                        <td><UiBadge :tone="statusTone[c.status]" size="xs" :dot="c.status === 'sending'">{{ statuses[c.status] }}</UiBadge></td>
                        <td class="text-right tabular-nums">{{ c.recipients_count || '—' }}</td>
                        <td class="text-right tabular-nums">{{ c.stats.read }} <span class="text-xs text-fg-subtle">{{ pct(c.stats.read, c.stats.sent) }}%</span></td>
                        <td class="text-right tabular-nums">{{ c.stats.replied }}</td>
                        <td class="text-right tabular-nums">{{ c.stats.orders }}</td>
                        <td class="text-right tabular-nums">{{ c.stats.revenue ? money(c.stats.revenue) : '—' }}</td>
                    </tr>
                </tbody>
            </UiTable>
        </UiCard>
        <UiPagination :links="campaigns.links" />
    </AuthenticatedLayout>
</template>
