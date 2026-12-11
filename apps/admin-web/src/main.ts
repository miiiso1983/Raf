import { createApp } from 'vue'
import '@rafgo/web-core/src/styles.css'
import { applyDocumentLocale, applyTheme, initSession, messages, registerMessages, trustMessages } from '@rafgo/web-core'
import adminTrustMessages from './messages-trust'
import settingsMessages from './settings-catalog'
import appMessages from './messages'
import App from './App.vue'
import { router } from './router'
import directoryMessages from './directory-messages'

registerMessages(messages)
registerMessages(appMessages)
registerMessages(trustMessages)
registerMessages(adminTrustMessages)
registerMessages(settingsMessages)
registerMessages(directoryMessages)
applyDocumentLocale()
applyTheme()
initSession(import.meta.env.VITE_API_BASE ?? '/api/v1', () => router.push({ name: 'login' }))

createApp(App).use(router).mount('#app')
