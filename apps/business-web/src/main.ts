import { createApp } from 'vue'
import '@rafgo/web-core/src/styles.css'
import { applyDocumentLocale, applyTheme, initSession, messages, registerMessages, trustMessages } from '@rafgo/web-core'
import appMessages from './messages'
import enterpriseMessages from './messages-enterprise'
import homeMessages from './messages-home'
import shelfMessages from './messages-shelf'
import App from './App.vue'
import { router } from './router'

registerMessages(messages)
registerMessages(appMessages)
registerMessages(enterpriseMessages)
registerMessages(homeMessages)
registerMessages(shelfMessages)
registerMessages(trustMessages)
applyDocumentLocale()
applyTheme()
initSession(import.meta.env.VITE_API_BASE ?? '/api/v1', () => router.push({ name: 'login' }))

createApp(App).use(router).mount('#app')
