<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, useForm, Link, router } from '@inertiajs/vue3';
import { ref, watch, nextTick, onMounted, reactive, computed } from 'vue';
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
    conversations: {
        type: Array,
        default: () => [],
    },
});

// Búsqueda / filtro para la lista de conversaciones de la columna lateral (estilo WhatsApp Web)
const searchQuery = ref('');
const filteredConversations = computed(() => {
    if (!searchQuery.value) return props.conversations;
    return props.conversations.filter(c =>
        (c.contact_name || '').toLowerCase().includes(searchQuery.value.toLowerCase())
    );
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
        <!-- 💡 LAYOUT TIPO WHATSAPP WEB: grilla de 12 columnas (lista de chats + conversación). En móvil, fixed inset-0 z-50 oculta el layout base y la columna izquierda se oculta para que el chat ocupe toda la pantalla. -->
        <div class="fixed inset-0 z-50 bg-gray-900 md:relative md:inset-auto md:z-auto md:h-[calc(100vh-4rem)] flex w-full overflow-hidden shadow-xl md:border-t border-gray-800">

            <div class="w-full h-full grid grid-cols-12 divide-x divide-gray-800">

                <!-- ========================================== -->
                <!-- COLUMNA IZQUIERDA: LISTA DE CHATS          -->
                <!-- ========================================== -->
                <div class="hidden md:flex md:col-span-4 lg:col-span-3 flex-col bg-gray-950 h-full border-r border-gray-800/80">

                    <!-- Header lista -->
                    <div class="p-3.5 bg-gray-900 border-b border-gray-800 flex justify-between items-center shrink-0">
                        <h2 class="font-bold text-sm text-gray-100 flex items-center gap-2">
                            <span>💬</span> Conversaciones
                        </h2>
                        <Link :href="route('chat.index')" class="text-xs text-blue-400 hover:underline">
                            Ver todos
                        </Link>
                    </div>

                    <!-- Buscador -->
                    <div class="p-2.5 bg-gray-950 border-b border-gray-800/60 shrink-0">
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Buscar conversación..."
                            class="w-full bg-gray-900 border border-gray-800 text-xs text-gray-200 rounded-xl px-3 py-2 focus:outline-none focus:ring-1 focus:ring-red-500 focus:border-red-500 placeholder-gray-500"
                        />
                    </div>

                    <!-- Lista de conversaciones -->
                    <div class="flex-1 overflow-y-auto divide-y divide-gray-900">
                        <Link
                            v-for="chat in filteredConversations"
                            :key="chat.id"
                            :href="route('chat.show', chat.id)"
                            :class="[
                                'flex items-center gap-3 p-3 transition-all relative block',
                                chat.id === conversation.id ? 'bg-gray-800/90 border-l-4 border-red-500' : 'hover:bg-gray-900/60'
                            ]"
                        >
                            <!-- Avatar -->
                            <div class="h-10 w-10 rounded-full bg-gradient-to-tr from-red-600 to-rose-500 text-white font-bold flex items-center justify-center text-xs shadow-md flex-shrink-0">
                                {{ chat.contact_name ? chat.contact_name.charAt(0).toUpperCase() : 'C' }}
                            </div>

                            <!-- Info Chat -->
                            <div class="flex-1 min-w-0">
                                <div class="flex justify-between items-baseline">
                                    <h4 class="font-bold text-xs text-gray-200 truncate">
                                        {{ chat.contact_name }}
                                    </h4>
                                </div>
                                <p class="text-[11px] text-gray-400 truncate mt-0.5">
                                    {{ chat.last_message }}
                                </p>
                            </div>

                            <!-- Badge de No Leídos (Estilo WhatsApp) -->
                            <div v-if="chat.unread_count > 0" class="flex-shrink-0">
                                <span class="bg-emerald-500 text-gray-950 text-[10px] font-extrabold px-1.5 py-0.5 rounded-full">
                                    {{ chat.unread_count }}
                                </span>
                            </div>
                        </Link>

                        <div v-if="filteredConversations.length === 0" class="text-center text-gray-500 text-xs py-8 px-4">
                            No hay conversaciones.
                        </div>
                    </div>

                </div>

                <!-- ========================================== -->
                <!-- COLUMNA DERECHA: TU CHAT ACTUAL             -->
                <!-- ========================================== -->
                <div class="col-span-12 md:col-span-8 lg:col-span-9 flex flex-col h-full bg-white relative overflow-hidden">
            
            <!-- ENCABEZADO SUPERIOR OPTIMIZADO -->
            <div class="bg-white border-b border-gray-200 px-3 py-2 flex flex-col gap-2 shrink-0 z-20 shadow-2xs">
                
                <!-- Fila 1: Volver, Nombre, IA, Template y Pedido -->
                <div class="flex items-center justify-between gap-1.5">
                    
                    <!-- Botón Volver + Nombre -->
                    <div class="flex items-center space-x-1.5 min-w-0 flex-1">
                        <Link :href="route('chat.index')" class="p-1 text-gray-600 hover:text-blue-600 md:hidden rounded-lg hover:bg-gray-100 flex-shrink-0">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M15 19l-7-7 7-7" />
                            </svg>
                        </Link>
                        
                        <div class="min-w-0 flex-1">
                            <h2 class="text-base font-bold text-gray-900 truncate leading-tight">
                                {{ conversation.contact_name }}
                            </h2>
                            <!-- Tags resumidos en móvil -->
                            <div class="flex flex-wrap gap-1 mt-0.5 md:hidden">
                                <span v-for="(tag, i) in (contactTags || []).slice(0, 2)" :key="i"
                                    class="px-1.5 py-0.2 rounded-md text-[9px] font-bold text-white truncate max-w-[65px]"
                                    :style="{ backgroundColor: tag.color_hex }">{{ tag.nombre }}</span>
                                <span v-if="(contactTags || []).length > 2"
                                    class="px-1.5 py-0.2 rounded-md text-[9px] font-medium bg-gray-200 text-gray-600">+{{ contactTags.length - 2 }}</span>
                            </div>
                        </div>
                    </div>

                    <!-- Botones de Acción (Sin deformaciones) -->
                    <div class="flex items-center gap-1.5 flex-shrink-0">
                        
                        <!-- Toggle IA limpio -->
                        <div class="flex items-center gap-1 bg-gray-100 px-2 py-1 rounded-xl border border-gray-200 flex-shrink-0">
                            <span class="text-[10px] font-bold text-gray-700">IA</span>
                            <button 
                                type="button" 
                                @click="toggleAi"
                                :class="[
                                    'w-8 h-4 rounded-full p-0.5 transition-colors duration-200 ease-in-out flex items-center',
                                    isBotOn ? 'bg-indigo-600' : 'bg-gray-300'
                                ]">
                                <div :class="[
                                    'w-3 h-3 rounded-full bg-white shadow-md transform transition-transform duration-200 ease-in-out',
                                    isBotOn ? 'translate-x-4' : 'translate-x-0'
                                ]"></div>
                            </button>
                        </div>

                        <!-- Template -->
                        <button @click="showTemplateModal = true" 
                                class="bg-amber-500 hover:bg-amber-600 text-white p-1.5 sm:px-2.5 sm:py-1 rounded-xl text-xs font-bold transition flex items-center gap-1 shadow-2xs flex-shrink-0">
                            <span>📩</span>
                            <span class="hidden sm:inline">Template</span>
                        </button>

                        <!-- Pedido -->
                        <button 
                            @click="isOrderModalOpen = true" 
                            class="bg-emerald-600 hover:bg-emerald-700 text-white font-bold p-1.5 sm:px-2.5 sm:py-1 rounded-xl text-xs flex items-center gap-1 shadow-2xs transition flex-shrink-0"
                        >
                            <span>🛍️</span>
                            <span class="hidden sm:inline">Pedido</span>
                        </button>
                    </div>
                </div>

                <!-- Fila 2: Etiquetas -->
                <div class="flex items-center justify-between pt-1 border-t border-gray-100 text-xs">
                    <div class="hidden md:flex flex-wrap gap-1">
                        <span v-for="tag in (contactTags || [])" :key="tag.id"
                            class="px-2 py-0.5 rounded-md text-xs font-medium text-white shadow-2xs"
                            :style="{ backgroundColor: tag.color_hex }">{{ tag.nombre }}</span>
                    </div>

                    <button @click="openTagModal" class="text-blue-600 hover:text-blue-800 font-bold text-xs flex items-center gap-1 bg-blue-50 px-2 py-0.5 rounded-lg ml-auto">
                        🏷️ <span>Gestionar Etiquetas</span>
                    </button>
                </div>

                <!-- Modales de componentes de la barra -->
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

            <!-- Indicador Flotante de Fecha -->
            <Transition
                enter-active-class="transition-opacity duration-200"
                leave-active-class="transition-opacity duration-500"
                enter-from-class="opacity-0"
                leave-to-class="opacity-0"
            >
                <div
                    v-if="showFloatingDate"
                    class="absolute top-20 left-1/2 -translate-x-1/2 z-50
                        bg-gray-800/90 text-white text-[11px] font-medium tracking-wide
                        px-3 py-1 rounded-full shadow-md pointer-events-none backdrop-blur-xs">
                    {{ floatingDate }}
                </div>
            </Transition>

            <!-- Área de Mensajes -->
            <div ref="chatContainer" class="flex-1 overflow-y-auto p-3 sm:p-4 space-y-3 bg-[#e5ddd5]/40 min-h-0">
                <template v-for="(msg, index) in messages" :key="msg.id">
                    
                    <!-- 1. Separador de fecha -->
                    <div
                        v-if="index === 0 || msg.date !== messages[index - 1].date"
                        class="date-separator flex justify-center my-3"
                        :data-label="msg.date"
                    >
                        <span class="px-3 py-1 bg-white/90 shadow-2xs border border-gray-200 text-gray-600 rounded-lg text-[11px] font-medium">
                            {{ formatDateLabel(msg.date) }}
                        </span>
                    </div>

                    <!-- 2. Tarjeta del Anuncio -->
                    <div v-if="msg.referral_data" class="flex justify-start my-1">
                        <div class="max-w-[85%] sm:max-w-[70%]">
                            <AdReferralCard :referral="msg.referral_data" />
                        </div>
                    </div>

                    <!-- 3. Burbuja del mensaje -->
                    <div :class="['flex', msg.from === 'agent' ? 'justify-end' : 'justify-start']">
                        <div :id="'msg-' + msg.id" 
                            :class="[
                                'relative group max-w-[85%] sm:max-w-[70%] rounded-2xl px-3.5 py-2 text-sm shadow-2xs border',
                                msg.from === 'agent' 
                                    ? 'bg-blue-600 text-white rounded-tr-xs border-blue-500' 
                                    : 'bg-white text-gray-800 rounded-tl-xs border-gray-200/80'
                            ]">
                            
                            <!-- Acciones rápidas de mensaje -->
                            <div class="absolute top-1 right-1 flex items-center space-x-1 opacity-0 group-hover:opacity-100 transition-opacity bg-black/10 rounded-lg px-1 z-10">
                                <button @click="openForwardModal(msg)" class="p-1 text-xs hover:scale-110 transition" title="Reenviar">
                                    🔁
                                </button>
                                <button v-if="msg.from === 'contact' && !msg.eliminado" @click="startReply(msg)" class="p-1 text-xs hover:scale-110 transition" title="Responder">
                                    ↩️
                                </button>
                            </div>

                            <!-- Cita / Reply to -->
                            <div v-if="msg.reply_to"
                                :id="'ref-msg-' + msg.reply_to.id"
                                class="mb-1.5 px-2.5 py-1.5 rounded-lg border-l-4 text-xs cursor-pointer opacity-95 hover:opacity-100 transition-opacity"
                                :class="msg.from === 'agent' ? 'bg-blue-700/50 border-white text-white' : 'bg-gray-100 border-emerald-500 text-gray-800'"
                                @click="scrollToMessage(msg.reply_to.id)">
                                <p class="font-bold text-[11px]" :class="msg.from === 'agent' ? 'text-white' : 'text-emerald-700'">
                                    {{ msg.reply_to.from === 'agent' ? 'Tú' : 'Cliente' }}
                                </p>
                                <p class="truncate text-[11px]">
                                    {{ msg.reply_to.body }}
                                </p>
                            </div>

                            <!-- Cuerpo del Texto -->
                            <p v-if="msg.body" class="leading-relaxed break-words whitespace-pre-wrap">
                                <template v-for="(part, i) in parseMessage(msg.body)" :key="i">
                                    <a v-if="part.isUrl" :href="part.text" target="_blank" rel="noopener noreferrer"
                                       class="underline font-medium" :class="msg.from === 'agent' ? 'text-blue-100 hover:text-white' : 'text-blue-600 hover:text-blue-800'">{{ part.text }}</a>
                                    <span v-else>{{ part.text }}</span>
                                </template>
                            </p>

                            <!-- Previsualización de URLs -->
                            <div v-for="(url, i) in (msg.urls || [])" :key="'url-'+i" class="mt-2">
                                <LinkPreview :url="url" :is-agent="msg.from === 'agent'" />
                            </div>

                            <!-- Audio -->
                            <div v-if="msg.tipo === 'audio' && msg.attachment?.url" class="mt-1 space-y-1">
                                <audio controls class="max-w-full h-9 rounded-lg">
                                    <source :src="msg.attachment.url" :type="msg.attachment.mime_type">
                                </audio>
                                <div class="flex items-center justify-between">
                                    <button @click="transcribirAudio(msg)"
                                            class="text-[11px] font-semibold hover:underline inline-flex items-center gap-1"
                                            :class="msg.from === 'agent' ? 'text-blue-100' : 'text-blue-600'">
                                        🎤 Transcribir audio
                                    </button>
                                </div>
                                <p v-if="msg.transcripcion" class="text-xs italic p-2 rounded bg-black/5 text-gray-700 mt-1 border-l-2 border-amber-400">
                                    "{{ msg.transcripcion }}"
                                </p>
                            </div>

                            <!-- Imagen -->
                            <div v-if="msg.tipo === 'image' && msg.attachment?.url" class="mt-1.5 overflow-hidden rounded-xl border border-black/5">
                                <a :href="msg.attachment.url" target="_blank">
                                    <img :src="msg.attachment.url" class="max-w-full rounded-xl max-h-72 object-cover hover:scale-101 transition-transform" />
                                </a>
                            </div>

                            <!-- Video -->
                            <div v-if="msg.tipo === 'video' && msg.attachment?.url" class="mt-1.5 overflow-hidden rounded-xl border border-black/5">
                                <video controls class="max-w-full rounded-xl max-h-72"><source :src="msg.attachment.url" :type="msg.attachment.mime_type"></video>
                            </div>

                            <!-- Documento -->
                            <div v-if="msg.tipo === 'document' && msg.attachment?.url" class="mt-2">
                                <a :href="msg.attachment.url" target="_blank" 
                                class="block rounded-xl border overflow-hidden shadow-xs hover:shadow-md transition-shadow bg-white max-w-[280px]"
                                :class="msg.from === 'agent' ? 'border-blue-300' : 'border-gray-200'">
                                    <div v-if="msg.attachment.mime_type === 'application/pdf'" class="bg-gray-100 h-28 flex items-center justify-center">
                                        <iframe :src="msg.attachment.url" class="w-full h-full" frameborder="0" style="pointer-events: none;"></iframe>
                                    </div>
                                    <div v-else-if="msg.attachment.mime_type?.startsWith('image/')" class="h-28 bg-gray-100">
                                        <img :src="msg.attachment.url" class="w-full h-full object-cover" />
                                    </div>
                                    <div v-else class="h-28 bg-gray-100 flex flex-col items-center justify-center text-gray-500">
                                        <span class="text-4xl">📄</span>
                                        <span class="text-[10px] uppercase font-bold mt-1 text-gray-400">{{ msg.attachment.mime_type || 'Documento' }}</span>
                                    </div>
                                    <div class="p-2.5">
                                        <p class="text-xs font-semibold text-gray-900 truncate">{{ msg.attachment.filename || 'Documento' }}</p>
                                        <div class="flex items-center justify-between mt-1">
                                            <span class="text-[10px] text-gray-400">PDF / Archivo</span>
                                            <span class="text-xs text-blue-600 font-bold">Descargar</span>
                                        </div>
                                    </div>
                                </a>
                            </div>

                            <!-- Sticker -->
                            <div v-if="msg.tipo === 'sticker' && msg.attachment?.url" class="mt-1 relative group cursor-pointer inline-block">
                                <img :src="msg.attachment.url" class="max-w-[130px] max-h-[130px]" />
                                <button @click="toggleFavoriteFromChat(msg.attachment.ruta)"
                                        class="absolute top-1 right-1 bg-white/90 backdrop-blur-xs rounded-full p-1 text-xs shadow-xs hidden group-hover:block"
                                        :class="isFavorited(msg.attachment.ruta) ? 'text-amber-500' : 'text-gray-400'">
                                    ⭐
                                </button>
                            </div>

                            <!-- Ubicación -->
                            <div v-if="msg.tipo === 'location' && msg.location" class="mt-2">
                                <a :href="googleMapsUrl(msg.location)" target="_blank" class="block">
                                    <div class="w-full max-w-[280px] h-[140px] rounded-xl border border-gray-200 overflow-hidden bg-gray-100">
                                        <img v-if="!mapImageError[msg.id]"
                                            :src="staticMapUrl(msg.location)"
                                            alt="Mapa de ubicación"
                                            class="w-full h-full object-cover hover:opacity-90 transition"
                                            loading="lazy"
                                            @error="mapImageError[msg.id] = true" />
                                        <div v-else class="w-full h-full flex flex-col items-center justify-center text-gray-500">
                                            <span class="text-3xl">🗺️</span>
                                            <span class="text-xs mt-1">Mapa no disponible</span>
                                        </div>
                                    </div>
                                </a>
                                <div class="mt-1.5">
                                    <p v-if="msg.location.nombre_lugar" class="text-xs font-bold">
                                        📍 {{ msg.location.nombre_lugar }}
                                    </p>
                                    <p v-if="msg.location.direccion_lugar" class="text-[11px] opacity-80">
                                        {{ msg.location.direccion_lugar }}
                                    </p>
                                </div>
                                <a :href="googleMapsUrl(msg.location)" target="_blank"
                                class="text-[11px] font-bold underline mt-1 inline-block"
                                :class="msg.from === 'agent' ? 'text-white' : 'text-blue-600'">
                                    Abrir en Google Maps ↗
                                </a>
                            </div>

                            <!-- Hora del mensaje -->
                            <span class="text-[10px] opacity-75 block text-right mt-1 font-medium">
                                {{ msg.time }}
                            </span>
                        </div>
                    </div>
                </template>
            </div>

            <!-- BARRA DE ENVÍO INFERIOR -->
            <div class="bg-white border-t border-gray-200 px-2 py-2 sm:px-3 shrink-0">
                
                <!-- Indicador Cita -->
                <div v-if="replyTo" class="bg-gray-100 rounded-t-xl px-3 py-1.5 text-xs flex items-center justify-between border-l-4 border-blue-500 mb-1.5">
                    <div class="flex-1 min-w-0 pr-2">
                        <p class="text-blue-600 font-bold text-[10px]">Respondiendo a {{ replyTo.from === 'contact' ? 'cliente' : 'agente' }}</p>
                        <p class="text-gray-600 truncate text-[11px]">"{{ replyTo.body }}"</p>
                    </div>
                    <button @click="cancelReply" class="text-gray-400 hover:text-red-500 text-base leading-none p-1">&times;</button>
                </div>

                <div class="relative w-full">
                    <CommandPopup
                        v-if="form.message.startsWith('/')"
                        :searchText="form.message"
                        :conversationId="conversation.id"
                        @close="form.message = ''; showCommands = false"
                        @sending="(val) => isSendingCommand = val"
                    />
                    
                    <form @submit.prevent="sendMessage" class="flex items-center gap-1.5">
                        
                        <!-- Adjuntar -->
                        <button type="button" @click="openMediaModal"
                                class="text-gray-500 hover:text-blue-600 p-1.5 rounded-full hover:bg-gray-100 transition-colors flex-shrink-0">
                            <span class="text-lg">📎</span>
                        </button>
                        
                        <!-- Textarea adaptado -->
                        <textarea
                            v-model="form.message"
                            ref="textareaRef"
                            :disabled="form.processing"
                            @keydown.enter.exact="handleEnter"
                            @input="autoResize"
                            placeholder="Escribe un mensaje..."
                            rows="1"
                            class="flex-1 min-w-0 border border-gray-200 rounded-2xl px-3 py-2 focus:outline-none focus:ring-2 focus:ring-blue-500/25 text-sm resize-none overflow-y-auto bg-gray-50/50 disabled:opacity-60 disabled:bg-gray-100"
                            style="max-height: 90px;"
                        ></textarea>

                        <!-- Micrófono / Grabación -->
                        <template v-if="!isRecording">
                            <button type="button" @click="startRecording"
                                    class="text-gray-500 hover:text-blue-600 p-1.5 rounded-full hover:bg-gray-100 transition-colors flex-shrink-0">
                                <span class="text-lg">🎤</span>
                            </button>
                        </template>

                        <template v-else>
                            <div class="flex items-center gap-1 bg-red-50 px-2 py-1 rounded-xl border border-red-200 flex-shrink-0">
                                <span class="text-red-600 font-mono text-xs font-bold">{{ formatTime(recordingTime) }}</span>
                                <button v-if="!isPaused" type="button" @click="pauseRecording" class="p-0.5 text-amber-600 text-xs">⏸️</button>
                                <button v-else type="button" @click="resumeRecording" class="p-0.5 text-emerald-600 text-xs">▶️</button>
                                <button type="button" @click="stopRecording" class="p-0.5 text-red-600 text-xs">⏹️</button>
                            </div>
                        </template>

                        <!-- Botón Enviar -->
                        <button type="submit" :disabled="form.processing || !form.message.trim()"
                                class="bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white px-3.5 py-2 rounded-xl disabled:opacity-50 text-xs font-bold shadow-xs transition-all flex-shrink-0 flex items-center gap-1">
                            <span v-if="form.processing" class="animate-spin text-[10px]">⏳</span>
                            <span>{{ form.processing ? 'Enviando...' : 'Enviar' }}</span>
                        </button>
                    </form>
                </div>
            </div>

            <!-- Modal Multimedia -->
            <div v-if="showMediaModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3 sm:p-4">
                <div class="bg-white rounded-2xl p-5 w-full max-w-lg max-h-[85vh] overflow-y-auto shadow-2xl">
                    <div class="flex justify-between items-center mb-3 border-b pb-2">
                        <h3 class="text-base font-bold text-gray-900">Adjuntar archivo</h3>
                        <button @click="closeMediaModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                    </div>
                    
                    <div class="flex space-x-2 mb-4 border-b pb-2 overflow-x-auto text-xs font-bold">
                        <button @click="mediaTab = 'upload'" :class="mediaTab === 'upload' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'" class="pb-1">Subir</button>
                        <button @click="mediaTab = 'camera'; startCamera()" :class="mediaTab === 'camera' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'" class="pb-1">Cámara</button>
                        <button @click="mediaTab = 'gallery'; loadGallery()" :class="mediaTab === 'gallery' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'" class="pb-1">Galería</button>
                        <button @click="mediaTab = 'stickers'; loadFavorites()" :class="mediaTab === 'stickers' ? 'border-b-2 border-blue-600 text-blue-600' : 'text-gray-500'" class="pb-1">Stickers</button>
                    </div>

                    <div v-if="mediaTab === 'upload'" class="text-center py-6">
                        <label class="cursor-pointer bg-blue-50/50 hover:bg-blue-50 border-2 border-dashed border-blue-300 rounded-2xl p-6 block transition-colors">
                            <span class="text-4xl">📁</span>
                            <p class="mt-2 text-xs font-semibold text-gray-600">Click para seleccionar archivo</p>
                            <input type="file" @change="handleFileUpload" class="hidden" accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx" />
                        </label>
                    </div>

                    <div v-if="mediaTab === 'camera'" class="text-center">
                        <div class="flex justify-center gap-2 mb-3">
                            <button @click="cameraMode = 'photo'" :class="cameraMode === 'photo' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700'" class="px-3 py-1 rounded-lg text-xs font-bold">📷 Foto</button>
                            <button @click="cameraMode = 'video'" :class="cameraMode === 'video' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-700'" class="px-3 py-1 rounded-lg text-xs font-bold">🎬 Video</button>
                        </div>
                        <video ref="videoRef" autoplay playsinline muted class="w-full rounded-xl bg-black max-h-56 object-cover"></video>
                        <canvas ref="canvasRef" class="hidden"></canvas>

                        <div v-if="cameraMode === 'photo'" class="flex justify-center gap-2 mt-3">
                            <button @click="toggleCamera" class="bg-gray-100 text-gray-700 px-3 py-1.5 rounded-xl text-xs font-bold">🔄 Voltear</button>
                            <button @click="takePhoto" class="bg-blue-600 text-white px-4 py-1.5 rounded-xl text-xs font-bold">📷 Tomar Foto</button>
                        </div>

                        <div v-if="cameraMode === 'video'" class="mt-3">
                            <div v-if="!isRecordingVideo" class="flex justify-center gap-2">
                                <button @click="toggleCamera" class="bg-gray-100 text-gray-700 px-3 py-1.5 rounded-xl text-xs font-bold">🔄 Voltear</button>
                                <button @click="startVideoRecording" class="bg-red-600 text-white px-5 py-1.5 rounded-xl text-xs font-bold animate-pulse">⏺️ Grabar</button>
                            </div>
                            <div v-else class="flex items-center justify-center gap-3">
                                <span class="text-red-600 font-mono text-sm font-bold">{{ formatTime(videoRecordingTime) }}</span>
                                <button @click="stopVideoRecording" class="bg-gray-900 text-white px-4 py-1.5 rounded-xl text-xs font-bold">⏹️ Detener</button>
                            </div>
                        </div>
                    </div>

                    <div v-if="mediaTab === 'gallery'">
                        <div class="flex space-x-1.5 mb-2">
                            <button @click="galleryType = 'image'; loadGallery()" :class="galleryType === 'image' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600'" class="px-2.5 py-1 rounded-lg text-xs font-semibold">Imágenes</button>
                            <button @click="galleryType = 'video'; loadGallery()" :class="galleryType === 'video' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600'" class="px-2.5 py-1 rounded-lg text-xs font-semibold">Videos</button>
                            <button @click="galleryType = 'sticker'; loadGallery()" :class="galleryType === 'sticker' ? 'bg-blue-600 text-white' : 'bg-gray-100 text-gray-600'" class="px-2.5 py-1 rounded-lg text-xs font-semibold">Stickers</button>
                        </div>
                        <div class="grid grid-cols-3 gap-2 max-h-52 overflow-y-auto p-1">
                            <div v-for="file in galleryFiles" :key="file.id" class="relative group cursor-pointer rounded-lg overflow-hidden border" @click="sendFromGallery(file)">
                                <img v-if="file.tipo === 'image' || file.tipo === 'sticker'" :src="file.url" class="w-full h-20 object-cover" />
                                <video v-else-if="file.tipo === 'video'" :src="file.url" class="w-full h-20 object-cover"></video>
                                <button @click.stop="toggleFavorite(file)" :class="['absolute top-1 right-1 text-xs p-0.5 rounded bg-white/80', favoriteStickers.some(s => s.ruta === file.ruta) ? 'text-amber-500' : 'text-gray-400']">⭐</button>
                            </div>
                        </div>
                    </div>

                    <div v-if="mediaTab === 'stickers'" class="grid grid-cols-4 gap-2 max-h-52 overflow-y-auto p-1">
                        <div v-for="sticker in favoriteStickers" :key="sticker.id" class="cursor-pointer hover:bg-gray-50 p-1 rounded-lg border text-center" @click="sendFromGallery({ url: sticker.url, tipo: 'sticker' })">
                            <img :src="sticker.url" class="w-full h-16 object-contain" />
                        </div>
                        <div v-if="favoriteStickers.length === 0" class="col-span-4 text-center text-gray-400 text-xs py-6">
                            No tienes stickers marcados con ⭐
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal Reenvío -->
            <div v-if="showForwardModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3">
                <div class="bg-white rounded-2xl p-5 w-full max-w-md shadow-2xl">
                    <h3 class="text-base font-bold text-gray-900 mb-2">Reenviar mensaje</h3>
                    <input v-model="forwardSearch" type="text" placeholder="Buscar contacto..." class="w-full border rounded-xl px-3 py-2 text-xs mb-2 focus:ring-2 focus:ring-blue-500/20" />
                    
                    <div class="max-h-40 overflow-y-auto border rounded-xl divide-y mb-3">
                        <div v-for="contact in forwardResults" :key="contact.id" @click="toggleContact(contact)" :class="['p-2 cursor-pointer flex items-center text-xs', selectedContacts.some(c => c.id === contact.id) ? 'bg-blue-50 font-semibold' : '']">
                            <input type="checkbox" :checked="selectedContacts.some(c => c.id === contact.id)" class="mr-2 rounded text-blue-600" />
                            <span>{{ contact.nombre_whatsapp || contact.whatsapp_id }}</span>
                        </div>
                    </div>

                    <div class="flex justify-end gap-2">
                        <button @click="closeForwardModal" class="px-3.5 py-1.5 text-xs font-bold bg-gray-100 rounded-xl">Cancelar</button>
                        <button @click="sendForward" :disabled="selectedContacts.length === 0" class="px-3.5 py-1.5 text-xs font-bold bg-blue-600 text-white rounded-xl disabled:opacity-50">Reenviar</button>
                    </div>
                </div>
            </div>

            <!-- Modal Etiquetas -->
            <div v-if="showTagModal" class="fixed inset-0 bg-black/60 backdrop-blur-xs flex items-center justify-center z-50 p-3">
                <div class="bg-white rounded-2xl p-5 w-full max-w-md max-h-[80vh] overflow-y-auto shadow-2xl">
                    <div class="flex justify-between items-center mb-3 border-b pb-2">
                        <h3 class="text-base font-bold text-gray-900">Etiquetas del contacto</h3>
                        <button @click="closeTagModal" class="text-gray-400 hover:text-gray-700 text-xl font-bold">&times;</button>
                    </div>

                    <div class="space-y-1.5 mb-4">
                        <div v-for="tag in allTags" :key="tag.id" @click="toggleTag(tag.id)" :class="['flex items-center space-x-3 p-2 rounded-xl cursor-pointer text-xs font-medium', selectedTagIds.includes(tag.id) ? 'bg-blue-50' : 'hover:bg-gray-50']">
                            <input type="checkbox" :checked="selectedTagIds.includes(tag.id)" class="rounded text-blue-600" />
                            <span class="h-3 w-3 rounded-full" :style="{ backgroundColor: tag.color_hex }"></span>
                            <span>{{ tag.nombre }}</span>
                        </div>
                    </div>

                    <div class="border-t pt-3">
                        <button v-if="!showNewTagForm" @click="showNewTagForm = true" class="text-blue-600 text-xs font-bold hover:underline">+ Crear nueva etiqueta</button>
                        <div v-else class="space-y-2">
                            <input v-model="newTagName" type="text" placeholder="Nombre de etiqueta" class="w-full border rounded-xl px-3 py-1.5 text-xs" />
                            <div class="flex flex-wrap gap-1.5">
                                <button v-for="c in colorOptions" :key="c" @click="newTagColor = c" :class="['h-5 w-5 rounded-full border-2', newTagColor === c ? 'border-gray-900' : 'border-transparent']" :style="{ backgroundColor: c }"></button>
                            </div>
                            <div class="flex space-x-2 pt-1">
                                <button @click="createNewTag" class="bg-emerald-600 text-white px-3 py-1 rounded-lg text-xs font-bold">Crear</button>
                                <button @click="showNewTagForm = false" class="bg-gray-100 px-3 py-1 rounded-lg text-xs font-bold">Cancelar</button>
                            </div>
                        </div>
                    </div>

                    <div class="flex justify-end space-x-2 mt-4 border-t pt-3">
                        <button @click="closeTagModal" class="px-3.5 py-1.5 text-xs font-bold bg-gray-100 rounded-xl">Cancelar</button>
                        <button @click="saveTags" class="px-3.5 py-1.5 text-xs font-bold bg-blue-600 text-white rounded-xl">Guardar</button>
                    </div>
                </div>
            </div>

            <!-- Modal Vista Previa de Adjunto -->
            <div v-if="mediaPreview.show" class="fixed inset-0 bg-black/70 backdrop-blur-xs flex items-center justify-center z-50 p-3">
                <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
                    <div class="bg-gray-100 flex flex-col items-center justify-center h-56 p-3">
                        <template v-if="mediaPreview.file">
                            <img v-if="mediaPreview.tipo === 'image'" :src="getFilePreviewUrl(mediaPreview.file)" class="max-h-full max-w-full object-contain rounded-lg" />
                            <video v-else-if="mediaPreview.tipo === 'video'" :src="getFilePreviewUrl(mediaPreview.file)" controls class="max-h-full max-w-full rounded-lg"></video>
                            <div v-else class="text-center">
                                <span class="text-5xl">{{ getFileIcon(mediaPreview.file.name) }}</span>
                                <p class="mt-1 text-xs font-semibold text-gray-700 truncate max-w-[200px]">{{ mediaPreview.file.name }}</p>
                            </div>
                        </template>
                        <template v-else-if="mediaPreview.url && mediaPreview.tipo === 'image'">
                            <img :src="mediaPreview.url" class="max-h-full max-w-full object-contain rounded-lg" />
                        </template>
                        <template v-else-if="mediaPreview.url && mediaPreview.tipo === 'video'">
                            <video :src="getFilePreviewUrl(mediaPreview.file)" controls class="max-h-full max-w-full rounded-lg"></video>
                        </template>
                    </div>

                    <div class="p-3">
                        <textarea v-model="mediaPreview.caption" placeholder="Añade una leyenda..." rows="2" class="w-full border rounded-xl px-3 py-2 text-xs focus:ring-2 focus:ring-blue-500/20 resize-none bg-gray-50"></textarea>
                    </div>

                        <div class="flex justify-end gap-2 px-3 pb-3">
                        <button @click="cancelMediaPreview" :disabled="form.processing" class="px-3.5 py-1.5 text-xs font-bold bg-gray-100 rounded-xl disabled:opacity-50">Cancelar</button>
                        <button @click="sendMediaWithCaption" :disabled="form.processing" class="px-3.5 py-1.5 text-xs font-bold bg-blue-600 text-white rounded-xl disabled:opacity-50 flex items-center gap-1.5">
                            <span v-if="form.processing" class="animate-spin text-xs">⏳</span>
                            <span>{{ form.processing ? 'Enviando...' : 'Enviar' }}</span>
                        </button>
                    </div>
                </div>
            </div>

                </div>
                <!-- fin columna derecha -->

            </div>
            <!-- fin grilla de 12 columnas -->

        </div>
    </AuthenticatedLayout>
</template>