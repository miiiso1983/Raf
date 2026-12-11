<script setup lang="ts">
import { reactive } from 'vue'
import { StatePanel, formatIQD, get, put, useAction, useI18n, useResource } from '@rafgo/web-core'
import FinanceTabs from './FinanceTabs.vue'

interface Row { organization: { id: string; name: string }; limit_iqd: number; policy: string; exposure_iqd: number; available_iqd: number }
const { t, locale } = useI18n()
const list = useResource(() => get<{ data: Row[] }>('/admin/finance/credit-limits'))
const action = useAction()
const edit = reactive({ org: '', limit_iqd: 0, policy: 'block_publish_and_confirm', reason: '' })
function start(r: Row) {
  Object.assign(edit, { org: r.organization.id, limit_iqd: r.limit_iqd, policy: r.policy, reason: '' })
}
async function save() {
  if (await action.run(() => put(`/admin/finance/credit-limits/${edit.org}`, { limit_iqd: edit.limit_iqd, policy: edit.policy, reason: edit.reason }), t('afin.limit_saved'))) {
    edit.org = ''
    list.reload()
  }
}
</script>

<template>
  <div class="rg-toolbar"><h1>{{ t('nav.finance') }}</h1></div>
  <FinanceTabs />
  <p class="rg-muted">{{ t('afin.credit_hint') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>
  <StatePanel :loading="list.loading.value" :error="list.error.value" :empty="!list.data.value?.data.length" @retry="list.reload">
    <table class="rg-table">
      <thead><tr><th>{{ t('afin.organization') }}</th><th>{{ t('afin.limit') }}</th><th>{{ t('afin.used') }}</th><th>{{ t('afin.available') }}</th><th>{{ t('afin.policy') }}</th><th></th></tr></thead>
      <tbody>
        <template v-for="r in list.data.value?.data" :key="r.organization.id">
          <tr>
            <td>{{ r.organization.name }}</td><td class="rg-num">{{ formatIQD(r.limit_iqd, locale) }}</td><td class="rg-num">{{ formatIQD(r.exposure_iqd, locale) }}</td>
            <td :class="['rg-num', r.available_iqd < 0 ? 'rg-error' : '']">{{ formatIQD(r.available_iqd, locale) }}</td><td>{{ t(`afin.policy.${r.policy}`) }}</td>
            <td><button class="rg-btn rg-btn-secondary" @click="start(r)">{{ t('afin.change') }}</button></td>
          </tr>
          <tr v-if="edit.org === r.organization.id">
            <td colspan="6">
              <form class="rg-row" @submit.prevent="save">
                <div class="rg-field"><label for="lim">{{ t('afin.limit') }}</label><input id="lim" v-model.number="edit.limit_iqd" type="number" min="0" step="1000" class="rg-input rg-num" required /></div>
                <div class="rg-field"><label for="pol">{{ t('afin.policy') }}</label><select id="pol" v-model="edit.policy" class="rg-select"><option v-for="p in ['block_publish_and_confirm', 'block_confirm', 'warn_only']" :key="p" :value="p">{{ t(`afin.policy.${p}`) }}</option></select></div>
                <div class="rg-field"><label for="lreason">{{ t('common.reason') }}</label><input id="lreason" v-model="edit.reason" class="rg-input" minlength="5" required /></div>
                <button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value">{{ t('common.save') }}</button>
              </form>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </StatePanel>
</template>
