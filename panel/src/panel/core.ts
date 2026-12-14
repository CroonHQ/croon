import { CORE_FIELD_EDITORS } from './editors/fieldEditors'
import { CORE_NAV_GROUPS } from './navigation'
import type { PanelRegistries } from './registries'
import { CORE_NOTICES, CORE_SCREENS, CORE_TABS } from './screens'
import { CORE_FIELD_SETTINGS } from './schema/fieldSettingsParts'
import { CORE_FIELD_TYPES } from './schema/fieldTypes'
import { CORE_FIELD_FAMILIES } from './schema/fieldVariants'
import { CORE_MODEL_KINDS } from './schema/modelKinds'

/**
 * Fills the panel's registries with what the core offers, before anything
 * reads them: field types, the type picker's families and variants, the
 * record editor's field editors, the parts of the field settings, the
 * kinds a new model can be (collections and singletons), the sidebar's
 * groups, screens, the tabs of the screens that gather several, and notices. Packages add
 * to the same registries after it. The core's interface strings are the
 * panel's own (`shared/i18n.ts`), which the installer shares, so it
 * registers no translations.
 */
export function registerCore(registries: PanelRegistries): void {
  for (const type of CORE_FIELD_TYPES) {
    registries.fieldTypes.add(type)
  }

  for (const { variants, ...family } of CORE_FIELD_FAMILIES) {
    registries.fieldFamilies.add(family)

    for (const variant of variants) {
      registries.fieldVariants.add(variant)
    }
  }

  for (const editor of CORE_FIELD_EDITORS) {
    registries.fieldEditors.add(editor)
  }

  for (const part of CORE_FIELD_SETTINGS) {
    registries.fieldSettings.add(part)
  }

  for (const kind of CORE_MODEL_KINDS) {
    registries.modelKinds.add(kind)
  }

  for (const group of CORE_NAV_GROUPS) {
    registries.navGroups.add(group)
  }

  for (const screen of CORE_SCREENS) {
    registries.screens.add(screen)
  }

  for (const tab of CORE_TABS) {
    registries.tabs.add(tab)
  }

  for (const notice of CORE_NOTICES) {
    registries.notices.add(notice)
  }
}
