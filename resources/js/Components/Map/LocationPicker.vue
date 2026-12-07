<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

/**
 * Elegir el punto exacto de la entrega: se arrastra el pin o se toca el mapa.
 * v-model = { lat, lng }
 */
const model = defineModel({ type: Object, default: null });
const props = defineProps({
    height: { type: String, default: '18rem' },
    zoom: { type: Number, default: 16 },
});

const el = ref(null);
let map = null;
let marker = null;

const pinIcon = L.divIcon({
    className: '',
    html: '<span style="display:block;width:22px;height:22px;border-radius:50% 50% 50% 0;background:#dc2626;border:2px solid #fff;transform:rotate(-45deg);box-shadow:0 1px 4px rgba(0,0,0,.4)"></span>',
    iconSize: [22, 22],
    iconAnchor: [11, 22],
});

function place(latlng, pan = false) {
    const point = { lat: +latlng.lat.toFixed(7), lng: +latlng.lng.toFixed(7) };
    if (!marker) {
        marker = L.marker(latlng, { icon: pinIcon, draggable: true, autoPan: true }).addTo(map);
        marker.on('dragend', () => (model.value = { lat: +marker.getLatLng().lat.toFixed(7), lng: +marker.getLatLng().lng.toFixed(7) }));
    } else {
        marker.setLatLng(latlng);
    }
    if (pan) map.setView(latlng, Math.max(map.getZoom(), props.zoom));
    model.value = point;
}

onMounted(() => {
    const start = model.value ? [model.value.lat, model.value.lng] : [-12.0464, -77.0428];
    map = L.map(el.value).setView(start, model.value ? props.zoom : 12);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }).addTo(map);
    if (model.value) place(L.latLng(start));
    map.on('click', (e) => place(e.latlng));
    // Dentro de un modal el tamaño final llega después de abrir.
    setTimeout(() => map?.invalidateSize(), 200);
});
watch(model, (v) => {
    if (v && marker && (Math.abs(marker.getLatLng().lat - v.lat) > 1e-7 || Math.abs(marker.getLatLng().lng - v.lng) > 1e-7)) place(L.latLng(v.lat, v.lng), true);
    if (v && !marker && map) place(L.latLng(v.lat, v.lng), true);
});
onBeforeUnmount(() => {
    map?.remove();
    map = null;
});
</script>

<template>
    <div>
        <div ref="el" class="z-0 w-full overflow-hidden rounded-lg border border-line" :style="{ height }" role="application" aria-label="Mapa para marcar la entrega" />
        <p class="mt-1 text-2xs text-fg-subtle">Toca el mapa o arrastra el pin hasta la puerta del cliente.</p>
    </div>
</template>
