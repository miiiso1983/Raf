<script setup lang="ts">
import 'leaflet/dist/leaflet.css'
import L from 'leaflet'
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { inIraq, useI18n, type LatLng } from '@rafgo/web-core'

/** Map where the company drops a pin on the task's place, like the mobile app (ADR-064, ADR-070). */
const props = defineProps<{ center: LatLng | null }>()
const model = defineModel<LatLng | null>({ required: true })
const { t } = useI18n()
const el = ref<HTMLDivElement>()
const tilesFailed = ref(false)
const outside = ref(false)
const BAGHDAD: LatLng = { lat: 33.3152, lng: 44.3661 }
const pinIcon = L.divIcon({
  className: 'map-pin', iconSize: [36, 44], iconAnchor: [18, 43],
  html: '<svg viewBox="0 0 36 44" width="36" height="44" aria-hidden="true"><path d="M18 43C18 43 33 27 33 16.5A15 15 0 0 0 3 16.5C3 27 18 43 18 43Z" fill="#D92D20" stroke="#fff" stroke-width="2"/><circle cx="18" cy="16.5" r="5.5" fill="#fff"/></svg>',
})
let map: L.Map | undefined
let marker: L.Marker | undefined
let resize: ResizeObserver | undefined

function pick(p: L.LatLng) {
  const point = { lat: Number(p.lat.toFixed(6)), lng: Number(p.lng.toFixed(6)) }
  outside.value = !inIraq(point)
  if (outside.value) draw()   // a pin dragged abroad goes back
  else model.value = point
}
function draw() {
  if (!map) return
  if (!model.value) {
    marker?.remove()
    marker = undefined
  } else if (marker) {
    marker.setLatLng(model.value)
  } else {
    marker = L.marker(model.value, { icon: pinIcon, draggable: true, keyboard: false }).addTo(map)
    marker.on('dragend', () => pick(marker!.getLatLng()))
  }
}

onMounted(() => {
  const start = model.value ?? props.center ?? BAGHDAD
  map = L.map(el.value!, { center: start, zoom: model.value ? 16 : 11 })
  map.attributionControl.setPrefix(false)
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19, attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    // Our pages send no referrer, but OpenStreetMap refuses tiles without one. Only the site's origin is sent.
    referrerPolicy: 'strict-origin-when-cross-origin',
  }).on('tileerror', () => (tilesFailed.value = true)).on('tileload', () => (tilesFailed.value = false)).addTo(map)
  map.on('click', (e) => pick(e.latlng))
  draw()
  // The form keeps its steps mounted; a map that was hidden has to measure itself again.
  resize = new ResizeObserver(() => map?.invalidateSize())
  resize.observe(el.value!)
})
onBeforeUnmount(() => {
  resize?.disconnect()
  map?.remove()
  map = undefined
})
watch(model, (p) => {
  draw()
  if (p) {
    outside.value = false
    if (map && !map.getBounds().contains(p)) map.setView(p, 16)
  }
})
watch(() => props.center, (c) => {
  if (c && !model.value) map?.setView(c, 12)
})
</script>

<template>
  <div>
    <div ref="el" class="map" dir="ltr" role="application" :aria-label="t('map.label')" data-testid="map" />
    <p v-if="outside" class="rg-error" role="alert">{{ t('map.outside') }}</p>
    <p v-if="tilesFailed" class="rg-error" role="status">{{ t('map.failed') }}</p>
  </div>
</template>

<style scoped>
/* isolation keeps Leaflet's own z-indexes below the page header and dialogs. */
.map { block-size: 340px; border: 1px solid var(--rg-border); border-radius: var(--rg-radius-md); isolation: isolate; background: var(--rg-hover); cursor: crosshair; }
.map :deep(.map-pin) { background: none; border: 0; }
</style>
