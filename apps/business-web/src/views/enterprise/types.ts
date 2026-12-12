export interface ApprovalRow {
  id: string
  status: string
  amount_iqd: number
  workflow: string | null
  current_step: number | null
  steps_total: number
  step_due_at: string | null
  escalated: boolean
  reason: string | null
  created_at: string
  decided_at: string | null
  requested_by: { id: string; name: string | null; title: string | null }
  task: { id: string; title: string; starts_at: string; ends_at: string; required_workers: number; pay_per_worker_iqd: number; posting_status: string; campaign: string | null } | null
  can_decide: boolean
  steps?: { sequence: number; mode: 'any' | 'all'; min_amount_iqd: number | null; expiry_hours: number; skipped: boolean }[]
  approvers?: { id: string; name: string | null }[]
  decisions?: { step: number | null; decision: string; reason: string | null; by: { name: string | null } | null; on_behalf_of: { name: string | null } | null; at: string }[]
}

export interface Workflow {
  id: string
  name: string
  is_enabled: boolean
  priority: number
  conditions: { min_amount_iqd: number | null; branch_ids: string[]; campaign_only: boolean; service_types: string[] }
  steps: WorkflowStep[]
  pending: number
}

export interface WorkflowStep {
  sequence?: number
  mode: 'any' | 'all'
  roles: string[]
  scope: 'organization' | 'branch'
  member_ids: string[]
  min_amount_iqd: number | null
  expiry_hours: number
  escalate_roles: string[]
}

export interface Budget {
  id: string
  name: string
  scope_type: string
  scope: string | null
  period_start: string
  period_end: string
  enforcement: 'block' | 'warn'
  status: string
  lock_version: number
  allocated_iqd: number
  reserved_iqd: number
  approved_iqd: number
  paid_iqd: number
  released_iqd: number
  committed_iqd: number
  available_iqd: number
  entries?: { from: string | null; to: string; amount_iqd: number; source: string; task_id: string | null; task_title: string | null; at: string }[]
}

export interface Product {
  id: string
  sku: string
  barcode: string | null
  name: string
  packaging: string | null
  unit_of_measure: string | null
  reference_price_iqd: number | null
  status: string
  brand: { id: string; name: string } | null
  category: { id: string; name: string } | null
  image_url: string | null
  has_planogram: boolean
}

export interface ImportResult {
  id: string
  kind: 'tasks' | 'products'
  dry_run: boolean
  status: 'valid' | 'invalid' | 'imported'
  filename: string
  total_rows: number
  error_rows: number
  errors?: { row: number; column: string | null; message: string }[]
  result: { created: number; ids: string[] } | null
  created_at: string
}

export interface Campaign {
  id: string
  name: string
  description: string | null
  status: string
  start_date: string
  end_date: string
  brand: { id: string; name: string } | null
  kpi_targets: { fill_rate?: number; completion_rate?: number; visits?: number } | null
  progress: { tasks: number; places: number; booked: number; completed: number; drafts: number; pending_approval: number; planned_cost_iqd: number; fill_rate: number | null; completion_rate: number | null }
  tasks?: { id: string; title: string; posting_status: string; starts_at: string; required_workers: number; booked_count: number; pay_per_worker_iqd: number; retail_location: { retail_code: string; name: Record<string, string> } | null; branch: { name: Record<string, string> } | null }[]
  budgets?: Budget[]
}

export type KpiValue = number | null | { unavailable: string } | Record<string, number>

export interface Report {
  filters: { from: string; to: string }
  kpis: Record<string, KpiValue>
  series: { day: string; posted: number; filled: number; completed: number; no_show: number; gmv_iqd: number; commission_iqd: number }[]
  breakdown: { by: string; rows: { label: string | null; posted: number; filled: number; completed: number; no_show: number; gmv_iqd: number; fill_rate: number | null }[] }
  refreshed_at: string | null
  export: { csv: string; print: string } | null
}
