<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

/**
 * Mapa de OpenStreetMap con paradas numeradas, la base y el repartidor.
 * stops: [{ id, lat, lng, number, label, approximate, done, color }]
 * courier: { lat, lng, label } · depot: { lat, lng }
 */
const props = defineProps({
    stops: { type: Array, default: () => [] },
    courier: { type: Object, default: null },
    depot: { type: Object, default: null },
    route: { type: Boolean, default: true }, // une las paradas en orden
    height: { type: String, default: '20rem' },
});
const emit = defineEmits(['select']);

const el = ref(null);
let map = null;
let layer = null;

const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

function stopIcon(stop) {
    const color = stop.done ? '#94a3b8' : stop.color || '#2563eb';
    // Ubicación aproximada (centro del distrito): borde punteado.
    const border = stop.approximate ? 'border:2px dashed #f59e0b' : 'border:2px solid #fff';
    return L.divIcon({
        className: '',
        html: `<span style="display:flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:9999px;background:${color};${border};color:#fff;font:600 12px/1 system-ui;box-shadow:0 1px 3px rgba(0,0,0,.35)">${esc(stop.number ?? '')}</span>`,
        iconSize: [26, 26],
        iconAnchor: [13, 13],
    });
}
const courierIcon = L.divIcon({
    className: '',
    html: '<span style="display:block;width:18px;height:18px;border-radius:9999px;background:#16a34a;border:3px solid #fff;box-shadow:0 0 0 4px rgba(22,163,74,.3)"></span>',
    iconSize: [18, 18],
    iconAnchor: [9, 9],
});
const depotIcon = L.divIcon({
    className: '',
    html: '<span style="display:flex;align-items:center;justify-content:center;width:24px;height:24px;border-radius:6px;background:#0f172a;color:#fff;font:600 11px/1 system-ui;border:2px solid #fff">B</span>',
    iconSize: [24, 24],
    iconAnchor: [12, 12],
});

function draw(fit = false) {
    if (!map) return;
    layer.clearLayers();
    const points = [];
    const valid = props.stops.filter((s) => Number.isFinite(+s.lat) && Number.isFinite(+s.lng));

    if (props.depot) {
        L.marker([props.depot.lat, props.depot.lng], { icon: depotIcon, title: 'Base de reparto' }).addTo(layer);
        points.push([props.depot.lat, props.depot.lng]);
    }
    if (props.route && valid.length > 1) {
        const line = [...(props.depot ? [[props.depot.lat, props.depot.lng]] : []), ...valid.filter((s) => !s.done).map((s) => [+s.lat, +s.lng])];
        if (line.length > 1) L.polyline(line, { color: '#2563eb', weight: 2, opacity: 0.5, dashArray: '6 6' }).addTo(layer);
    }
    valid.forEach((stop) => {
        const marker = L.marker([+stop.lat, +stop.lng], { icon: stopIcon(stop), title: stop.label || '' }).addTo(layer);
        marker.bindPopup(`<strong>${esc(stop.number ? stop.number + '. ' : '')}${esc(stop.label)}</strong>${stop.detail ? '<br>' + esc(stop.detail) : ''}${stop.approximate ? '<br><em>Ubicación aproximada (centro del distrito)</em>' : ''}`);
        marker.on('click', () => emit('select', stop));
        points.push([+stop.lat, +stop.lng]);
    });
    if (props.courier && Number.isFinite(+props.courier.lat)) {
        L.marker([+props.courier.lat, +props.courier.lng], { icon: courierIcon, title: props.courier.label || 'Repartidor', zIndexOffset: 1000 })
            .addTo(layer)
            .bindPopup(esc(props.courier.label || 'Repartidor'));
        points.push([+props.courier.lat, +props.courier.lng]);
    }
    if (fit) {
        if (points.length > 1) map.fitBounds(points, { padding: [30, 30], maxZoom: 16 });
        else if (points.length === 1) map.setView(points[0], 15);
    }
}

onMounted(() => {
    map = L.map(el.value, { zoomControl: true, attributionControl: true }).setView([-12.0464, -77.0428], 12);
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }).addTo(map);
    layer = L.layerGroup().addTo(map);
    draw(true);
});
// Las paradas cambian de forma: se reencuadra. El repartidor se mueve: solo se redibuja.
watch(() => props.stops.map((s) => `${s.id}:${s.lat}:${s.lng}:${s.number}:${s.done}`).join('|'), () => draw(true));
watch(() => [props.courier?.lat, props.courier?.lng], () => draw(false));
onBeforeUnmount(() => {
    map?.remove();
    map = null;
});

defineExpose({ invalidate: () => map?.invalidateSize() });
</script>

<template>
    <div ref="el" class="z-0 w-full overflow-hidden rounded-lg border border-line" :style="{ height }" role="region" aria-label="Mapa de reparto" />
</template>
