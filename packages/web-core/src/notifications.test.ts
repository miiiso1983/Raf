import { describe, expect, it } from 'vitest'
import { registerMessages } from './i18n'
import messages from './messages'
import { notificationText } from './notifications'

// REQ-NTF-001: every type the server sends has readable text; unknown types still read as a notification.
const SERVER_TYPES = [
  'task.available', 'booking.created', 'application.received', 'offer.received', 'assignment.cancelled_by_worker', 'assignment.cancelled_by_requester',
  'work.on_the_way', 'work.reminder', 'work.reminder_soon', 'work.arrived', 'work.awaiting_site_approval', 'work.start_approved', 'work.submitted', 'work.no_show', 'work.approved', 'work.rejected',
  'work.correction_requested', 'extension.proposed', 'extension.accepted', 'verification.verified', 'verification.rejected', 'verification.info_requested',
  'risk.warning', 'risk.temporary_restriction', 'receivable.created', 'receivable.overdue', 'receivable.compensation', 'payment.recorded', 'payment.voided',
  'payment.confirmed', 'payment.discrepancy', 'payment.disputed', 'payment.dispute_resolved', 'approval.requested', 'approval.approved', 'approval.rejected',
  'approval.returned', 'approval.expired', 'message.received', 'rating.received', 'dispute.opened', 'dispute.new_message', 'dispute.clarification_requested',
  'dispute.decided', 'level.up', 'academy.certificate_issued', 'referral.qualified',
]

describe('notificationText', () => {
  registerMessages(messages)
  it('has Arabic and English text for every server type', () => {
    for (const lang of ['ar', 'en'] as const) {
      for (const type of SERVER_TYPES) expect(messages[lang][`notification.${type}`], `${lang} ${type}`).toBeTruthy()
    }
  })
  it('falls back to a generic line and appends a name', () => {
    expect(notificationText({ type: 'something.new', data: {} })).toBe('إشعار جديد')
    expect(notificationText({ type: 'verification.verified', data: { name: 'Acme' } })).toBe('تم توثيق الشركة. تقدرون تنشرون المهام الآن — Acme')
  })
})
