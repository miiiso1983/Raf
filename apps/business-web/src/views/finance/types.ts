export interface Receivable {
  id: string
  status: string
  total_iqd: number
  recorded_paid_iqd: number
  confirmed_paid_iqd: number
  outstanding_iqd: number
  unrecorded_iqd: number
  payment_term: string
  due_at: string | null
  overdue: boolean
  dispute_open: boolean
  created_at: string
  task: { id: string; title: string; starts_at: string; slot_no: number } | null
  assignment_id: string
  worker?: { name: string }
  lines?: { kind: string; amount_iqd: number; note: string | null; created_at: string }[]
  payments?: { id: string; amount_iqd: number; method: string; paid_on: string; reference: string | null; note: string | null; voided: boolean; recorded_at: string; confirmation: { outcome: string; amount_iqd: number; note: string | null; at: string } | null }[]
  confirmations?: { outcome: string; amount_iqd: number; note: string | null; at: string; payment_id: string | null }[]
  disputes?: { id: string; status: string; reason: string; claim_amount_iqd: number | null; decision: { note: string; adjustment_iqd: number } | null; opened_at: string }[]
}

export interface Invoice {
  id: string
  number: string
  period: string
  status: string
  issue_date: string
  due_date: string
  subtotal_iqd: number
  tax_iqd: number
  total_iqd: number
  credited_iqd: number
  paid_iqd: number
  open_iqd: number
  organization: { id: string; name: string; legal_name: string }
  lines?: { description: { kind: string; title: string | null; base_iqd: number; rate_pct: string | null; prior_period: string | null }; amount_iqd: number; task_id: string | null }[]
  credit_notes?: { number: string; amount_iqd: number; reason: string; issued_at: string }[]
  collections?: { id: string; method: string; received_on: string; reference: string | null; amount_iqd: number }[]
  print_url?: string
}

export interface Credit { limit_iqd: number; policy: string; exposure_iqd: number; available_iqd: number; invoices_due_iqd: number; uninvoiced_iqd: number; reserved_iqd: number }

export const PAYMENT_METHODS = ['cash', 'bank_transfer', 'zaincash', 'qi_card', 'other'] as const
