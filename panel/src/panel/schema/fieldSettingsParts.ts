import { lazyComponents } from '../lazyComponents'
import type { FieldSettingsPart } from '../registries'
import { fieldType } from './fieldTypes'

/**
 * The core's parts, which load together with the screens that edit
 * fields (`screens.ts`).
 */
export const coreFieldSettings = lazyComponents(() => import('./coreFieldSettings'))

const core = coreFieldSettings.component

/**
 * The parts of the field dialog's settings the core ships, in the order the
 * dialog shows them. They register at start (`core.ts`), and packages add
 * theirs after them.
 */
export const CORE_FIELD_SETTINGS: FieldSettingsPart[] = [
  {
    name: 'toolbar',
    appliesTo: (type, settings) => fieldType(type).hasToolbar(settings),
    component: core('FieldSettingsToolbar'),
  },
  { name: 'source', appliesTo: (type) => type === 'slug', component: core('FieldSettingsSource') },
  { name: 'alpha', appliesTo: (type) => type === 'color', component: core('FieldSettingsAlpha') },
  {
    name: 'options',
    appliesTo: (type) => type === 'select' || type === 'multiSelect',
    component: core('FieldSettingsOptions'),
  },
  {
    name: 'media',
    appliesTo: (type) => type === 'media' || type === 'gallery',
    component: core('FieldSettingsMedia'),
  },
  {
    name: 'relation',
    appliesTo: (type) => type === 'relation' || type === 'relations' || type === 'link',
    component: core('FieldSettingsRelation'),
  },
  {
    name: 'blockModels',
    appliesTo: (type) => fieldType(type).blockSetting !== undefined,
    component: core('FieldSettingsBlockModels'),
  },
  { name: 'seo', appliesTo: (type) => type === 'seo', component: core('FieldSettingsSeo') },
  {
    name: 'blockCounts',
    appliesTo: (type, settings) => type === 'blocks' && settings.single !== true,
    component: core('FieldSettingsBlockCounts'),
  },
]
