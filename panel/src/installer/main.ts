import { createApp } from 'vue'
import { i18n } from '../shared/i18n'
import { markClassicScrollbars } from '../shared/scrollbars'
import InstallerApp from './InstallerApp.vue'
import '@fontsource-variable/inter'
import '../styles/main.scss'

markClassicScrollbars()
createApp(InstallerApp).use(i18n).mount('#app')
