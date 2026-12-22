export interface TaskCard {
  id: string
  type: string
  title: string
  service_type: string
  is_urgent: boolean
  address: string | null
  governorate_code: string
  starts_at: string
  ends_at: string
  duration_min: number
  pay_per_worker_iqd: number
  required_workers: number
  booked_count: number
  open_slots: number
  assignment_method: 'instant' | 'application' | 'direct'
  payment_term: string
  posting_status: string
}

export interface TaskFull extends TaskCard {
  description: string | null
  sop_summary: string | null
  payment_term_days: number | null
  cancel_reason: string | null
  recurring_schedule_id: string | null
  slots: { id: string; slot_no: number; status: string }[]
  assignments: { id: string; status: string; method: string; booked_at: string; on_the_way_at: string | null; execution_status: string | null; review_status: string | null; worker: { id: string; name: string; phone: string | null } }[]
  sop_template: { id: string; name: Record<string, string>; version: number } | null
  requires_site_approval: boolean
  pending_offers: { id: string; kind: string; expires_at: string; worker: { id: string; name: string } }[]
  applications_count: number
  warnings?: string[]
  brand: { id: string; name: string } | null
  products: { id: string; sku: string; name: string; barcode: string | null }[]
  approval: { id: string; status: string; reason: string | null; current_step: number | null } | null
}

export interface WorkerPublic {
  id: string
  name: string
  level: string | null
  experience_years: number
  rating_avg: number | null
  rating_count: number
  completed_slots: number
  is_new: boolean
  skills: string[]
}

/** Iraq has no daylight saving: wall-clock date + time in Baghdad is always +03:00. */
export const baghdadIso = (date: string, time: string) => `${date}T${time}:00+03:00`

export const OPEN_STATES = ['draft', 'internal_approval_pending', 'published', 'filled']
