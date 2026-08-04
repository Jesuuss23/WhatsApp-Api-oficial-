<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import { ref, watch, nextTick, onMounted, reactive } from 'vue';
import LinkPreview from '@/Components/LinkPreview.vue';
import echo from '@/echo';
import CommandPopup from '@/Components/CommandPopup.vue';
import TemplateModal from '@/Components/TemplateModal.vue';
import AdReferralCard from '@/Components/AdReferralCard.vue';
import OrderCardModal from '@/Components/OrderCardModal.vue';
const isOrderModalOpen = ref(false);
const facingMode = ref('user');
const favoritedStickers = ref([]);
const floatingDate = ref('');
const showFloatingDate = ref(false);
let floatingDateTimeout = null;
const textareaRef = ref(null);
// Estado del modal de reenvío
const showForwardModal = ref(false);
const forwardMessage = ref(null);
const forwardSearch = ref('');
const forwardResults = ref([]);
const selectedContacts = ref([]);
const isSendingCommand = ref(false);
const showTemplateModal = ref(false);
const isTouchDevice = 'ontouchstart' in window || navigator.maxTouchPoints > 0;
async function openForwardModal(message) {
    forwardMessage.value = message;
    forwardSearch.value = '';
    forwardResults.value = [];
    selectedContacts.value = [];
    showForwardModal.value = true;
}

function closeForwardModal() {
    showForwardModal.value = false;
    forwardMessage.value = null;
}

// Buscar contactos mientras se escribe
watch(forwardSearch, async (val) => {
    if (val.length < 1) {
        forwardResults.value = [];
        return;
    }
    const res = await fetch(`/api/contacts/search?q=${encodeURIComponent(val)}`);
    forwardResults.value = await res.json();
});

function toggleContact(contact) {
    const index = selectedContacts.value.findIndex(c => c.id === contact.id);
    if (index > -1) {
        selectedContacts.value.splice(index, 1);
    } else {
        selectedContacts.value.push(contact);
    }
}
function autoResize() {
    const el = textareaRef.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 120) + 'px';
}
function sendForward() {
    if (selectedContacts.value.length === 0 || !forwardMessage.value) return;

    fetch(route('chat.forward', { id: props.conversation.id }), {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
        },
        body: JSON.stringify({
            message_id: forwardMessage.value.id,
            target_contact_ids: selectedContacts.value.map(c => c.id),
        }),
    }).then(res => {
        if (res.ok) {
            closeForwardModal();
            // Opcional: mostrar un toast de éxito
        }
    });
}
const props = defineProps({
    conversation: Object,
    messages: Array,
    contactTags: Array,
    paymentMethods: Array,   
    deliveryZones: Array, 
    contact: Object,    
});
const form = useForm({
    message: '',
    file: null,
    file_url: null,
    tipo: 'text',
    reply_to: null,
});

const chatContainer = ref(null);

// Auto-scroll
watch(() => props.messages.length, () => {
    nextTick(() => {
        requestAnimationFrame(() => {
            if (chatContainer.value) {
                chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
            }
        });
    });
});

// Enviar mensaje de texto
const sendMessage = () => {
    if (!form.message.trim()) return;
    form.tipo = 'text';
    form.file = null;
    form.file_url = null;
    form.reply_to = replyTo.value?.id || null;
    form.post(route('chat.send', { id: props.conversation.id }), {
        preserveScroll: true,
        data: {
            message: form.message,
            reply_to: replyTo.value?.id || null, 
        },
        onSuccess: () => {
            form.reset();
            replyTo.value = null;
            nextTick(() => {
                if (textareaRef.value) {
                    textareaRef.value.style.height = 'auto';
                }
            });
        },
    });
};

// =====================
// Modal multimedia
// =====================
const showMediaModal = ref(false);
const mediaTab = ref('upload'); // upload | camera | gallery | stickers
const galleryFiles = ref([]);
const galleryType = ref('image');
const favoriteStickers = ref([]);

// Cámara
const videoRef = ref(null);
const canvasRef = ref(null);
const stream = ref(null);
const cameraActive = ref(false);
const cameraMode = ref('photo');
// Grabación de video
const isRecordingVideo = ref(false);
const videoMediaRecorder = ref(null);
const videoChunks = ref([]);
const videoRecordingTime = ref(0);
let videoRecordingInterval = null;
function openMediaModal() {
    showMediaModal.value = true;
    mediaTab.value = 'upload';
    if (cameraActive.value) stopCamera();
    loadGallery();
    loadFavorites();
}

function closeMediaModal() {
    showMediaModal.value = false;
    if (cameraActive.value) stopCamera();
}

// Galería
async function loadGallery() {
    const res = await fetch(`/api/media/gallery?type=${galleryType.value}`);
    galleryFiles.value = await res.json();
}

// Favoritos
async function loadFavorites() {
    const res = await fetch('/api/stickers/favorites');
    favoriteStickers.value = await res.json();
}
const mediaPreview = ref({
    show: false,
    file: null,      
    url: null,        
    tipo: null,      
    caption: '',     
});
function handleFileUpload(event) {
    const file = event.target.files[0];
    if (!file) return;
    
    const tipo = detectarTipo(file.type);

    if (tipo === 'sticker' || tipo === 'audio') {
        form.file = file;
        form.file_url = null;
        form.tipo = tipo;
        form.message = '';
        form.post(route('chat.send', { id: props.conversation.id }), {
            preserveScroll: true,
            onSuccess: () => {
                closeMediaModal();
                form.reset();
            },
        });
        return;
    }
    
    mediaPreview.value = {
        show: true,
        file: file,
        url: null,
        tipo: tipo,
        caption: '',
    };
}

// Enviar desde galería
function sendFromGallery(file) {
    const tipo = file.tipo;
    if (tipo === 'sticker' || tipo === 'audio') {
        form.file_url = file.url;
        form.file = null;
        form.tipo = tipo;
        form.message = '';
        form.post(route('chat.send', { id: props.conversation.id }), {
            preserveScroll: true,
            onSuccess: () => {
                closeMediaModal();
                form.reset();
            },
        });
        return;
    }
    
    mediaPreview.value = {
        show: true,
        file: null,
        url: file.url,
        tipo: tipo,
        caption: '',
    };
}

// Toggle favorito
async function toggleFavorite(file) {
    await fetch('/api/stickers/toggle-favorite', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
        },
        body: JSON.stringify({ ruta_archivo: file.ruta, nombre: '' }),
    });
    loadFavorites();
    loadGallery();
}

// Cámara
async function startCamera() {
    cameraActive.value = true;
    await nextTick();
    await openCamera();
}

async function openCamera() {
    if (stream.value) {
        stream.value.getTracks().forEach(track => track.stop());
    }
    try {
        stream.value = await navigator.mediaDevices.getUserMedia({
            video: { facingMode: facingMode.value },
            audio: true   
        });
        if (videoRef.value) {
            videoRef.value.srcObject = stream.value;
        }
    } catch (e) {
        console.error('Error al acceder a la cámara:', e);
    }
}

function toggleCamera() {
    facingMode.value = facingMode.value === 'user' ? 'environment' : 'user';
    openCamera();
}

function stopCamera() {
    if (stream.value) {
        stream.value.getTracks().forEach(t => t.stop());
    }
    cameraActive.value = false;
}

function takePhoto() {
    const video = videoRef.value;
    const canvas = canvasRef.value;
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    canvas.getContext('2d').drawImage(video, 0, 0);
    
    canvas.toBlob((blob) => {
        const file = new File([blob], 'foto.jpg', { type: 'image/jpeg' });
        
        mediaPreview.value = {
            show: true,
            file: file,
            url: null,
            tipo: 'image',
            caption: '',
        };
        
        stopCamera();
        closeMediaModal();
    }, 'image/jpeg');
}
async function startVideoRecording() {
    if (!stream.value) {
        await openCamera();
    }
    videoChunks.value = [];
    videoRecordingTime.value = 0;
    isRecordingVideo.value = true;

    const options = { mimeType: 'video/webm;codecs=vp9' };
    if (!MediaRecorder.isTypeSupported(options.mimeType)) {
        options.mimeType = 'video/webm;codecs=vp8';
    }
    if (!MediaRecorder.isTypeSupported(options.mimeType)) {
        options.mimeType = 'video/webm';
    }

    try {
        videoMediaRecorder.value = new MediaRecorder(stream.value, options);
    } catch (e) {
        alert('No se puede grabar video en este dispositivo.');
        isRecordingVideo.value = false;
        return;
    }

    videoMediaRecorder.value.ondataavailable = (e) => {
        if (e.data.size > 0) videoChunks.value.push(e.data);
    };

    videoMediaRecorder.value.onstop = () => {
        clearInterval(videoRecordingInterval);
        isRecordingVideo.value = false;

        const blob = new Blob(videoChunks.value, { type: videoMediaRecorder.value.mimeType || 'video/webm' });
        const file = new File([blob], 'video.webm', { type: blob.type });

        // Abrir vista previa con el video y campo de leyenda
        mediaPreview.value = {
            show: true,
            file: file,
            url: null,
            tipo: 'video',
            caption: '',
        };

        // Detener la cámara y cerrar el modal multimedia (opcional)
        stopCamera();
        closeMediaModal();
    };

    videoMediaRecorder.value.start();
    videoRecordingInterval = setInterval(() => {
        videoRecordingTime.value++;
    }, 1000);
}

function stopVideoRecording() {
    if (videoMediaRecorder.value && videoMediaRecorder.value.state === 'recording') {
        videoMediaRecorder.value.stop();
    }
}
// Grabadora de audio
const isRecording = ref(false);
const isPaused = ref(false);
const mediaRecorder = ref(null);
const audioChunks = ref([]);
const recordingTime = ref(0);
let recordingInterval = null;

async function startRecording() {
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        const mimeType = MediaRecorder.isTypeSupported('audio/webm;codecs=opus') 
            ? 'audio/webm;codecs=opus' 
            : 'audio/ogg;codecs=opus';
        
        mediaRecorder.value = new MediaRecorder(stream, { mimeType });
        audioChunks.value = [];
        recordingTime.value = 0;
        
        mediaRecorder.value.ondataavailable = (e) => {
            if (e.data.size > 0) audioChunks.value.push(e.data);
        };
        
        mediaRecorder.value.onstop = async () => {
            clearInterval(recordingInterval);
            stream.getTracks().forEach(t => t.stop());

            const mimeType = mediaRecorder.value.mimeType || 'audio/webm';
            const blob = new Blob(audioChunks.value, { type: mimeType });
            
            const extension = mimeType.includes('ogg') ? 'ogg' : 'webm';
            const file = new File([blob], `audio.${extension}`, { type: mimeType });
            
            console.log('Enviando audio para conversión:', { 
                tipo: mimeType, 
                size: file.size 
            });
            
            form.file = file;
            form.file_url = null;
            form.tipo = 'audio';
            form.message = '';
            
            form.post(route('chat.send', { id: props.conversation.id }), {
                preserveScroll: true,
                onSuccess: () => form.reset(),
                onError: (errors) => console.error('Error al enviar audio:', errors),
            });
        };
        
        mediaRecorder.value.start(1000);
        isRecording.value = true;
        isPaused.value = false;
        
        recordingInterval = setInterval(() => {
            if (!isPaused.value) recordingTime.value++;
        }, 1000);
        
    } catch (e) {
        alert('No se pudo acceder al micrófono: ' + e.message);
    }
}

function pauseRecording() {
    if (mediaRecorder.value?.state === 'recording') {
        mediaRecorder.value.pause();
        isPaused.value = true;
    }
}

function resumeRecording() {
    if (mediaRecorder.value?.state === 'paused') {
        mediaRecorder.value.resume();
        isPaused.value = false;
    }
}

function stopRecording() {
    if (mediaRecorder.value) {
        if (mediaRecorder.value.state === 'paused') {
            mediaRecorder.value.resume();
        }
        mediaRecorder.value.stop();
        isRecording.value = false;
        isPaused.value = false;
    }
}

function formatTime(seconds) {
    const min = Math.floor(seconds / 60);
    const sec = seconds % 60;
    return `${min}:${sec.toString().padStart(2, '0')}`;
}

function detectarTipo(mime) {
    if (mime.startsWith('image/')) return 'image';
    if (mime.startsWith('video/')) return 'video';
    if (mime.startsWith('audio/')) return 'audio';
    return 'document';
}


async function loadFavoritedStickers() {
    try {
        const res = await fetch('/api/stickers/favorites');
        if (res.ok) {
            const data = await res.json();
            favoritedStickers.value = Array.isArray(data) ? data : [];
        } else {
            favoritedStickers.value = [];
        }
    } catch (e) {
        favoritedStickers.value = [];
    }
}

function isFavorited(ruta) {
    if (!Array.isArray(favoritedStickers.value)) return false;
    return favoritedStickers.value.some(s => s.ruta === ruta);
}

async function toggleFavoriteFromChat(ruta) {
    await fetch('/api/stickers/toggle-favorite', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
        },
        body: JSON.stringify({ ruta_archivo: ruta, nombre: '' }),
    });
    await loadFavoritedStickers();
}



function formatDateLabel(date) {
    if (!date) return '';

    const today = new Date();
    today.setHours(0,0,0,0);

    const messageDate = new Date(date + 'T00:00:00');
    messageDate.setHours(0,0,0,0);

    const diffDays = Math.floor(
        (today - messageDate) / (1000 * 60 * 60 * 24)
    );

    if (diffDays === 0) return 'Hoy';
    if (diffDays === 1) return 'Ayer';

    if (diffDays < 7) {
        return messageDate.toLocaleDateString('es-PE', {
            weekday: 'long'
        });
    }

    return messageDate.toLocaleDateString('es-PE', {
        day: 'numeric',
        month: 'long',
        year: 'numeric'
    });
}
function updateFloatingDate() {
    if (!chatContainer.value) return;

    const separators = chatContainer.value.querySelectorAll('.date-separator');

    const containerTop = chatContainer.value.getBoundingClientRect().top;

    let currentLabel = '';

    separators.forEach(separator => {
        const rect = separator.getBoundingClientRect();

        if (rect.top <= containerTop + 40) {
            currentLabel = separator.dataset.label;
        }
    });

    if (!currentLabel && separators.length > 0) {
        currentLabel = separators[0].dataset.label;
    }

    if (currentLabel) {
        floatingDate.value = currentLabel;
        showFloatingDate.value = true;

        clearTimeout(floatingDateTimeout);

        floatingDateTimeout = setTimeout(() => {
            showFloatingDate.value = false;
        }, 1000);
    }
}
// =====================
// Etiquetas
// =====================
const showTagModal = ref(false);
const allTags = ref([]);
const selectedTagIds = ref([]);
const newTagName = ref('');
const newTagColor = ref('#3498DB');
const showNewTagForm = ref(false);
const colorOptions = ['#FFD700', '#3498DB', '#E74C3C', '#2ECC71', '#9B59B6', '#F39C12', '#1ABC9C', '#E67E22'];

async function openTagModal() {
    showTagModal.value = true;
    showNewTagForm.value = false;
    newTagName.value = '';
    const res = await fetch('/api/tags');
    allTags.value = await res.json();
    selectedTagIds.value = (props.contactTags || []).map(t => t.id);
}

function closeTagModal() { showTagModal.value = false; }

function toggleTag(tagId) {
    const i = selectedTagIds.value.indexOf(tagId);
    i > -1 ? selectedTagIds.value.splice(i, 1) : selectedTagIds.value.push(tagId);
}

function saveTags() {
    router.post(`/contacts/${props.conversation.contact_id}/tags`, {
        tag_ids: selectedTagIds.value,
    }, { onSuccess: () => { closeTagModal(); router.reload(); } });
}

async function createNewTag() {
    if (!newTagName.value.trim()) return;
    await fetch('/tags', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            'Accept': 'application/json',
        },
        body: JSON.stringify({ nombre: newTagName.value, color_hex: newTagColor.value }),
    });
    const res = await fetch('/api/tags');
    allTags.value = await res.json();
    newTagName.value = '';
    showNewTagForm.value = false;
}

// =====================
// Parseo de mensajes
// =====================
function parseMessage(text) {
    if (!text) return [];
    const urlRegex = /https?:\/\/[^\s<>"']+/g;
    const parts = [];
    let lastIndex = 0, match;
    while ((match = urlRegex.exec(text)) !== null) {
        if (match.index > lastIndex) parts.push({ text: text.substring(lastIndex, match.index), isUrl: false });
        parts.push({ text: match[0], isUrl: true });
        lastIndex = match.index + match[0].length;
    }
    if (lastIndex < text.length) parts.push({ text: text.substring(lastIndex), isUrl: false });
    return parts.length > 0 ? parts : [{ text, isUrl: false }];
}

function isPreviewable(url) {
    const ext = ['.jpg','.jpeg','.png','.gif','.webp','.mp4','.mp3','.pdf','.zip'];
    return !ext.some(e => url.toLowerCase().endsWith(e));
}
function scrollToMessage(id) {
    const el = document.getElementById('msg-' + id);
    if (!el) return;
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    el.classList.add('ring-2', 'ring-yellow-400');
    setTimeout(() => el.classList.remove('ring-2', 'ring-yellow-400'), 1200);
}
onMounted(() => {
    loadFavoritedStickers();

    nextTick(() => {
        if (chatContainer.value) {
            chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
            chatContainer.value.addEventListener('scroll', updateFloatingDate);
            updateFloatingDate();

        }
    });

    echo.channel('conversation.' + props.conversation.id)
        // En el listener de message.received
        .listen('.message.received', (data) => {
            console.log('Mensaje recibido en tiempo real:', data);
            props.messages.push({ ...data });   // ← cambiar aquí
            nextTick(() => {
                if (chatContainer.value) {
                    chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
                }
            });
        })

        // En el listener de message.sent
        .listen('.message.sent', (data) => {
            console.log('Mensaje enviado en tiempo real:', data);
            if (!props.messages.some(m => m.id === data.id)) {
                props.messages.push({ ...data });   // ← cambiar aquí
                nextTick(() => {
                    if (chatContainer.value) {
                        chatContainer.value.scrollTop = chatContainer.value.scrollHeight;
                    }
                });
            }
        })
    // Dentro de onMounted, después de los listeners de mensajes
    echo.channel('conversations')
        .listen('.conversation.updated', (data) => {
            const conv = data.conversation ?? data;
            // Solo actualizar si es la conversación que estamos viendo
            if (conv.id === props.conversation.id) {
                // Asignar los nuevos datos a la prop (esto disparará el watch)
                Object.assign(props.conversation, conv);
            }
        });
});
function getFilePreviewUrl(file) {
    return file ? URL.createObjectURL(file) : '';
}
function startReply(msg) {
    replyTo.value = msg;
    nextTick(() => {
        textareaRef.value?.focus();
    });
}
const replyTo = ref(null);
function cancelReply() {
    replyTo.value = null;
}
function sendMediaWithCaption() {
    const { file, url, tipo, caption } = mediaPreview.value;
    if (!file && !url) return;
    
    form.file = file;
    form.file_url = url;
    form.tipo = tipo;
    form.message = caption;   
    form.post(route('chat.send', { id: props.conversation.id }), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            mediaPreview.value = { show: false, file: null, url: null, tipo: null, caption: '' };
        },
    });
}

function cancelMediaPreview() {
    mediaPreview.value = { show: false, file: null, url: null, tipo: null, caption: '' };
}
/**
 * Devuelve un emoji representativo según el tipo de archivo.
 */
function getFileIcon(filename) {
    const ext = filename.split('.').pop()?.toLowerCase();
    const icons = {
        pdf: '📕',
        doc: '📘', docx: '📘',
        xls: '📊', xlsx: '📊',
        ppt: '📽️', pptx: '📽️',
        zip: '📦', rar: '📦', '7z': '📦',
        txt: '📄', csv: '📄',
        mp3: '🎵', wav: '🎵', ogg: '🎵',
        mp4: '🎬', mov: '🎬', avi: '🎬',
        jpg: '🖼️', jpeg: '🖼️', png: '🖼️', gif: '🖼️', webp: '🖼️',
    };
    return icons[ext] || '📄';
}

/**
 * Obtiene el nombre del archivo desde una URL.
 */
function getFileNameFromUrl(url) {
    const parts = url.split('/');
    const lastPart = parts[parts.length - 1];
    // Decodificar caracteres especiales
    return decodeURIComponent(lastPart.split('?')[0]);
}

/**
 * Formatea el tamaño del archivo en KB/MB.
 */
function formatFileSize(bytes) {
    if (!bytes) return '';
    const sizes = ['B', 'KB', 'MB', 'GB'];
    const i = Math.floor(Math.log(bytes) / Math.log(1024));
    return (bytes / Math.pow(1024, i)).toFixed(1) + ' ' + sizes[i];
}
function handleEnter(event) {
    if (form.message.startsWith('/')) {
        return;
    }
    if (isTouchDevice) {
        return; 
    }
    event.preventDefault();
    sendMessage();
}

/**
 * Genera la URL de la imagen estática del mapa usando OpenStreetMap.
 * OpenStreetMap es gratuito, no requiere API key y es confiable.
 */
function staticMapUrl(location) {
    if (location.latitud && location.longitud) {
        // Usamos OpenStreetMap Static API con un marcador rojo
        return `https://staticmap.openstreetmap.de/staticmap.php?center=${location.latitud},${location.longitud}&zoom=16&size=600x300&markers=${location.latitud},${location.longitud},red-pushpin`;
    }
    return '';
}

/**
 * Genera la URL de Google Maps similar a la que envía WhatsApp.
 * Si hay nombre de lugar, usa /search/, si no, /place/ con coordenadas.
 */
function googleMapsUrl(location) {
    const lat = location.latitud;
    const lng = location.longitud;
    const name = location.nombre_lugar || '';

    if (name) {
        return `https://www.google.com/maps/search/${encodeURIComponent(name)}/@${lat},${lng},17z`;
    }
    return `https://www.google.com/maps/place/${lat},${lng}/@${lat},${lng},17z`;
}
async function transcribirAudio(msg) {
    if (msg.transcripcion) return;
    try {
        const res = await fetch(route('audio.transcribe', { message: msg.id }), {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
        });
        if (res.ok) {
            const data = await res.json();
            msg.transcripcion = data.text;
        } else {
            const err = await res.json();
            alert(err.error || 'Error al transcribir');
        }
    } catch (e) {
        alert('Error de conexión');
    }
}
// Estado local para el interruptor IA
const isBotOn = ref(props.conversation?.estado === 'bot');
watch(() => props.conversation?.estado, (newEstado) => {
    isBotOn.value = newEstado === 'bot';
});

const toggleAi = async () => {
    try {
        const response = await fetch(`/chat/${props.conversation.id}/toggle-ai`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content,
            },
        });
        const data = await response.json();
        if (response.ok) {
            isBotOn.value = data.estado === 'bot';
        } else {
            alert(data.error || 'Error al cambiar estado');
            isBotOn.value = !isBotOn.value;
        }
    } catch (error) {
        console.error('Error al cambiar estado de IA:', error);
        isBotOn.value = !isBotOn.value; 
    }
};


const mapImageError = reactive({});
</script>

<template>
    <Head :title="conversation.contact_name" />
    <AuthenticatedLayout>
        <div class="fixed inset-x-0 bottom-0 top-16 md:relative md:top-0 md:h-[calc(100dvh-4rem)] flex flex-col max-w-4xl mx-auto overflow-hidden overflow-x-hidden">
            
            <!-- Encabezado -->
            <div class="bg-white border-b p-4 flex items-center justify-between">
                <div class="flex items-center space-x-3">
                    <Link :href="route('chat.index')" class="text-blue-600 hover:underline md:hidden">&larr; Volver</Link>
                    <div class="flex flex-col sm:flex-row sm:items-center sm:space-x-2">
                        <h2 class="text-xl font-semibold">{{ conversation.contact_name }}</h2>
                        <!-- Tags en móvil (solo 3 visibles) -->
                        <div class="flex flex-wrap gap-1 mt-1 md:hidden">
                            <span v-for="(tag, i) in (contactTags || []).slice(0, 3)" :key="i"
                                class="px-2 py-0.5 rounded-full text-xs font-medium text-white"
                                :style="{ backgroundColor: tag.color_hex }">{{ tag.nombre }}</span>
                            <span v-if="(contactTags || []).length > 3"
                                class="px-2 py-0.5 rounded-full text-xs bg-gray-200">+{{ contactTags.length - 3 }}</span>
                        </div>

                        <!-- Tags en escritorio (todos visibles) -->
                        <div class="hidden md:flex flex-wrap gap-1 mt-1">
                            <span v-for="tag in (contactTags || [])" :key="tag.id"
                                class="px-2 py-0.5 rounded-full text-xs font-medium text-white"
                                :style="{ backgroundColor: tag.color_hex }">{{ tag.nombre }}</span>
                        </div>
                    </div>
                </div>
                <button @click="openTagModal" class="bg-gray-100 hover:bg-gray-200 px-3 py-2 rounded-full text-sm font-bold">+ Etiquetas</button>
                <button @click="showTemplateModal = true" class="bg-yellow-500 text-white px-3 py-2 rounded-full text-sm font-bold">
                    📩 Template
                </button>
                <div class="flex items-center space-x-2">
                    <span class="text-sm font-medium text-gray-600">
                        {{ isBotOn ? 'IA On' : 'IA Off' }}
                    </span>
                    <label class="relative inline-flex items-center cursor-pointer">
                        <input 
                            type="checkbox" 
                            v-model="isBotOn" 
                            @change="toggleAi"
                            class="sr-only peer"
                        />
                        <div class="w-11 h-6 bg-gray-200 peer-focus:outline-none rounded-full peer peer-checked:after:translate-x-full peer-checked:after:border-white after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:border-gray-300 after:border after:rounded-full after:h-5 after:w-5 after:transition-all peer-checked:bg-indigo-600"></div>
                    </label>
                </div>
                <button 
                    @click="isOrderModalOpen = true" 
                    class="bg-green-500 hover:bg-green-600 text-white font-bold px-3 py-1.5 rounded-lg text-xs flex items-center gap-1 shadow transition"
                >
                    🛍️ Crear / Ver Pedido
                </button>

                <!-- Renderizar el Modal -->
                <OrderCardModal 
                    :is-open="isOrderModalOpen" 
                    :conversation="conversation" 
                    :contact="contact"  
                    :payment-methods="paymentMethods"
                    :delivery-zones="deliveryZones"
                    @close="isOrderModalOpen = false" 
                />
                <TemplateModal v-if="showTemplateModal" :conversation-id="conversation.id" @close="showTemplateModal = false" />
            </div>

            <Transition
                enter-active-class="transition-opacity duration-200"
                leave-active-class="transition-opacity duration-500"
                enter-from-class="opacity-0"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="showFloatingDate"
                    class="absolute top-3 left-1/2 -translate-x-1/2 z-50
                        bg-gray-700 text-white text-xs font-medium
                        px-3 py-1 rounded-full shadow-lg pointer-events-none">
                    {{ floatingDate }}
                </div>
            </Transition>

            <!-- Mensajes -->
            <div ref="chatContainer" class="flex-1 overflow-y-auto p-4 space-y-3 bg-gray-100 min-h-0">
                <template v-for="(msg, index) in messages" :key="msg.id">
                    
                    <!-- 1. Separador de fecha -->
                    <div
                        v-if="index === 0 || msg.date !== messages[index - 1].date"
                        class="date-separator flex justify-center my-3"
                        :data-label="msg.date"
                    >
                        <span class="px-3 py-1 bg-gray-300 rounded-full text-xs">
                            {{ formatDateLabel(msg.date) }}
                        </span>
                    </div>

                    <!-- 2. Tarjeta del Anuncio (FUERA del separador de fecha) -->
                    <div v-if="msg.referral_data" class="flex justify-start my-1">
                        <div class="max-w-[70%]">
                            <AdReferralCard :referral="msg.referral_data" />
                        </div>
                    </div>

                    <!-- 3. Burbuja del mensaje -->
                    <div :class="['flex', msg.from === 'agent' ? 'justify-end' : 'justify-start']">
                        <div :id="'msg-' + msg.id" :class="['relative group max-w-[70%] rounded-lg px-4 py-2 text-sm', msg.from === 'agent' ? 'bg-blue-500 text-white' : 'bg-white text-gray-800 shadow']">
                            <button @click="openForwardModal(msg)"
                                    class="absolute top-1 right-1 text-xs text-gray-400 hover:text-gray-600 hidden group-hover:block z-10">
                                🔁
                            </button>
                            <!-- Botón responder (esquina inferior derecha) -->
                            <button v-if="msg.from === 'contact' && !msg.eliminado"
                                    @click="startReply(msg)"
                                    class="absolute bottom-1 right-1 text-xs text-gray-400 hover:text-green-500 opacity-0 group-hover:opacity-100 transition">
                                ↩️
                            </button>
                            <div v-if="msg.reply_to"
                                :id="'ref-msg-' + msg.reply_to.id"
                                class="mb-1 px-2 py-1 rounded border-l-4 text-xs cursor-pointer opacity-90 hover:opacity-100"
                                :class="msg.from === 'agent' ? 'bg-blue-400/60 border-white' : 'bg-gray-100 border-green-500'"
                                @click="scrollToMessage(msg.reply_to.id)">
                                <p class="font-semibold" :class="msg.from === 'agent' ? 'text-white' : 'text-green-600'">
                                    {{ msg.reply_to.from === 'agent' ? 'Tú' : 'Cliente' }}
                                </p>
                                <p class="truncate" :class="msg.from === 'agent' ? 'text-white/90' : 'text-gray-600'">
                                    {{ msg.reply_to.body }}
                                </p>
                            </div>
                            <p v-if="msg.body" style="white-space: pre-wrap; word-break: break-word;">
                                <template v-for="(part, i) in parseMessage(msg.body)" :key="i">
                                    <a v-if="part.isUrl" :href="part.text" target="_blank" rel="noopener noreferrer"
                                       class="underline" :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">{{ part.text }}</a>
                                    <span v-else>{{ part.text }}</span>
                                </template>
                            </p>

                            <div v-for="(url, i) in (msg.urls || [])" :key="'url-'+i" class="mt-2">
                                <LinkPreview :url="url" :is-agent="msg.from === 'agent'" />
                            </div>

                            <!-- Audio -->
                            <div v-if="msg.tipo === 'audio' && msg.attachment?.url" class="mt-1">
                                <audio controls class="max-w-full h-8">
                                    <source :src="msg.attachment.url" :type="msg.attachment.mime_type">
                                </audio>
                                <button @click="transcribirAudio(msg)"
                                        class="text-xs text-blue-600 hover:underline mt-1">
                                    🎤 Transcribir
                                </button>
                                <p v-if="msg.transcripcion" class="text-xs italic text-gray-600 mt-1">
                                    "{{ msg.transcripcion }}"
                                </p>
                            </div>

                            <!-- Imagen -->
                            <div v-if="msg.tipo === 'image' && msg.attachment?.url" class="mt-1">
                                <a :href="msg.attachment.url" target="_blank">
                                    <img :src="msg.attachment.url" class="max-w-full rounded max-h-60 object-cover cursor-pointer" />
                                </a>
                            </div>

                            <!-- Video -->
                            <div v-if="msg.tipo === 'video' && msg.attachment?.url" class="mt-1">
                                <video controls class="max-w-full rounded max-h-60"><source :src="msg.attachment.url" :type="msg.attachment.mime_type"></video>
                            </div>

                            <!-- Documento -->
                            <div v-if="msg.tipo === 'document' && msg.attachment?.url" class="mt-2">
                                <a :href="msg.attachment.url" target="_blank" 
                                class="block rounded-xl border overflow-hidden shadow-sm hover:shadow-md transition-shadow duration-200 bg-white max-w-[280px]"
                                :class="msg.from === 'agent' ? 'border-blue-300' : 'border-gray-200'">
                                    <!-- Vista previa si es PDF o imagen -->
                                    <div v-if="msg.attachment.mime_type === 'application/pdf'" class="bg-gray-100 h-32 flex items-center justify-center">
                                        <iframe :src="msg.attachment.url" class="w-full h-full" frameborder="0" style="pointer-events: none;"></iframe>
                                    </div>
                                    <div v-else-if="msg.attachment.mime_type?.startsWith('image/')" class="h-32 bg-gray-100">
                                        <img :src="msg.attachment.url" class="w-full h-full object-cover" />
                                    </div>
                                    <!-- Icono genérico para otros documentos -->
                                    <div v-else class="h-32 bg-gray-100 flex flex-col items-center justify-center text-gray-500">
                                        <span class="text-5xl">📄</span>
                                        <span class="text-xs mt-1">{{ msg.attachment.mime_type || 'Documento' }}</span>
                                    </div>
                                    <!-- Nombre del archivo y botón de descarga -->
                                    <div class="p-3">
                                        <p class="text-sm font-medium text-gray-900 truncate">{{ msg.attachment.filename || 'Documento' }}</p>
                                        <div class="flex items-center justify-between mt-1">
                                            <span class="text-xs text-gray-500">{{ msg.attachment.mime_type || '' }}</span>
                                            <span class="text-xs text-blue-600 hover:text-blue-800 font-medium">Descargar</span>
                                        </div>
                                    </div>
                                </a>
                            </div>

                            <!-- Sticker -->
                            <div v-if="msg.tipo === 'sticker' && msg.attachment?.url" class="mt-1 relative group cursor-pointer">
                                <img :src="msg.attachment.url" class="max-w-[120px] max-h-[120px]" />
                                <button @click="toggleFavoriteFromChat(msg.attachment.ruta)"
                                        class="absolute top-1 right-1 bg-white bg-opacity-80 rounded-full px-1.5 py-0.5 text-xs hidden group-hover:block"
                                        :class="isFavorited(msg.attachment.ruta) ? 'text-yellow-500' : 'text-gray-400'">
                                    ⭐
                                </button>
                            </div>

                            <!-- Ubicación -->
                            <div v-if="msg.tipo === 'location' && msg.location" class="mt-2">
                                <a :href="googleMapsUrl(msg.location)" target="_blank" class="block">
                                    <div class="w-full max-w-[300px] h-[150px] rounded-lg border border-gray-300 overflow-hidden bg-gray-100">
                                        <img v-if="!mapImageError[msg.id]"
                                            :src="staticMapUrl(msg.location)"
                                            alt="Mapa de ubicación"
                                            class="w-full h-full object-cover hover:opacity-90 transition"
                                            loading="lazy"
                                            @error="mapImageError[msg.id] = true" />
                                        <div v-else class="w-full h-full flex flex-col items-center justify-center text-gray-500">
                                            <span class="text-4xl">🗺️</span>
                                            <span class="text-xs mt-1">Mapa no disponible</span>
                                        </div>
                                    </div>
                                </a>
                                <div class="mt-1">
                                    <p v-if="msg.location.nombre_lugar" class="text-xs font-semibold">
                                        📍 {{ msg.location.nombre_lugar }}
                                    </p>
                                    <p v-if="msg.location.direccion_lugar" class="text-xs opacity-70">
                                        {{ msg.location.direccion_lugar }}
                                    </p>
                                </div>
                                <a :href="googleMapsUrl(msg.location)" target="_blank"
                                class="text-xs underline mt-1 inline-block"
                                :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                    Abrir en Google Maps ↗
                                </a>
                            </div>

                            <span class="text-xs opacity-70 block mt-1">{{ msg.time }}</span>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Barra de envío -->
            <div class="bg-white border-t px-4 pt-3 pb-6 sm:pb-4 shrink-0">
                <!-- Indicador de cita -->
                <div v-if="replyTo" class="bg-gray-200 rounded-t-lg px-3 py-2 text-xs flex items-center justify-between">
                    <div class="flex-1 min-w-0">
                        <p class="text-gray-500 font-medium">Respondiendo a {{ replyTo.from === 'contact' ? 'cliente' : 'agente' }}:</p>
                        <p class="text-gray-600 truncate">"{{ replyTo.body }}"</p>
                    </div>
                    <button @click="cancelReply" class="text-gray-500 hover:text-red-500 text-lg leading-none ml-2">&times;</button>
                </div>
                <div class="relative w-full">
                    <CommandPopup
                        v-if="form.message.startsWith('/')"
                        :searchText="form.message"
                        :conversationId="conversation.id"
                        @close="form.message = ''; showCommands = false"
                        @sending="(val) => isSendingCommand = val"
                    />
                    <form @submit.prevent="sendMessage" class="flex items-center space-x-2">
                        <!-- Botón multimedia -->
                        <button type="button" @click="openMediaModal"
                                class="text-gray-500 hover:text-gray-700 text-xl p-1">📎</button>
                        
                        <!-- Campo de texto -->
                        <textarea
                            v-model="form.message"
                            ref="textareaRef"
                            @keydown.enter.exact="handleEnter"
                            @input="autoResize"
                            placeholder="Escribe un mensaje..."
                            rows="1"
                            class="flex-1 min-w-0 border px-4 py-2 focus:outline-none focus:ring focus:border-blue-300 text-sm resize-none overflow-y-auto"
                            style="max-height: 120px;"
                        ></textarea>

                        <!-- Botón grabar audio -->
                        <template v-if="!isRecording">
                            <button type="button" @click="startRecording"
                                    class="text-gray-500 hover:text-gray-700 text-xl p-1">🎤</button>
                        </template>
                        <template v-else>
                            <span class="text-red-500 font-mono text-sm">{{ formatTime(recordingTime) }}</span>
                            <button v-if="!isPaused" type="button" @click="pauseRecording"
                                    class="text-yellow-500 hover:text-yellow-700 text-lg p-1">⏸️</button>
                            <button v-else type="button" @click="resumeRecording"
                                    class="text-green-500 hover:text-green-700 text-lg p-1">▶️</button>
                            <button type="button" @click="stopRecording"
                                    class="text-red-500 hover:text-red-700 text-xl p-1">⏹️</button>
                        </template>
                        
                        <!-- Enviar -->
                        <button type="submit" :disabled="form.processing"
                                class="bg-blue-500 text-white px-6 py-2 rounded-full hover:bg-blue-600 disabled:opacity-50 text-sm">Enviar</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Modal Multimedia -->
        <div v-if="showMediaModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-lg max-h-[80vh] overflow-y-auto">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold">Adjuntar archivo</h3>
                    <button @click="closeMediaModal" class="text-gray-500 hover:text-gray-700 text-xl">&times;</button>
                </div>
                
                <!-- Pestañas -->
                <div class="flex space-x-2 mb-4 border-b pb-2">
                    <button @click="mediaTab = 'upload'" :class="mediaTab === 'upload' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-3 py-1 text-sm font-medium">Subir</button>
                    <button @click="mediaTab = 'camera'; startCamera()" :class="mediaTab === 'camera' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-3 py-1 text-sm font-medium">Cámara</button>
                    <button @click="mediaTab = 'gallery'; loadGallery()" :class="mediaTab === 'gallery' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-3 py-1 text-sm font-medium">Galería</button>
                    <button @click="mediaTab = 'stickers'; loadFavorites()" :class="mediaTab === 'stickers' ? 'border-b-2 border-blue-500 text-blue-600' : 'text-gray-500'"
                            class="px-3 py-1 text-sm font-medium">Stickers</button>
                </div>

                <!-- Contenido de pestañas -->
                <div v-if="mediaTab === 'upload'" class="text-center py-8">
                    <label class="cursor-pointer bg-blue-50 hover:bg-blue-100 border-2 border-dashed border-blue-300 rounded-lg p-8 block">
                        <span class="text-4xl">📁</span>
                        <p class="mt-2 text-sm text-gray-600">Click para subir archivo</p>
                        <input type="file" @change="handleFileUpload" class="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx" />
                    </label>
                </div>

                <div v-if="mediaTab === 'camera'" class="text-center">
                    <div class="flex justify-center gap-2 mb-3">
                        <button @click="cameraMode = 'photo'"
                                :class="cameraMode === 'photo' ? 'bg-blue-500 text-white' : 'bg-gray-200 text-gray-700'"
                                class="px-4 py-1 rounded-full text-sm font-medium transition">
                            📷 Foto
                        </button>
                        <button @click="cameraMode = 'video'"
                                :class="cameraMode === 'video' ? 'bg-blue-500 text-white' : 'bg-gray-200 text-gray-700'"
                                class="px-4 py-1 rounded-full text-sm font-medium transition">
                            🎬 Video
                        </button>
                    </div>

                    <video ref="videoRef" autoplay playsinline muted
                        class="w-full rounded-lg bg-black"></video>
                    <canvas ref="canvasRef" class="hidden"></canvas>

                    <div v-if="cameraMode === 'photo'" class="flex justify-center gap-2 mt-3">
                        <button @click="toggleCamera"
                                class="bg-gray-200 hover:bg-gray-300 text-gray-700 px-4 py-2 rounded-full text-sm">
                            🔄 Voltear
                        </button>
                        <button @click="takePhoto"
                                class="bg-blue-500 text-white px-4 py-2 rounded-full text-sm">
                            📷 Tomar foto
                        </button>
                    </div>

                    <div v-if="cameraMode === 'video'" class="mt-3">
                        <div v-if="!isRecordingVideo" class="flex justify-center gap-2">
                            <button @click="toggleCamera"
                                    class="bg-gray-200 hover:bg-gray-300 text-gray-700 px-4 py-2 rounded-full text-sm">
                                🔄 Voltear
                            </button>
                            <button @click="startVideoRecording"
                                    class="bg-red-500 text-white px-6 py-2 rounded-full text-sm font-bold animate-pulse">
                                ⏺️ Grabar
                            </button>
                        </div>
                        <div v-else class="flex items-center justify-center gap-3">
                            <span class="text-red-500 font-mono text-lg">{{ formatTime(videoRecordingTime) }}</span>
                            <button @click="stopVideoRecording"
                                    class="bg-gray-800 text-white px-6 py-2 rounded-full text-sm font-bold">
                                ⏹️ Detener
                            </button>
                        </div>
                    </div>
                </div>

                <div v-if="mediaTab === 'gallery'">
                    <div class="flex space-x-2 mb-2">
                        <button @click="galleryType = 'image'; loadGallery()" :class="galleryType === 'image' ? 'bg-blue-500 text-white' : 'bg-gray-200'"
                                class="px-3 py-1 rounded-full text-xs">📷 Imágenes</button>
                        <button @click="galleryType = 'video'; loadGallery()" :class="galleryType === 'video' ? 'bg-blue-500 text-white' : 'bg-gray-200'"
                                class="px-3 py-1 rounded-full text-xs">🎬 Videos</button>
                        <button @click="galleryType = 'sticker'; loadGallery()" :class="galleryType === 'sticker' ? 'bg-blue-500 text-white' : 'bg-gray-200'"
                                class="px-3 py-1 rounded-full text-xs">🌟 Stickers</button>
                    </div>
                    <div class="grid grid-cols-3 gap-2">
                        <div v-for="file in galleryFiles" :key="file.id" class="relative group cursor-pointer" @click="sendFromGallery(file)">
                            <img v-if="file.tipo === 'image' || file.tipo === 'sticker'" :src="file.url" class="w-full h-24 object-cover rounded" />
                            <video v-else-if="file.tipo === 'video'" :src="file.url" class="w-full h-24 object-cover rounded"></video>
                            <button @click.stop="toggleFavorite(file)"
                                    :class="['absolute top-1 right-1 text-xs px-1 rounded', favoriteStickers.some(s => s.ruta === file.ruta) ? 'text-yellow-500' : 'text-gray-400']">⭐</button>
                        </div>
                    </div>
                </div>

                <div v-if="mediaTab === 'stickers'" class="grid grid-cols-4 gap-2">
                    <div v-for="sticker in favoriteStickers" :key="sticker.id"
                         class="cursor-pointer hover:bg-gray-100 p-1 rounded" @click="sendFromGallery({ url: sticker.url, tipo: 'sticker' })">
                        <img :src="sticker.url" class="w-full h-20 object-contain" />
                    </div>
                    <div v-if="favoriteStickers.length === 0" class="col-span-4 text-center text-gray-500 py-8">
                        No hay stickers favoritos. Ve a Galería y marca stickers con ⭐
                    </div>
                </div>
            </div>
        </div>

        <!-- Modal de reenvío -->
        <div v-if="showForwardModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-md">
                <h3 class="text-lg font-semibold mb-4">Reenviar mensaje</h3>
                <p class="text-sm text-gray-600 mb-2">Selecciona los contactos destino:</p>
                
                <input v-model="forwardSearch" type="text" placeholder="Buscar contacto..."
                    class="w-full border rounded px-3 py-2 mb-2" />

                <div class="max-h-40 overflow-y-auto border rounded mb-4">
                    <div v-for="contact in forwardResults" :key="contact.id"
                        @click="toggleContact(contact)"
                        :class="['p-2 cursor-pointer hover:bg-gray-100 flex items-center', selectedContacts.some(c => c.id === contact.id) ? 'bg-blue-50' : '']">
                        <input type="checkbox" :checked="selectedContacts.some(c => c.id === contact.id)" class="mr-2" />
                        <span>{{ contact.nombre_whatsapp || contact.whatsapp_id }}</span>
                    </div>
                </div>

                <div v-if="selectedContacts.length" class="mb-2 text-sm text-gray-600">
                    {{ selectedContacts.length }} contacto(s) seleccionado(s)
                </div>

                <div class="flex justify-end gap-2">
                    <button @click="closeForwardModal" class="px-4 py-2 bg-gray-200 rounded">Cancelar</button>
                    <button @click="sendForward" class="px-4 py-2 bg-blue-500 text-white rounded"
                            :disabled="selectedContacts.length === 0">Reenviar</button>
                </div>
            </div>
        </div>

        <!-- Modal Etiquetas -->
        <div v-if="showTagModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50">
            <div class="bg-white rounded-lg p-6 w-full max-w-md max-h-[80vh] overflow-y-auto">
                <div class="flex justify-between items-center mb-4">
                    <h3 class="text-lg font-semibold">Etiquetas del contacto</h3>
                    <button @click="closeTagModal" class="text-gray-500 hover:text-gray-700 text-xl">&times;</button>
                </div>
                <div class="space-y-2 mb-4">
                    <div v-for="tag in allTags" :key="tag.id" @click="toggleTag(tag.id)"
                         :class="['flex items-center space-x-3 p-2 rounded cursor-pointer', selectedTagIds.includes(tag.id) ? 'bg-blue-50' : 'hover:bg-gray-50']">
                        <input type="checkbox" :checked="selectedTagIds.includes(tag.id)" class="rounded" />
                        <span class="h-3 w-3 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                        <span class="text-sm">{{ tag.nombre }}</span>
                    </div>
                </div>
                <div class="border-t pt-4">
                    <button v-if="!showNewTagForm" @click="showNewTagForm = true" class="text-blue-600 text-sm hover:underline">+ Crear nueva etiqueta</button>
                    <div v-else class="space-y-3">
                        <input v-model="newTagName" type="text" placeholder="Nombre" class="w-full border rounded px-3 py-2 text-sm" />
                        <div class="flex flex-wrap gap-2">
                            <button v-for="c in colorOptions" :key="c" @click="newTagColor = c"
                                    :class="['h-6 w-6 rounded-full border-2', newTagColor === c ? 'border-gray-900' : 'border-gray-300']"
                                    :style="{ backgroundColor: c }"></button>
                        </div>
                        <div class="flex space-x-2">
                            <button @click="createNewTag" class="bg-green-500 text-white px-3 py-1 rounded text-sm">Crear</button>
                            <button @click="showNewTagForm = false" class="bg-gray-200 px-3 py-1 rounded text-sm">Cancelar</button>
                        </div>
                    </div>
                </div>
                <div class="flex justify-end space-x-2 mt-4 border-t pt-4">
                    <button @click="closeTagModal" class="px-4 py-2 text-sm bg-gray-200 rounded">Cancelar</button>
                    <button @click="saveTags" class="px-4 py-2 text-sm bg-blue-500 text-white rounded">Guardar</button>
                </div>
            </div>
        </div>

        <!-- Modal de vista previa y leyenda -->
        <div v-if="mediaPreview.show" class="fixed inset-0 bg-black bg-opacity-70 flex items-center justify-center z-50 p-4">
            <div class="bg-white rounded-xl shadow-2xl w-full max-w-md overflow-hidden">
                <div class="bg-gray-100 flex flex-col items-center justify-center h-64 p-4">
                    <template v-if="mediaPreview.file">
                        <img v-if="mediaPreview.tipo === 'image'"
                            :src="getFilePreviewUrl(mediaPreview.file)"
                            class="max-h-full max-w-full object-contain rounded" />
                        <video v-else-if="mediaPreview.tipo === 'video'"
                            :src="getFilePreviewUrl(mediaPreview.file)" controls
                            class="max-h-full max-w-full rounded"></video>
                        <div v-else class="text-center">
                            <span class="text-6xl">{{ getFileIcon(mediaPreview.file.name) }}</span>
                            <p class="mt-2 text-sm font-medium text-gray-700 truncate max-w-[200px]">{{ mediaPreview.file.name }}</p>
                            <p class="text-xs text-gray-500 mt-1">{{ formatFileSize(mediaPreview.file.size) }}</p>
                        </div>
                    </template>
                    <template v-else-if="mediaPreview.url && mediaPreview.tipo === 'image'">
                        <img :src="mediaPreview.url"
                            class="max-h-full max-w-full object-contain rounded" />
                    </template>
                    <template v-else-if="mediaPreview.url && mediaPreview.tipo === 'video'">
                        <video :src="getFilePreviewUrl(mediaPreview.file)" controls
                            class="max-h-full max-w-full rounded"></video>
                    </template>
                    <template v-else-if="mediaPreview.url">
                        <div class="text-center">
                            <span class="text-6xl">{{ getFileIcon(mediaPreview.url) }}</span>
                            <p class="mt-2 text-sm font-medium text-gray-700 truncate max-w-[200px]">{{ getFileNameFromUrl(mediaPreview.url) }}</p>
                        </div>
                    </template>
                </div>

                <div class="p-4">
                    <textarea v-model="mediaPreview.caption"
                              placeholder="Añade una leyenda..."
                              rows="2"
                              class="w-full border rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-300 resize-none"></textarea>
                </div>

                <div class="flex justify-end gap-2 px-4 pb-4">
                    <button @click="cancelMediaPreview"
                            class="px-4 py-2 text-sm bg-gray-200 rounded-lg hover:bg-gray-300">
                        Cancelar
                    </button>
                    <button @click="sendMediaWithCaption"
                            class="px-4 py-2 text-sm bg-blue-500 text-white rounded-lg hover:bg-blue-600">
                        Enviar
                    </button>
                </div>
            </div>
        </div>

    </AuthenticatedLayout>
</template>