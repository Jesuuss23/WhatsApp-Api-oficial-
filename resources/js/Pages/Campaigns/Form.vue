<script setup>
import { onMounted, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { Ban, Loader2, Save, Users } from 'lucide-vue-next';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { PageHeader, UiAlert, UiButton, UiCard, UiField, UiInput, UiSelect } from '@/Components/ui';
import TemplateFields from '@/Components/Messaging/TemplateFields.vue';

const props = defineProps({
    campaign: Object,
    initial: Object,
    templates: Array,
    tags: Array,
    vars: Object,
});

const form = useForm({ ...JSON.parse(JSON.stringify(props.initial)) });
const tpl = ref({ name: form.template_name, language: form.template_language, params: form.params, header_url: form.header_url });
watch(tpl, (v) => {
    form.template_name = v.name;
    form.template_language = v.language;
    form.params = v.params;
    form.header_url = v.header_url;
}, { deep: true });

const purchaseOptions = [
    { value: 'any', label: 'Todos (compraron o no)' },
    { value: 'recent', label: 'Compraron en los últimos…' },
    { value: 'lapsed', label: 'Ya compraron, pero no en los últimos…' },
    { value: 'never', label: 'Nunca compraron' },
];

function toggleTag(list, id) {
    const arr = form.filters[list];
    const i = arr.indexOf(id);
    i === -1 ? arr.push(id) : arr.splice(i, 1);
    const other = list === 'tags_any' ? 'tags_none' : 'tags_any';
    form.filters[other] = form.filters[other].filter((x) => x !== id);
}

const audience = ref({ count: null, sample: [], message: null });
const loadingAudience = ref(false);
let timer = null;
function refreshAudience() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        loadingAudience.value = true;
        try {
            const { data } = await axios.post(route('campaigns.preview'), {
                filters: form.filters,
                template_name: form.template_name,
                template_language: form.template_language,
                params: form.params,
                header_url: form.header_url,
            });
            audience.value = data;
        } catch {
            audience.value = { count: null, sample: [], message: null };
        } finally {
            loadingAudience.value = false;
        }
    }, 400);
}
watch(() => [form.filters, form.params, form.template_name], refreshAudience, { deep: true });
onMounted(refreshAudience);

const minutes = () => (audience.value.count && form.per_minute ? Math.ceil(audience.value.count / form.per_minute) : 0);
const sample = { nombre: 'Rosa', cliente: 'Rosa', ultima_compra: '12/10/2026', negocio: 'tu negocio' };

function submit() {
    if (props.campaign) form.put(route('campaigns.update', props.campaign.id));
    else form.post(route('campaigns.store'));
}
</script>

<template>
    <AuthenticatedLayout :title="campaign ? 'Editar campaña' : 'Nueva campaña'">
        <PageHeader :title="campaign ? 'Editar campaña' : 'Nueva campaña'" description="Se guarda como borrador. Después la envías o la programas desde su página." :back="route('campaigns.index')" />

        <form class="grid gap-4 lg:grid-cols-[1fr_340px]" @submit.prevent="submit">
            <div class="min-w-0 space-y-4">
                <UiCard title="Mensaje">
                    <div class="space-y-4">
                        <UiField label="Nombre interno" :error="form.errors.name" required>
                            <UiInput v-model="form.name" placeholder="Promo cuyes diciembre" maxlength="120" />
                        </UiField>
                        <TemplateFields v-model="tpl" :templates="templates" :vars="vars" :sample="sample" :errors="form.errors" error-key="template" />
                        <p class="text-xs text-fg-subtle">Consejo: que la plantilla termine con «Escribe BAJA si no quieres recibir promociones». El sistema atiende esa palabra solo.</p>
                    </div>
                </UiCard>

                <UiCard title="A quién" description="Nunca se envía a quien pidió la baja ni a clientes anonimizados.">
                    <div class="space-y-5">
                        <div v-if="tags.length" class="space-y-2">
                            <p class="ui-label">Etiquetas</p>
                            <p class="text-xs text-fg-subtle">Toca una vez para incluir (tiene alguna de ellas) y otra para excluir.</p>
                            <div class="flex flex-wrap gap-1.5">
                                <button
                                    v-for="t in tags"
                                    :key="t.id"
                                    type="button"
                                    :class="[
                                        'inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors',
                                        form.filters.tags_any.includes(t.id) ? 'border-primary bg-primary-soft text-primary'
                                        : form.filters.tags_none.includes(t.id) ? 'border-danger/40 bg-danger-soft text-danger line-through'
                                        : 'border-line text-fg-muted hover:bg-subtle',
                                    ]"
                                    @click="form.filters.tags_any.includes(t.id) ? toggleTag('tags_none', t.id) : form.filters.tags_none.includes(t.id) ? (form.filters.tags_none = form.filters.tags_none.filter((x) => x !== t.id)) : toggleTag('tags_any', t.id)"
                                >
                                    <Ban v-if="form.filters.tags_none.includes(t.id)" class="h-3 w-3" />
                                    <span v-else class="h-2 w-2 rounded-full" :style="{ background: t.color_hex || 'currentColor' }" />
                                    {{ t.nombre }}
                                </button>
                            </div>
                        </div>

                        <div class="grid gap-4 sm:grid-cols-[1fr_140px]">
                            <UiField label="Compras">
                                <UiSelect v-model="form.filters.purchase" :options="purchaseOptions" />
                            </UiField>
                            <UiField v-if="['recent', 'lapsed'].includes(form.filters.purchase)" label="Días" :error="form.errors['filters.purchase_days']">
                                <UiInput v-model.number="form.filters.purchase_days" type="number" min="1" max="730" />
                            </UiField>
                        </div>

                        <UiField label="Escribieron al negocio en los últimos (días)" hint="Vacío = sin importar cuándo.">
                            <UiInput v-model.number="form.filters.active_days" type="number" min="1" max="730" class="w-32" placeholder="—" />
                        </UiField>
                    </div>
                </UiCard>

                <UiCard title="Velocidad">
                    <UiField label="Mensajes por minuto" hint="Ir de a pocos cuida la calidad de tu número en Meta y deja que el equipo atienda las respuestas." :error="form.errors.per_minute">
                        <UiInput v-model.number="form.per_minute" type="number" min="1" max="200" class="w-32" />
                    </UiField>
                </UiCard>

                <UiAlert v-if="Object.keys(form.errors).length" tone="danger">
                    <p v-for="(e, f) in form.errors" :key="f">{{ e }}</p>
                </UiAlert>
            </div>

            <aside class="space-y-4 lg:sticky lg:top-20 lg:self-start">
                <UiCard>
                    <div class="flex items-center gap-3">
                        <span class="rounded-lg bg-primary-soft p-2.5 text-primary"><Users class="h-5 w-5" /></span>
                        <div>
                            <p class="text-2xl font-semibold tabular-nums text-fg">
                                <Loader2 v-if="loadingAudience && audience.count === null" class="h-5 w-5 animate-spin" />
                                <template v-else>{{ audience.count ?? '—' }}</template>
                            </p>
                            <p class="text-xs text-fg-subtle">clientes recibirían la campaña hoy</p>
                        </div>
                    </div>
                    <p v-if="audience.count" class="mt-3 text-xs text-fg-muted">Tardaría unos {{ minutes() }} min a {{ form.per_minute }} por minuto.</p>
                    <p v-if="audience.count > 1000" class="mt-2 text-xs text-warning">Meta limita cuántos clientes nuevos puedes contactar al día según el nivel de tu número.</p>
                    <ul v-if="audience.sample.length" class="mt-3 space-y-1 border-t border-line pt-3 text-sm text-fg">
                        <li v-for="n in audience.sample" :key="n" class="truncate">{{ n }}</li>
                        <li v-if="audience.count > audience.sample.length" class="text-xs text-fg-subtle">y {{ audience.count - audience.sample.length }} más…</li>
                    </ul>
                </UiCard>
                <UiButton type="submit" variant="primary" block :icon="Save" :loading="form.processing">Guardar borrador</UiButton>
            </aside>
        </form>
    </AuthenticatedLayout>
</template>
