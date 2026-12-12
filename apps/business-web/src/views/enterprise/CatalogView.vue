<script setup lang="ts">
import { reactive, ref } from 'vue'
import { StatePanel, del, formatDateTime, formatIQD, get, post, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'
import ImportPanel from './ImportPanel.vue'
import ProductMedia from './ProductMedia.vue'
import type { Product } from './types'

const props = defineProps<{ org: string }>()
const { t, locale } = useI18n()
const { can } = useSession()
const base = `/organizations/${props.org}`
const q = ref('')
const products = useResource(() => get<{ data: Product[]; meta: { total: number } }>(`${base}/products${q.value ? `?q=${encodeURIComponent(q.value)}` : ''}`))
const brands = useResource(() => get<{ data: { id: string; name: string; products: number }[] }>(`${base}/brands`))
const action = useAction()
const brandName = ref('')
const form = reactive({ sku: '', name: '', barcode: '', brand_id: '', packaging: '', unit_of_measure: '', reference_price_iqd: null as number | null })
const showForm = ref(false)
function changed(p: Product) {
  const page = products.data.value!
  products.data.value = { ...page, data: page.data.map((x) => (x.id === p.id ? p : x)) }
}
async function addBrand() {
  if (await action.run(() => post(`${base}/brands`, { name: brandName.value }), t('common.saved'))) {
    brandName.value = ''
    brands.reload()
  }
}
async function addProduct() {
  const body = Object.fromEntries(Object.entries(form).map(([k, v]) => [k, v === '' ? null : v]))
  if (await action.run(() => post(`${base}/products`, body), t('common.saved'))) {
    Object.assign(form, { sku: '', name: '', barcode: '', packaging: '', unit_of_measure: '', reference_price_iqd: null })
    products.reload()
    brands.reload()
  }
}
// Organization API keys for the read-only public product API (REQ-PRD-002).
const keys = useResource(() => (can('org.profile.update') ? get<{ data: { id: string; name: string; prefix: string; last_used_at: string | null; revoked_at: string | null; created_at: string }[] }>(`${base}/api-keys`) : Promise.resolve({ data: [] })))
const keyName = ref('')
const newToken = ref('')
async function createKey() {
  const r = await action.run(() => post<{ token: string }>(`${base}/api-keys`, { name: keyName.value, scopes: ['catalog.read'] }))
  if (r) {
    newToken.value = r.token
    keyName.value = ''
    keys.reload()
  }
}
async function revokeKey(id: string) {
  if (await action.run(() => del(`${base}/api-keys/${id}`))) keys.reload()
}
</script>

<template>
  <div class="rg-toolbar">
    <h1>{{ t('nav.catalog') }}</h1>
    <button v-if="can('catalog.manage')" class="rg-btn rg-btn-primary" data-testid="new-product" @click="showForm = !showForm">{{ t('cat.new_product') }}</button>
  </div>
  <p class="rg-muted">{{ t('cat.hint') }} {{ t('media.hint') }}</p>
  <p v-if="action.notice.value" class="rg-banner rg-banner-success" role="status">{{ action.notice.value }}</p>
  <p v-if="action.error.value" class="rg-error" role="alert">{{ action.error.value.message }}</p>

  <form v-if="showForm" class="rg-card rg-stack rg-section" @submit.prevent="addProduct">
    <div class="rg-row">
      <div class="rg-field"><label for="psku">SKU</label><input id="psku" v-model="form.sku" class="rg-input" dir="ltr" required maxlength="80" /></div>
      <div class="rg-field"><label for="pname">{{ t('cat.product_name') }}</label><input id="pname" v-model="form.name" class="rg-input" required maxlength="200" /></div>
      <div class="rg-field"><label for="pbar">{{ t('cat.barcode') }}</label><input id="pbar" v-model="form.barcode" class="rg-input rg-num" dir="ltr" inputmode="numeric" pattern="[0-9]{6,14}" /></div>
    </div>
    <div class="rg-row">
      <div class="rg-field"><label for="pbrand">{{ t('cat.brand') }}</label><select id="pbrand" v-model="form.brand_id" class="rg-select"><option value="">—</option><option v-for="b in brands.data.value?.data ?? []" :key="b.id" :value="b.id">{{ b.name }}</option></select></div>
      <div class="rg-field"><label for="ppack">{{ t('cat.packaging') }}</label><input id="ppack" v-model="form.packaging" class="rg-input" maxlength="120" /></div>
      <div class="rg-field"><label for="puom">{{ t('cat.uom') }}</label><input id="puom" v-model="form.unit_of_measure" class="rg-input" maxlength="30" /></div>
      <div class="rg-field"><label for="pprice">{{ t('cat.reference_price') }}</label><input id="pprice" v-model.number="form.reference_price_iqd" type="number" min="0" class="rg-input rg-num" /></div>
    </div>
    <div class="rg-row"><button class="rg-btn rg-btn-primary" type="submit" :disabled="action.busy.value" data-testid="save-product">{{ t('common.save') }}</button></div>
  </form>

  <div class="rg-grid rg-section">
    <section class="rg-card">
      <h2>{{ t('cat.brands') }}</h2>
      <ul class="rg-list"><li v-for="b in brands.data.value?.data ?? []" :key="b.id" class="rg-list-item">{{ b.name }} <span class="rg-muted">({{ b.products }})</span></li></ul>
      <form v-if="can('catalog.manage')" class="rg-row" @submit.prevent="addBrand">
        <input v-model="brandName" class="rg-input" :aria-label="t('cat.brand_name')" :placeholder="t('cat.brand_name')" required maxlength="150" />
        <button class="rg-btn rg-btn-secondary" type="submit">{{ t('cat.add_brand') }}</button>
      </form>
    </section>
    <ImportPanel v-if="can('catalog.manage')" :org="org" kind="products" @imported="() => { products.reload(); brands.reload() }" />
  </div>

  <div class="rg-row rg-section">
    <input v-model="q" class="rg-input" :aria-label="t('cat.search')" :placeholder="t('cat.search')" @keyup.enter="products.reload()" />
    <button class="rg-btn rg-btn-secondary" @click="products.reload()">{{ t('cat.search') }}</button>
  </div>
  <StatePanel :loading="products.loading.value" :error="products.error.value" :empty="!products.data.value?.data.length" :empty-text="t('cat.none')" @retry="products.reload">
    <table class="rg-table">
      <thead><tr><th>SKU</th><th>{{ t('cat.product_name') }}</th><th>{{ t('cat.brand') }}</th><th>{{ t('cat.barcode') }}</th><th>{{ t('cat.packaging') }}</th><th>{{ t('cat.reference_price') }}</th><th>{{ t('media.title') }}</th></tr></thead>
      <tbody>
        <tr v-for="p in products.data.value?.data" :key="p.id">
          <td dir="ltr">{{ p.sku }}</td><td :data-label="t('cat.product_name')">{{ p.name }}</td><td :data-label="t('cat.brand')">{{ p.brand?.name }}</td>
          <td :data-label="t('cat.barcode')" class="rg-num" dir="ltr">{{ p.barcode }}</td><td :data-label="t('cat.packaging')">{{ p.packaging }}</td>
          <td :data-label="t('cat.reference_price')" class="rg-num">{{ p.reference_price_iqd !== null ? formatIQD(p.reference_price_iqd, locale) : '' }}</td>
          <td :data-label="t('media.title')"><ProductMedia :org="org" :product="p" @changed="changed" /></td>
        </tr>
      </tbody>
    </table>
  </StatePanel>

  <section v-if="can('org.profile.update')" class="rg-card rg-section">
    <h2>{{ t('cat.api_keys') }}</h2>
    <p class="rg-muted">{{ t('cat.api_hint') }}</p>
    <p v-if="newToken" class="rg-banner rg-banner-warning" role="status">{{ t('cat.token_once') }} <code dir="ltr">{{ newToken }}</code></p>
    <ul class="rg-list">
      <li v-for="k in keys.data.value?.data ?? []" :key="k.id" class="rg-list-item rg-row">
        <span>{{ k.name }} · <code dir="ltr">{{ k.prefix }}</code> · {{ k.revoked_at ? t('cat.revoked') : (k.last_used_at ? t('cat.last_used', { at: formatDateTime(k.last_used_at, locale) }) : t('cat.never_used')) }}</span>
        <button v-if="!k.revoked_at" class="rg-btn rg-btn-secondary" @click="revokeKey(k.id)">{{ t('apr.revoke') }}</button>
      </li>
    </ul>
    <form class="rg-row" @submit.prevent="createKey">
      <input v-model="keyName" class="rg-input" :aria-label="t('cat.key_name')" :placeholder="t('cat.key_name')" required maxlength="100" />
      <button class="rg-btn rg-btn-secondary" type="submit">{{ t('cat.create_key') }}</button>
    </form>
  </section>
</template>
