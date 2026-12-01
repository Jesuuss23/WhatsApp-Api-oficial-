<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import { Camera, Circle, FlipHorizontal, Image as ImageIcon, Square, Star, Upload, Video } from 'lucide-vue-next';
import UiModal from '@/Components/ui/UiModal.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiTabs from '@/Components/ui/UiTabs.vue';
import UiTextarea from '@/Components/ui/UiTextarea.vue';
import UiEmpty from '@/Components/ui/UiEmpty.vue';

/**
 * Adjuntar: subir archivo, cámara (foto o video), galería y stickers favoritos.
 * Imágenes, videos y documentos pasan por una vista previa con leyenda.
 */
const emit = defineEmits(['send', 'close']);

const tab = ref('upload');
const tabs = [
    { value: 'upload', label: 'Subir', icon: Upload },
    { value: 'camera', label: 'Cámara', icon: Camera },
    { value: 'gallery', label: 'Galería', icon: ImageIcon },
    { value: 'stickers', label: 'Stickers', icon: Star },
];

const preview = ref(null); // { file, url, tipo, caption, objectUrl }
const gallery = ref([]);
const galleryType = ref('image');
const favorites = ref([]);

function detect(mime) {
    if (mime.startsWith('image/')) return 'image';
    if (mime.startsWith('video/')) return 'video';
    if (mime.startsWith('audio/')) return 'audio';
    return 'document';
}

function choose({ file = null, url = null, tipo }) {
    if (tipo === 'sticker' || tipo === 'audio') {
        emit('send', { file, fileUrl: url, tipo });
        emit('close');
        return;
    }
    preview.value = { file, url, tipo, caption: '', objectUrl: file ? URL.createObjectURL(file) : url };
}

function onFile(e) {
    const file = e.target.files?.[0];
    if (file) choose({ file, tipo: detect(file.type) });
}

function sendPreview() {
    const { file, url, tipo, caption } = preview.value;
    emit('send', { file, fileUrl: url, tipo, caption });
    emit('close');
}

async function loadGallery() {
    const { data } = await axios.get('/api/media/gallery', { params: { type: galleryType.value } });
    gallery.value = data;
}
async function loadFavorites() {
    const { data } = await axios.get('/api/stickers/favorites');
    favorites.value = Array.isArray(data) ? data : [];
}
async function toggleFavorite(file) {
    await axios.post('/api/stickers/toggle-favorite', { ruta_archivo: file.ruta, nombre: '' });
    loadFavorites();
}

// Cámara
const videoEl = ref(null);
const canvasEl = ref(null);
const stream = ref(null);
const facing = ref('user');
const cameraMode = ref('photo');
const recording = ref(false);
const seconds = ref(0);
let recorder = null;
let chunks = [];
let timer = null;

async function openCamera() {
    stopCamera();
    try {
        stream.value = await navigator.mediaDevices.getUserMedia({ video: { facingMode: facing.value }, audio: true });
        if (videoEl.value) videoEl.value.srcObject = stream.value;
    } catch {
        alert('No se pudo abrir la cámara. Revisa los permisos del navegador.');
    }
}
function stopCamera() {
    stream.value?.getTracks().forEach((t) => t.stop());
    stream.value = null;
}
function flip() {
    facing.value = facing.value === 'user' ? 'environment' : 'user';
    openCamera();
}
function takePhoto() {
    const v = videoEl.value;
    const c = canvasEl.value;
    c.width = v.videoWidth;
    c.height = v.videoHeight;
    c.getContext('2d').drawImage(v, 0, 0);
    c.toBlob((blob) => {
        stopCamera();
        choose({ file: new File([blob], 'foto.jpg', { type: 'image/jpeg' }), tipo: 'image' });
    }, 'image/jpeg', 0.9);
}
function startVideo() {
    const type = ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'].find((t) => MediaRecorder.isTypeSupported(t));
    try {
        recorder = new MediaRecorder(stream.value, type ? { mimeType: type } : undefined);
    } catch {
        alert('Este dispositivo no permite grabar video.');
        return;
    }
    chunks = [];
    recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
    recorder.onstop = () => {
        clearInterval(timer);
        recording.value = false;
        const blob = new Blob(chunks, { type: recorder.mimeType || 'video/webm' });
        stopCamera();
        choose({ file: new File([blob], 'video.webm', { type: blob.type }), tipo: 'video' });
    };
    recorder.start();
    recording.value = true;
    seconds.value = 0;
    timer = setInterval(() => seconds.value++, 1000);
}
const stopVideo = () => recorder?.state === 'recording' && recorder.stop();
const clock = (s) => `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;

function onTab(value) {
    tab.value = value;
    if (value === 'camera') setTimeout(openCamera);
    else stopCamera();
    if (value === 'gallery') loadGallery();
    if (value === 'stickers') loadFavorites();
}

onMounted(loadFavorites);
onBeforeUnmount(() => {
    stopCamera();
    clearInterval(timer);
});
</script>

<template>
    <UiModal :title="preview ? 'Vista previa' : 'Adjuntar'" size="md" @close="emit('close')">
        <template v-if="preview">
            <div class="flex max-h-[45vh] items-center justify-center overflow-hidden rounded-xl bg-subtle">
                <img v-if="preview.tipo === 'image'" :src="preview.objectUrl" alt="" class="max-h-[45vh] object-contain" />
                <video v-else-if="preview.tipo === 'video'" :src="preview.objectUrl" controls class="max-h-[45vh]" />
                <p v-else class="p-8 text-sm text-fg-muted">{{ preview.file?.name || 'Documento' }}</p>
            </div>
            <UiTextarea v-model="preview.caption" rows="2" class="mt-3" placeholder="Añade una leyenda (opcional)" />
        </template>

        <template v-else>
            <UiTabs :model-value="tab" :options="tabs" variant="underline" class="mb-4" @update:model-value="onTab" />

            <label v-if="tab === 'upload'" class="flex cursor-pointer flex-col items-center justify-center rounded-xl border-2 border-dashed border-line-strong px-6 py-10 text-center hover:border-primary hover:bg-primary-soft/40">
                <Upload class="h-7 w-7 text-fg-subtle" />
                <span class="mt-2 text-sm font-medium text-fg">Elige un archivo</span>
                <span class="text-xs text-fg-subtle">Imagen, video, audio, PDF, Word o Excel</span>
                <input type="file" class="sr-only" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx" @change="onFile" />
            </label>

            <div v-else-if="tab === 'camera'" class="space-y-3">
                <UiTabs v-model="cameraMode" size="sm" :options="[{ value: 'photo', label: 'Foto', icon: Camera }, { value: 'video', label: 'Video', icon: Video }]" />
                <video ref="videoEl" autoplay playsinline muted class="max-h-64 w-full rounded-xl bg-black object-cover" />
                <canvas ref="canvasEl" class="hidden" />
                <div class="flex items-center justify-center gap-2">
                    <UiButton :icon="FlipHorizontal" :disabled="recording" @click="flip">Voltear</UiButton>
                    <UiButton v-if="cameraMode === 'photo'" variant="primary" :icon="Camera" @click="takePhoto">Tomar foto</UiButton>
                    <UiButton v-else-if="!recording" variant="danger" :icon="Circle" @click="startVideo">Grabar</UiButton>
                    <UiButton v-else variant="secondary" :icon="Square" @click="stopVideo">Detener {{ clock(seconds) }}</UiButton>
                </div>
            </div>

            <div v-else-if="tab === 'gallery'" class="space-y-3">
                <UiTabs v-model="galleryType" size="sm" :options="[{ value: 'image', label: 'Imágenes' }, { value: 'video', label: 'Videos' }, { value: 'sticker', label: 'Stickers' }]" @update:model-value="loadGallery" />
                <div v-if="gallery.length" class="grid max-h-72 grid-cols-3 gap-2 overflow-y-auto">
                    <div v-for="file in gallery" :key="file.id" class="group relative cursor-pointer overflow-hidden rounded-lg border border-line" @click="choose({ url: file.url, tipo: file.tipo })">
                        <img v-if="file.tipo === 'image' || file.tipo === 'sticker'" :src="file.url" alt="" class="h-24 w-full object-cover" loading="lazy" />
                        <video v-else :src="file.url" class="h-24 w-full object-cover" preload="metadata" />
                        <button
                            type="button"
                            :class="['absolute right-1 top-1 rounded-full bg-surface/90 p-1', favorites.some((s) => s.ruta === file.ruta) ? 'text-warning' : 'text-fg-subtle']"
                            aria-label="Favorito"
                            @click.stop="toggleFavorite(file)"
                        >
                            <Star class="h-3.5 w-3.5" :fill="favorites.some((s) => s.ruta === file.ruta) ? 'currentColor' : 'none'" />
                        </button>
                    </div>
                </div>
                <UiEmpty v-else compact title="Galería vacía" description="Los archivos que envíes aparecerán aquí." />
            </div>

            <div v-else-if="tab === 'stickers'">
                <div v-if="favorites.length" class="grid max-h-72 grid-cols-4 gap-2 overflow-y-auto">
                    <button v-for="s in favorites" :key="s.id" type="button" class="rounded-lg border border-line p-1 hover:bg-subtle" @click="choose({ url: s.url, tipo: 'sticker' })">
                        <img :src="s.url" alt="Sticker" class="h-16 w-full object-contain" loading="lazy" />
                    </button>
                </div>
                <UiEmpty v-else compact :icon="Star" title="Sin stickers favoritos" description="Marca un sticker con la estrella para tenerlo a mano." />
            </div>
        </template>

        <template v-if="preview" #footer>
            <UiButton @click="preview = null">Atrás</UiButton>
            <UiButton variant="primary" @click="sendPreview">Enviar</UiButton>
        </template>
    </UiModal>
</template>
