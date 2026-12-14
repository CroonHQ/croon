import { AppNotice } from '@croon/panel'
import GreetingEditor from './GreetingEditor.vue'

/**
 * A module as Pro or an extension would ship, built in a test with the
 * preset (`modulePreset.test.ts`): it adds a field editor and a string.
 */
export function register(registries: {
  fieldEditors: { add(editor: object): void }
  translations: { add(locale: string, messages: object): void }
}): void {
  registries.fieldEditors.add({ type: 'acme.greeting', component: GreetingEditor })
  registries.translations.add('en', { acme: { hello: 'Hello', notice: AppNotice.name ?? '' } })
}
