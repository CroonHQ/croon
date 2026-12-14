import type { SlugSource } from './slugify'
import type { Field } from '../schema/types'

/**
 * What the panel gives the editor of a field's value, whichever editor it
 * is: every editor declares all of them (so none reaches the page as an
 * attribute) and reads what it needs from `field`. The value is the
 * editor's `v-model`, and it emits `unreadable` (see `FieldInput.vue`).
 */
export interface FieldEditorProps {
  field: Field
  id: string
  describedBy?: string
  invalid?: boolean
  /** For a slug made from another field: that field and its value. */
  source?: SlugSource
  /** Shown but not changed; native controls are disabled by the form around them. */
  readonly?: boolean
  /** The value's error key, which errors inside its blocks extend. */
  path?: string
}
