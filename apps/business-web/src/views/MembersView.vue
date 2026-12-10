<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, del, get, post, localized, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Grant { role: string; scope_type: string; scope_id: string | null }
interface Member { id: string; name: string | null; phone: string; status: string; title: string | null; grants: Grant[] }
interface Branch { id: string; name: Record<string, string> }

const ROLES = ['company_admin', 'operations_manager', 'regional_manager', 'supervisor', 'marketing_manager', 'quality_controller', 'accountant', 'store_manager', 'viewer', 'company_owner']
const ROLE_LABELS: Record<string, [string, string]> = {
  company_owner: ['مالك الشركة', 'Company Owner'], company_admin: ['مدير النظام', 'Company Admin'], operations_manager: ['مدير العمليات', 'Operations Manager'],
  regional_manager: ['المدير الإقليمي', 'Regional Manager'], supervisor: ['مشرف', 'Supervisor'], marketing_manager: ['مدير التسويق', 'Marketing Manager'],
  quality_controller: ['مراقب الجودة', 'Quality Controller'], accountant: ['محاسب', 'Accountant'], store_manager: ['مدير الفرع', 'Store Manager'], viewer: ['مشاهد', 'Viewer'],
}

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const roleLabel = (k: string) => ROLE_LABELS[k]?.[locale.value === 'en' ? 1 : 0] ?? k
const list = useResource(() => get<{ data: Member[] }>(`/organizations/${props.org}/members`))
const branches = useResource(() => get<{ data: Branch[] }>(`/organizations/${props.org}/branches`))
const dialog = ref<HTMLDialogElement>()
const form = reactive({ phone: '', role: 'supervisor', scope_type: 'organization', scope_id: '' })
const invite = useAction()
const remove = useAction()

async function sendInvite() {
  const grant = { role: form.role, scope_type: form.scope_type, scope_id: form.scope_type === 'branch' ? form.scope_id : null }
  const r = await invite.run(() => post(`/organizations/${props.org}/invitations`, { phone: form.phone, grants: [grant] }, { 'Idempotency-Key': crypto.randomUUID() }), t('member.invited'))
  if (r) {
    form.phone = ''
    dialog.value?.close()
  }
}
async function removeMember(id: string) {
  if (!window.confirm(t('member.remove_confirm'))) return
  await remove.run(() => del(`/organizations/${props.org}/members/${id}`))
  list.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.members') }}</h1>
    <button v-if="can('members.invite')" class="rg-btn rg-btn-primary" @click="dialog?.showModal()">{{ t('member.invite') }}</button>
  </div>
  <p v-if="invite.notice.value" class="rg-banner rg-banner-success" role="status">{{ invite.notice.value }}</p>
  <p v-if="remove.error.value" class="rg-banner rg-banner-danger" role="alert">{{ remove.error.value.message }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('common.name') }}</th><th>{{ t('auth.phone') }}</th><th>{{ t('member.role') }}</th><th>{{ t('common.status') }}</th><th>{{ t('common.actions') }}</th></tr></thead>
      <tbody>
        <tr v-for="m in list.data.value?.data" :key="m.id">
          <td :data-label="t('common.name')">{{ m.name ?? '—' }}</td>
          <td :data-label="t('auth.phone')" dir="ltr" class="rg-num">{{ m.phone }}</td>
          <td :data-label="t('member.role')">{{ m.grants.map((g) => roleLabel(g.role) + (g.scope_type === 'branch' ? ' (' + t('member.scope.branch') + ')' : '')).join('، ') }}</td>
          <td :data-label="t('common.status')">{{ m.status }}</td>
          <td :data-label="t('common.actions')">
            <button v-if="can('roles.assign')" class="rg-btn rg-btn-secondary" :disabled="remove.busy.value" @click="removeMember(m.id)">{{ t('member.remove') }}</button>
          </td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <dialog ref="dialog" class="rg-dialog" aria-labelledby="invite-title">
    <form @submit.prevent="sendInvite">
      <h2 id="invite-title">{{ t('member.invite') }}</h2>
      <div class="rg-field"><label for="mp">{{ t('member.phone') }}</label><input id="mp" v-model="form.phone" class="rg-input" dir="ltr" inputmode="tel" required /></div>
      <div class="rg-field">
        <label for="mr">{{ t('member.role') }}</label>
        <select id="mr" v-model="form.role" class="rg-select"><option v-for="r in ROLES" :key="r" :value="r">{{ roleLabel(r) }}</option></select>
      </div>
      <div class="rg-field">
        <label for="ms">{{ t('member.scope') }}</label>
        <select id="ms" v-model="form.scope_type" class="rg-select">
          <option value="organization">{{ t('member.scope.organization') }}</option>
          <option value="branch">{{ t('member.scope.branch') }}</option>
        </select>
      </div>
      <div v-if="form.scope_type === 'branch'" class="rg-field">
        <label for="mb">{{ t('nav.branches') }}</label>
        <select id="mb" v-model="form.scope_id" class="rg-select" required>
          <option v-for="b in branches.data.value?.data ?? []" :key="b.id" :value="b.id">{{ localized(b.name, locale) }}</option>
        </select>
      </div>
      <p v-if="invite.error.value" class="rg-error" role="alert">{{ invite.error.value.message }}</p>
      <div class="rg-row">
        <button class="rg-btn rg-btn-primary" :disabled="invite.busy.value">{{ t('member.invite') }}</button>
        <button class="rg-btn rg-btn-secondary" type="button" @click="dialog?.close()">{{ t('common.cancel') }}</button>
      </div>
    </form>
  </dialog>
</template>
