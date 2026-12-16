import { createApp } from 'vue'

/*
 * Deterministic stylesheet import order (Issue #105 / Spec §13):
 * 1. Self-hosted font declarations (@font-face)
 * 2. Semantic design tokens (:root variables)
 * 3. Optional brand theme presets (override tokens under <html data-brand>)
 * 4. Base element reset and global defaults
 */
import './styles/fonts.css'
import './styles/tokens.css'
import './styles/themes/ttai.css'
import './style.css'

import App from './App.vue'
import i18n from './i18n'
import { createJotterRouter } from './router'
import { registerServiceWorker } from './pwa/registerServiceWorker'

createApp(App).use(i18n).use(createJotterRouter()).mount('#app')
registerServiceWorker()
