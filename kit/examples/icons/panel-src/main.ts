import type { PanelRegistries } from '@croon/panel'
import { Shapes } from '@lucide/vue'
import IconPicker from './IconPicker.vue'
import IconsScreen from './IconsScreen.vue'
import { messages } from './messages'

/**
 * The extension's panel code, which the panel's `register()` call runs as
 * it starts: the icon field type in the type picker (with the media
 * fields) and its editor, the Icons screen in Settings › Project, and the
 * extension's strings in each of the panel's languages. Everything it
 * names starts with `icons`, the extension's name.
 */
export function register(registries: PanelRegistries): void {
  registries.fieldTypes.add({
    name: 'icons.icon',
    validations: [],
    editors: () => ['picker'],
    canBeTitle: false,
    acceptsDefault: false,
    indexed: true,
    hasToolbar: () => false,
  })
  registries.fieldVariants.add({
    name: 'icons.icon',
    family: 'media',
    type: 'icons.icon',
    settings: {},
    icon: Shapes,
    messages: 'icons.variant',
  })
  registries.fieldEditors.add({ type: 'icons.icon', component: IconPicker })

  registries.screens.add({
    route: {
      path: '/icons',
      name: 'icons',
      component: IconsScreen,
      meta: { permission: 'project.manage' },
    },
    nav: { group: 'settings', label: 'icons.nav', icon: Shapes },
  })

  for (const [locale, strings] of Object.entries(messages)) {
    registries.translations.add(locale as keyof typeof messages, { icons: strings })
  }
}
