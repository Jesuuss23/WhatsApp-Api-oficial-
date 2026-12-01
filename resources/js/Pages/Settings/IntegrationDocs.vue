<script setup>
import { ref } from 'vue';
import { ArrowDownToLine, ArrowLeft, ArrowRight, Check, Copy, Download } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiBadge, UiButton, UiCard } from '@/Components/ui';

defineProps({
    doc: String,
    title: String,
    backRoute: String,
    html: String,
    endpoints: Array,
});

const copied = ref(null);
async function copy(key, text) {
    try {
        await navigator.clipboard.writeText(text);
        copied.value = key;
        setTimeout(() => copied.value === key && (copied.value = null), 1500);
    } catch {
        // Sin permiso para el portapapeles: el texto sigue a la vista para copiarlo a mano.
    }
}
const json = (v) => JSON.stringify(v, null, 2);
</script>

<template>
    <AuthenticatedLayout :title="title">
        <PageHeader :title="title" description="Para quien programa el otro sistema: qué enviamos, qué aceptamos y en qué formato. Todo es JSON en UTF-8.">
            <UiButton :href="route(backRoute)" :icon="ArrowLeft" size="sm">Volver</UiButton>
            <UiButton :href="doc === 'api' ? route('settings.api.docs.download') : route('integrations.docs.download', doc)" external :icon="Download" size="sm">Descargar (.md)</UiButton>
        </PageHeader>

        <div class="mb-6 grid gap-4 lg:grid-cols-2">
            <UiCard v-for="(e, i) in endpoints" :key="i" :padded="false">
                <div class="flex flex-wrap items-center gap-2 border-b border-line px-4 py-3">
                    <UiBadge :tone="e.direction === 'out' ? 'info' : 'success'" :icon="e.direction === 'out' ? ArrowRight : ArrowDownToLine">
                        {{ e.direction === 'out' ? 'Sale del panel' : 'Entra al panel' }}
                    </UiBadge>
                    <p class="font-semibold text-fg">{{ e.title }}</p>
                </div>
                <div class="space-y-3 p-4 text-sm">
                    <div>
                        <p class="mb-1 text-xs font-medium text-fg-subtle">Dirección</p>
                        <p class="whitespace-pre-line break-all font-mono text-xs text-fg"><strong class="mr-1">{{ e.method }}</strong>{{ e.url }}</p>
                    </div>
                    <div>
                        <p class="mb-1 text-xs font-medium text-fg-subtle">Cabeceras</p>
                        <pre class="overflow-x-auto rounded-lg border border-line bg-subtle p-2.5 text-2xs leading-snug text-fg">{{ e.headers }}</pre>
                    </div>
                    <div>
                        <div class="mb-1 flex items-center justify-between">
                            <p class="text-xs font-medium text-fg-subtle">Cuerpo (JSON)</p>
                            <button type="button" class="inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-xs font-medium text-primary hover:bg-subtle" @click="copy(i, json(e.body))">
                                <component :is="copied === i ? Check : Copy" class="h-3.5 w-3.5" /> {{ copied === i ? 'Copiado' : 'Copiar' }}
                            </button>
                        </div>
                        <pre class="max-h-96 overflow-auto rounded-lg border border-line bg-subtle p-2.5 text-2xs leading-snug text-fg">{{ json(e.body) }}</pre>
                    </div>
                    <p class="text-xs text-fg-subtle">{{ e.note }}</p>
                </div>
            </UiCard>
        </div>

        <UiCard title="Contrato completo" description="Campos, firma, reintentos, códigos de respuesta y ejemplos en PHP y Node.js.">
            <!-- Markdown propio del repositorio, convertido en el servidor con el HTML crudo escapado. -->
            <div class="ui-doc max-w-4xl" v-html="html" />
        </UiCard>
    </AuthenticatedLayout>
</template>
