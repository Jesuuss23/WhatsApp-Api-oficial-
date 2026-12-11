<script setup>
import { computed, onBeforeUnmount, ref, shallowRef } from 'vue';
import axios from 'axios';
import { Ear, EarOff, Headphones, Loader2, Mic, MicOff, MonitorUp, MonitorX, PhoneOff, Volume2, VolumeX } from 'lucide-vue-next';
import { matchWake, wordCount } from '@/lib/wakeWord';
import echo from '@/echo';
import { UiAlert, UiBadge, UiButton, UiCard } from '@/Components/ui';

/**
 * Sala de voz de una auditoría (LiveKit): audio, pantalla compartida, botón
 * «Preguntar» para el supervisor y respuestas del asistente leídas en voz alta
 * en el navegador de cada participante.
 */
const props = defineProps({
    auditId: { type: Number, required: true },
    thread: { type: String, default: '' },
    configured: { type: Boolean, default: false },
    canAsk: { type: Boolean, default: false },
    canDictate: { type: Boolean, default: false },
    assistantName: { type: String, default: 'Jesy' },
});
const emit = defineEmits(['answer', 'asking', 'closed']);

const state = ref('idle'); // idle | connecting | connected | error
const error = ref('');
const room = shallowRef(null);
const people = ref([]);
const micOn = ref(true);
const sharing = ref(false);
const screen = shallowRef(null); // { track, name }
const screenEl = ref(null);
const needsAudioClick = ref(false);
const speakAloud = ref(localStorage.getItem('audit-room-speak') !== '0');
const audioBox = ref(null);

// ——— Conexión ———
// LiveKit se descarga solo al entrar a la sala, para que la página abra rápido.
let RoomEvent = null;
let Track = null;

async function join() {
    state.value = 'connecting';
    error.value = '';
    try {
        const [{ data }, lk] = await Promise.all([axios.post(route('audits.room.token', props.auditId)), import('livekit-client')]);
        ({ RoomEvent, Track } = lk);
        const r = new lk.Room({
            adaptiveStream: true,
            dynacast: true,
            audioCaptureDefaults: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
        });
        bind(r);
        await r.connect(data.url, data.token);
        room.value = r;
        await r.localParticipant.setMicrophoneEnabled(true).catch(() => {
            micOn.value = false;
            error.value = 'No se pudo usar el micrófono. Puedes escuchar, pero no hablar.';
        });
        await r.startAudio().catch(() => {});
        needsAudioClick.value = !r.canPlaybackAudio;
        state.value = 'connected';
        listen();
        refresh();
    } catch (e) {
        state.value = 'error';
        error.value = e?.response?.data?.message || 'No se pudo entrar a la sala de voz. Revisa la conexión e inténtalo otra vez.';
    }
}

function leave() {
    room.value?.disconnect();
}

function bind(r) {
    r.on(RoomEvent.ParticipantConnected, refresh)
        .on(RoomEvent.ParticipantDisconnected, refresh)
        .on(RoomEvent.ActiveSpeakersChanged, refresh)
        .on(RoomEvent.TrackMuted, refresh)
        .on(RoomEvent.TrackUnmuted, refresh)
        .on(RoomEvent.LocalTrackPublished, (pub) => {
            if (pub.source === Track.Source.ScreenShare) showScreen(pub.track, 'Tu pantalla');
            if (pub.kind === Track.Kind.Audio && pub.source === Track.Source.Microphone) mixAdd(pub.track);
            refresh();
        })
        .on(RoomEvent.LocalTrackUnpublished, (pub) => {
            if (pub.source === Track.Source.ScreenShare) hideScreen(pub.track);
            refresh();
        })
        .on(RoomEvent.TrackSubscribed, (track, pub, participant) => {
            if (track.kind === Track.Kind.Audio) {
                audioBox.value?.appendChild(track.attach());
                mixAdd(track);
            } else if (pub.source === Track.Source.ScreenShare) {
                showScreen(track, participant.name || participant.identity);
            }
            refresh();
        })
        .on(RoomEvent.TrackUnsubscribed, (track) => {
            track.detach().forEach((el) => el.remove());
            hideScreen(track);
            refresh();
        })
        .on(RoomEvent.AudioPlaybackStatusChanged, () => (needsAudioClick.value = !r.canPlaybackAudio))
        .on(RoomEvent.Disconnected, () => {
            room.value = null;
            screen.value = null;
            sharing.value = false;
            people.value = [];
            if (state.value === 'connected') state.value = 'idle';
            stopListening();
            stopWake();
        });
}

function refresh() {
    const r = room.value;
    if (!r) return;
    const all = [r.localParticipant, ...r.remoteParticipants.values()];
    people.value = all.map((p) => ({
        identity: p.identity,
        name: p.name || p.identity,
        local: p === r.localParticipant,
        speaking: p.isSpeaking,
        muted: !p.isMicrophoneEnabled,
        sharing: p.isScreenShareEnabled,
    }));
    micOn.value = r.localParticipant.isMicrophoneEnabled;
    sharing.value = r.localParticipant.isScreenShareEnabled;
}

async function toggleMic() {
    if (!room.value) return;
    await room.value.localParticipant.setMicrophoneEnabled(!micOn.value).catch(() => {});
    refresh();
}

async function toggleScreen() {
    if (!room.value) return;
    try {
        await room.value.localParticipant.setScreenShareEnabled(!sharing.value, { audio: false });
    } catch {
        // La persona canceló el selector de pantalla.
    }
    refresh();
}

function showScreen(track, name) {
    screen.value = { track, name };
    requestAnimationFrame(() => screenEl.value && track.attach(screenEl.value));
}
function hideScreen(track) {
    if (screen.value?.track === track) {
        track.detach();
        screen.value = null;
    }
}

async function enableAudio() {
    await room.value?.startAudio();
    needsAudioClick.value = !room.value?.canPlaybackAudio;
}

// ——— Respuestas del asistente para toda la sala ———
let channel = null;
const spoken = new Set();

function listen() {
    if (channel) return;
    channel = echo.private(`audit.${props.auditId}`);
    channel.listen('.room.answer', (e) => {
        emit('answer', e);
        speak(e);
    });
    channel.listen('.room.closed', () => {
        leave();
        emit('closed');
    });
}
function stopListening() {
    if (!channel) return;
    echo.leave(`audit.${props.auditId}`);
    channel = null;
}

function toggleSpeak() {
    speakAloud.value = !speakAloud.value;
    localStorage.setItem('audit-room-speak', speakAloud.value ? '1' : '0');
    if (!speakAloud.value) window.speechSynthesis?.cancel();
}

/** Lee la respuesta con la voz del navegador. Mientras habla se silencia el micrófono para que no rebote a los demás. */
function speak(item) {
    if (!item?.id || spoken.has(item.id)) return;
    spoken.add(item.id);
    if (!speakAloud.value || item.status !== 'ok' || !window.speechSynthesis) return;
    const text = String(item.answer || '').replace(/\*\*/g, '').replace(/[#*_`>|]/g, ' ').replace(/\s+/g, ' ').trim();
    if (!text) return;
    const u = new SpeechSynthesisUtterance(text);
    u.lang = 'es-PE';
    const voices = window.speechSynthesis.getVoices();
    u.voice = voices.find((v) => v.lang === 'es-PE') || voices.find((v) => v.lang?.startsWith('es-4')) || voices.find((v) => v.lang?.startsWith('es')) || null;
    const lp = room.value?.localParticipant;
    const wasOn = !!lp?.isMicrophoneEnabled;
    const restore = () => wasOn && lp && room.value && lp.setMicrophoneEnabled(true).then(refresh).catch(() => {});
    u.onend = restore;
    u.onerror = restore;
    if (wasOn) lp.setMicrophoneEnabled(false).then(refresh).catch(() => {});
    window.speechSynthesis.speak(u);
}

// ——— Botón «Preguntar» (mantener presionado o barra espaciadora) ———
const pressing = ref(false);
const working = ref(false);
let recorder = null;
let chunks = [];
let started = 0;

function beep(freq = 880) {
    try {
        const ctx = new AudioContext();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = freq;
        gain.gain.value = 0.08;
        osc.connect(gain).connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.12);
        osc.onended = () => ctx.close();
    } catch {
        // Sin audio disponible: se pregunta igual.
    }
}

async function pressStart() {
    if (!props.canAsk || !props.canDictate || pressing.value || working.value) return;
    pressing.value = true;
    try {
        const stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
        if (!pressing.value) return stream.getTracks().forEach((t) => t.stop());
        recorder = new MediaRecorder(stream);
        chunks = [];
        recorder.ondataavailable = (e) => e.data.size && chunks.push(e.data);
        recorder.onstop = () => {
            stream.getTracks().forEach((t) => t.stop());
            send(new Blob(chunks, { type: recorder.mimeType || 'audio/webm' }));
        };
        window.speechSynthesis?.cancel();
        beep();
        started = Date.now();
        recorder.start();
    } catch {
        pressing.value = false;
        error.value = 'No se pudo usar el micrófono para preguntar.';
    }
}

function pressEnd() {
    if (!pressing.value) return;
    pressing.value = false;
    if (recorder && recorder.state !== 'inactive') {
        beep(660);
        recorder.stop();
    }
}

async function send(blob) {
    if (Date.now() - started < 600 || blob.size < 1500) return; // un toque sin pregunta
    working.value = true;
    error.value = '';
    try {
        const form = new FormData();
        form.append('audio', blob, 'pregunta.' + (blob.type.includes('mp4') ? 'mp4' : 'webm'));
        const { data: t } = await axios.post(route('audit.transcribe'), form);
        await askText(t.text);
    } catch (e) {
        error.value = e?.response?.data?.message || 'No se pudo procesar la pregunta.';
    } finally {
        working.value = false;
    }
}

async function askText(text) {
    working.value = true;
    error.value = '';
    try {
        emit('asking', text);
        const { data } = await axios.post(route('audit.ask'), { question: text, thread: props.thread, audit_id: props.auditId });
        emit('answer', data);
        speak(data);
    } catch (e) {
        error.value = e?.response?.data?.message || 'No se pudo procesar la pregunta.';
    } finally {
        working.value = false;
    }
}

// ——— Palabra clave «Oye <nombre>» (opcional, solo en el navegador del supervisor) ———
// Usa el reconocimiento de voz del navegador (Chrome y Edge lo procesan en servidores de Google o Microsoft).
// Solo se envía a la IA lo que se dice después de la palabra clave.
const Recognition = typeof window !== 'undefined' ? window.SpeechRecognition || window.webkitSpeechRecognition : null;
const wakeSupported = !!Recognition;
const wakeOn = ref(false);
const awaiting = ref(false); // escuchó «Oye Jesy» y espera la pregunta
let recognizer = null;
let awaitTimer = null;
let restarts = 0;

function toggleWake() {
    if (wakeOn.value) return stopWake();
    if (!localStorage.getItem('audit-wake-ok') && !confirm(`Mientras esté activo, este navegador escuchará para detectar «Oye ${props.assistantName}». El reconocimiento de voz del navegador procesa el audio en los servidores de Google (Chrome) o Microsoft (Edge). A la IA del CRM solo llega la pregunta que hagas después de la palabra clave.`)) return;
    localStorage.setItem('audit-wake-ok', '1');
    wakeOn.value = true;
    restarts = 0;
    startRecognizer();
}

function startRecognizer() {
    if (!wakeOn.value || recognizer) return;
    const r = new Recognition();
    r.lang = 'es-PE';
    r.continuous = true;
    r.interimResults = true;
    r.onresult = onSpeech;
    r.onerror = (e) => {
        if (e.error === 'not-allowed' || e.error === 'service-not-allowed') {
            error.value = 'El navegador no permitió usar el micrófono para la palabra clave.';
            stopWake();
        }
    };
    r.onend = () => {
        recognizer = null;
        // El navegador corta la escucha cada cierto tiempo: se reanuda sola mientras esté activa.
        if (wakeOn.value && restarts++ < 500) setTimeout(startRecognizer, 300);
    };
    recognizer = r;
    try {
        r.start();
    } catch {
        recognizer = null;
    }
}

function stopWake() {
    wakeOn.value = false;
    awaiting.value = false;
    clearTimeout(awaitTimer);
    const r = recognizer;
    recognizer = null;
    r?.abort();
}

function onSpeech(event) {
    if (pressing.value || working.value) return;
    for (let i = event.resultIndex; i < event.results.length; i++) {
        const result = event.results[i];
        const text = result[0]?.transcript || '';
        const hit = matchWake(text, props.assistantName);

        if (!result.isFinal) {
            if (hit && !awaiting.value) wakeHeard();
            continue;
        }
        if (hit && wordCount(hit.rest) >= 2) {
            done();
            askText(hit.rest);
        } else if (hit) {
            wakeHeard();
        } else if (awaiting.value && wordCount(text) >= 2) {
            done();
            askText(text.trim());
        }
    }
}

function wakeHeard() {
    if (!awaiting.value) {
        window.speechSynthesis?.cancel();
        beep();
    }
    awaiting.value = true;
    clearTimeout(awaitTimer);
    awaitTimer = setTimeout(() => (awaiting.value = false), 8000);
}

function done() {
    awaiting.value = false;
    clearTimeout(awaitTimer);
}

const typing = (el) => el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
function onKeyDown(e) {
    if (e.code !== 'Space' || e.repeat || typing(e.target) || state.value !== 'connected') return;
    e.preventDefault();
    pressStart();
}
function onKeyUp(e) {
    if (e.code !== 'Space' || typing(e.target)) return;
    e.preventDefault();
    pressEnd();
}
if (props.canAsk) {
    window.addEventListener('keydown', onKeyDown);
    window.addEventListener('keyup', onKeyUp);
}

// ——— Mezcla para grabar la reunión (micrófono propio + todo lo que se escucha) ———
let mix = null;

function mixAdd(track) {
    if (!mix || !track?.mediaStreamTrack || mix.sources.has(track.mediaStreamTrack.id)) return;
    const src = mix.ctx.createMediaStreamSource(new MediaStream([track.mediaStreamTrack]));
    src.connect(mix.dest);
    mix.sources.set(track.mediaStreamTrack.id, src);
}

/** Devuelve el audio de toda la sala para grabarlo, o null si no está conectado. */
function recordingStream() {
    const r = room.value;
    if (!r) return null;
    const ctx = new AudioContext();
    mix = { ctx, dest: ctx.createMediaStreamDestination(), sources: new Map() };
    const mic = r.localParticipant.getTrackPublication(Track.Source.Microphone)?.track;
    if (mic) mixAdd(mic);
    r.remoteParticipants.forEach((p) => p.audioTrackPublications.forEach((pub) => pub.track && mixAdd(pub.track)));
    return mix.dest.stream;
}
function stopRecordingStream() {
    mix?.sources.forEach((s) => s.disconnect());
    mix?.ctx.close();
    mix = null;
}

const connected = computed(() => state.value === 'connected');
defineExpose({ connected, recordingStream, stopRecordingStream });

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeyDown);
    window.removeEventListener('keyup', onKeyUp);
    window.speechSynthesis?.cancel();
    stopWake();
    stopRecordingStream();
    leave();
    stopListening();
});
</script>

<template>
    <UiCard title="Sala de voz" :padded="false">
        <template #actions>
            <UiBadge v-if="connected" tone="success" dot>{{ people.length }} en la sala</UiBadge>
        </template>

        <div class="space-y-3 p-4">
            <UiAlert v-if="!configured" tone="info">
                La sala de voz no está configurada. Agrega <code>LIVEKIT_URL</code>, <code>LIVEKIT_API_KEY</code> y <code>LIVEKIT_API_SECRET</code> al <code>.env</code> (ver README).
            </UiAlert>
            <UiAlert v-if="error" tone="danger">{{ error }}</UiAlert>
            <UiAlert v-if="needsAudioClick" tone="warning">
                El navegador bloqueó el audio. <button type="button" class="ui-link" @click="enableAudio">Activar sonido</button>
            </UiAlert>

            <template v-if="configured && !connected">
                <p class="text-sm text-fg-muted">Entra para hablar con el equipo y compartir pantalla. El asistente no escucha la reunión: solo responde cuando el supervisor pregunta.</p>
                <UiButton variant="primary" :icon="Headphones" :loading="state === 'connecting'" @click="join">Entrar a la sala</UiButton>
            </template>

            <template v-if="connected">
                <div v-if="screen" class="overflow-hidden rounded-xl border border-line bg-black">
                    <video ref="screenEl" autoplay playsinline muted class="max-h-[60vh] w-full object-contain" />
                    <p class="bg-subtle px-3 py-1 text-2xs text-fg-muted">Pantalla de {{ screen.name }}</p>
                </div>

                <ul class="flex flex-wrap gap-2">
                    <li v-for="p in people" :key="p.identity"
                        :class="['flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs transition', p.speaking ? 'border-success bg-success/10 text-fg' : 'border-line text-fg-muted']">
                        <component :is="p.muted ? MicOff : Mic" :class="['h-3.5 w-3.5', p.muted ? 'text-danger' : p.speaking ? 'text-success' : '']" />
                        {{ p.name }}<span v-if="p.local" class="text-fg-subtle">(tú)</span>
                        <MonitorUp v-if="p.sharing" class="h-3.5 w-3.5 text-primary" />
                    </li>
                </ul>

                <div class="flex flex-wrap items-center gap-2">
                    <UiButton size="sm" :variant="micOn ? 'soft' : 'danger-soft'" :icon="micOn ? Mic : MicOff" @click="toggleMic">{{ micOn ? 'Silenciar' : 'Activar micrófono' }}</UiButton>
                    <UiButton size="sm" variant="ghost" :icon="sharing ? MonitorX : MonitorUp" @click="toggleScreen">{{ sharing ? 'Dejar de compartir' : 'Compartir pantalla' }}</UiButton>
                    <UiButton size="sm" variant="ghost" :icon="speakAloud ? Volume2 : VolumeX" @click="toggleSpeak">{{ speakAloud ? 'Leer respuestas' : 'Respuestas en silencio' }}</UiButton>
                    <UiButton size="sm" variant="danger-soft" :icon="PhoneOff" @click="leave">Salir</UiButton>
                </div>

                <div v-if="canAsk" class="rounded-xl border border-dashed border-line p-3">
                    <button type="button" :disabled="!canDictate || working"
                        :class="['flex w-full select-none items-center justify-center gap-2 rounded-lg px-4 py-3 text-sm font-semibold transition disabled:opacity-50',
                            pressing ? 'bg-danger text-white' : 'bg-primary text-primary-fg hover:opacity-90']"
                        @pointerdown.prevent="pressStart" @pointerup="pressEnd" @pointerleave="pressEnd" @pointercancel="pressEnd">
                        <Loader2 v-if="working" class="h-4 w-4 animate-spin" />
                        <Mic v-else class="h-4 w-4" />
                        {{ working ? 'Revisando…' : pressing ? 'Escuchando… suelta para preguntar' : 'Mantén presionado para preguntar' }}
                    </button>
                    <p class="mt-1.5 text-center text-2xs text-fg-subtle">
                        {{ canDictate ? 'También puedes mantener la barra espaciadora. La respuesta se lee en voz alta para toda la sala.' : 'Para preguntar hablando falta una llave de OpenAI, Groq o Gemini en Ajustes de IA. Puedes escribir la pregunta en el asistente.' }}
                    </p>
                    <div v-if="wakeSupported" class="mt-2 flex flex-wrap items-center justify-center gap-2 border-t border-line pt-2">
                        <UiButton size="xs" :variant="wakeOn ? 'soft' : 'ghost'" :icon="wakeOn ? Ear : EarOff" @click="toggleWake">
                            {{ wakeOn ? `«Oye ${assistantName}» activo` : `Activar «Oye ${assistantName}»` }}
                        </UiButton>
                        <UiBadge v-if="awaiting" tone="info" dot>Te escucho…</UiBadge>
                        <span v-else-if="wakeOn" class="text-2xs text-fg-subtle">Di «Oye {{ assistantName }}» y tu pregunta.</span>
                    </div>
                </div>
            </template>
            <div ref="audioBox" class="hidden" />
        </div>
    </UiCard>
</template>
