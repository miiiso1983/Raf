<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../i18n'

const props = defineProps<{ status: string; label?: string }>()
const tone = computed(() => ({
  verified: 'success', approved: 'success', in_progress: 'success', published: 'success', filled: 'success', booked: 'success', active: 'success', completed: 'success', selected: 'success', paid: 'success', resolved: 'success', valid: 'success', imported: 'success',
  rejected: 'danger', cancelled: 'danger', expired: 'danger', declined: 'danger', revoked: 'danger', stopped: 'danger', no_show: 'danger', rejected_pending_confirmation: 'danger', suspended: 'danger', merged: 'info', void: 'info', written_off: 'info', retired: 'info', withdrawn: 'info', closed: 'info', archived: 'info', invalid: 'danger',
  waiting: 'warning', offered: 'warning', verification_pending: 'warning', under_review: 'warning', info_requested: 'warning', profile_incomplete: 'warning', unverified: 'warning', draft: 'warning', pending: 'warning', held: 'warning', submitted: 'warning', paused: 'warning', correction_requested: 'warning', start_approval_pending: 'warning', arrived: 'warning', payment_pending: 'warning', partially_paid: 'warning', receipt_confirmation_pending: 'warning', issued: 'warning', internal_approval_pending: 'warning', returned: 'warning',
}[props.status] ?? 'info'))
const icon = computed(() => ({ success: '✓', danger: '✕', warning: '●', info: 'i' }[tone.value]))
</script>

<template>
  <span :class="['rg-chip', `rg-chip-${tone}`]"><span aria-hidden="true">{{ icon }}</span>{{ label ?? t(`status.${status}`) }}</span>
</template>
