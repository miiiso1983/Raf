import type { DisputeEvent } from '@rafgo/web-core'

export interface RatingView { id: string; rater_type: string; mine: boolean; scores: Record<string, number> | null; overall: number | null; comment: string | null; submitted_at: string; revealed: boolean; hidden: boolean }
export interface RatingStatus { window_ends_at: string; can_rate: boolean; criteria: string[]; mine: RatingView | null; theirs: RatingView | null }
export interface Dispute {
  id: string; type: string; status: string; outcome: string | null; opened_by_side: string; reason: string; claim_amount_iqd: number | null
  task: { id: string; title: string; assignment_id: string } | null; organization: string | null; worker: string | null; assigned_to: string | null
  appeal_of: string | null; appeal_until: string | null; can_appeal: boolean; decision: Record<string, unknown> | null; created_at: string; decided_at: string | null; enforced: boolean
  events?: DisputeEvent[]
}
export type L10n = Record<string, string>
export interface Course {
  id: string; kind: string; title: L10n; summary: L10n | null; status: string; passing_score: number; estimated_minutes: number; organization: string | null
  lessons_count: number; questions_count: number; own?: boolean; stats?: { enrolled: number; passed: number; average_score: number | null }
  lessons?: { id: string; position: number; kind: string; title: L10n; body: L10n | null; video_url: string | null; duration_min: number }[]
  questions?: { id: string; prompt: L10n; options: L10n[]; multiple: boolean; correct?: number[] }[]
}
export interface Passport {
  worker: { id: string; name: string; governorate: L10n | null; experience_years: number; verified: boolean; member_since: string }
  level: string; completed_tasks: number; hours_worked: number
  rating: { average: number | null; count: number; criteria: Record<string, number | null> }
  reliability: { score: number | null }
  skills: { key: string; name: L10n; level: string | null; verified: boolean }[]
  certificates: { code: string; course: L10n; score: number; issued_at: string; issuer: string }[]
  recent_work: { company: string | null; service: L10n; governorate: L10n | null; month: string }[]
  portfolio: { id: string; title: string; description: string | null; photo_url: string }[]
}
