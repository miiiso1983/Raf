export interface LatLng { lat: number; lng: number }

/** Same box as the server's task rules (Iraq). */
export const inIraq = (p: LatLng) => p.lat >= 29 && p.lat <= 38 && p.lng >= 38 && p.lng <= 49

/** Reads "33.31, 44.36" or a full Google Maps link. Null when there is no point in Iraq (short links carry no coordinates). */
export function parseCoordinates(text: string): LatLng | null {
  let s = text.trim()
  try {
    s = decodeURIComponent(s)
  } catch { /* keep the raw text */ }
  const n = '(-?\\d+(?:\\.\\d+)?)'
  // In a link the place itself (!3d…!4d…, q=…) wins over the map centre (@…).
  for (const re of [`^${n}\\s*[,،\\s]\\s*${n}$`, `!3d${n}!4d${n}`, `[?&](?:q|query|ll|destination)=(?:loc:)?${n},\\s*\\+?${n}`, `@${n},${n}`]) {
    const m = s.match(new RegExp(re))
    if (!m) continue
    const p = { lat: Number(m[1]), lng: Number(m[2]) }
    return inIraq(p) ? p : null
  }
  return null
}

/** Code of the governorate whose capital is nearest, the same guess the server makes (ADR-064). */
export function nearestGovernorate(p: LatLng, govs: { code: string; capital?: LatLng | null }[]): string | null {
  let best: string | null = null
  let bestD = Infinity
  for (const g of govs) {
    if (!g.capital) continue
    const d = (p.lat - g.capital.lat) ** 2 + ((p.lng - g.capital.lng) * Math.cos((p.lat * Math.PI) / 180)) ** 2
    if (d < bestD) [best, bestD] = [g.code, d]
  }
  return best
}
