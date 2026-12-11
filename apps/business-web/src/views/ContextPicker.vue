<script setup lang="ts">
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { CredentialsCard, StatePanel, StatusChip, ShellControls, get, post, loadMe, localized, useAction, useI18n, useResource, useSession } from '@rafgo/web-core'

interface Invitation { id: string; organization: { id: string; name: Record<string, string> }; expires_at: string }

const router = useRouter()
const { t, locale } = useI18n()
const { state, logout } = useSession()
const orgs = computed(() => state.me?.contexts.filter((c) => c.type === 'organization') ?? [])
const needsCredentials = state.me ? !state.me.has_password || !state.me.email_verified : false
const invites = useResource(() => get<{ data: Invitation[] }>('/me/invitations'))
const accept = useAction()

function open(orgId: string) {
  router.push({ name: 'overview', params: { org: orgId } })
}
async function acceptInvite(id: string) {
  const r = await accept.run(() => post<{ organization_id: string }>(`/invitations/${id}/accept`))
  if (r) {
    await loadMe()
    open(r.organization_id)
  }
}
async function signOut() {
  await logout()
  router.push({ name: 'login' })
}
</script>

<template>
  <main id="rg-main" class="rg-main rg-onboard rg-stack">
    <div class="rg-brand rg-brand-dark"><span class="rg-logo" aria-hidden="true">R</span><span dir="ltr">Raf<b>Go</b></span></div>
    <div class="rg-toolbar">
      <h1>{{ t('ctx.title') }}</h1>
      <div class="rg-row"><ShellControls /><button class="rg-btn rg-btn-secondary" @click="signOut">{{ t('auth.logout') }}</button></div>
    </div>
    <p v-if="!orgs.length" class="rg-muted">{{ t('ctx.none') }}</p>
    <ul class="rg-list">
      <li v-for="c in orgs" :key="c.key" class="rg-list-item">
        <div>
          <strong>{{ typeof c.name === 'string' ? c.name : localized(c.name, locale) }}</strong>
          <div class="rg-row"><StatusChip :status="c.verification_status ?? 'unverified'" /></div>
        </div>
        <button class="rg-btn rg-btn-primary" @click="open(c.organization_id!)">{{ t('common.confirm') }}</button>
      </li>
    </ul>
    <RouterLink class="rg-btn rg-btn-secondary" :to="{ name: 'org-create' }" style="align-self: start">{{ t('ctx.create_org') }}</RouterLink>
    <section v-if="invites.data.value?.data.length" class="rg-card">
      <h2>{{ t('ctx.invitations') }}</h2>
      <p v-if="accept.error.value" class="rg-error" role="alert">{{ accept.error.value.message }}</p>
      <ul class="rg-list">
        <li v-for="i in invites.data.value.data" :key="i.id" class="rg-list-item">
          <span>{{ localized(i.organization.name, locale) }}</span>
          <button class="rg-btn rg-btn-primary" :disabled="accept.busy.value" @click="acceptInvite(i.id)">{{ t('ctx.accept') }}</button>
        </li>
      </ul>
    </section>
    <StatePanel v-else :loading="invites.loading.value" :error="invites.error.value" @retry="invites.reload" />
    <CredentialsCard v-if="needsCredentials" />
    <p class="rg-muted">{{ t('ctx.worker_hint') }}</p>
  </main>
</template>
