export interface Rates { stock_checks: number; out_of_stock: number; availability: number | null; price_checks: number; price_mismatches: number; price_compliance: number | null }
export interface Check {
  product: { id: string; name: string; sku: string } | null
  on_shelf: boolean | null
  stock_level: 'full' | 'partial' | 'empty' | null
  price_iqd: number | null
  reference_price_iqd: number | null
  price_status: 'ok' | 'high' | 'low' | 'no_reference' | null
  planogram_match: boolean | null
}
export interface Photo { id: string; url: string }
export interface Visit { assignment_id: string; task_id: string; task_title: string; checked_at: string; checks: Check[]; photos: { before: Photo[]; after: Photo[] } | null }
export interface Place { key: string; name: string; address: string | null; governorate: string | null }
export interface Meta { total: number; page: number; per_page: number }
export interface ShelfReport {
  filters: { from: string; to: string }
  summary: Rates & { stores: number; visits: number; awaiting_review: number; price_tolerance_pct: number }
  products: { total: number; data: (Rates & { id: string; name: string; sku: string; reference_price_iqd: number | null; min_price_iqd: number | null; max_price_iqd: number | null })[] }
  stores: { data: (Place & Rates & { visits: number; last_visit: Visit })[]; meta: Meta }
  export: string | null
}
export interface StoreReport { store: Place; summary: Rates & { visits: number }; visits: Visit[]; meta: Meta }

export const pages = (m: Meta) => Math.max(1, Math.ceil(m.total / m.per_page))
/** Chip colour for a price: only a real difference from the reference is a warning. */
export const priceChip = (s: Check['price_status']) => (s === 'ok' ? 'rg-chip-success' : s === 'no_reference' ? '' : 'rg-chip-warning')
