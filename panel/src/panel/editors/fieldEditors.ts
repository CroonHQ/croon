import { defineAsyncComponent } from 'vue'
import { lazyComponents } from '../lazyComponents'
import type { FieldEditor } from '../registries'

/**
 * The core's editors, which load together with the screens that hold
 * forms (`screens.ts`).
 */
export const coreFieldInputs = lazyComponents(() => import('./coreFieldInputs'))

const core = coreFieldInputs.component

/** The WYSIWYG editor loads only when a form needs it: it is the panel's largest part. */
const HtmlFieldInput = defineAsyncComponent(() => import('../components/HtmlFieldInput.vue'))
/** Blocks hold fields, so they load on use, which also keeps their imports from going round in a circle. */
const BlocksFieldInput = defineAsyncComponent(() => import('../components/BlocksFieldInput.vue'))

/**
 * The editors of the core's field types. A type that offers several (a long
 * text, a yes or no, a choice) has one for each editor a field's
 * presentation can choose, and the one the type falls back to without it.
 */
export const CORE_FIELD_EDITORS: FieldEditor[] = [
  { type: 'text', component: core('TextFieldInput') },
  { type: 'url', component: core('TextFieldInput') },
  { type: 'email', component: core('TextFieldInput') },
  { type: 'longText', editor: 'markdown', component: core('MarkdownFieldInput') },
  { type: 'longText', editor: 'wysiwyg', component: HtmlFieldInput },
  { type: 'longText', component: core('TextareaFieldInput') },
  { type: 'number', component: core('NumberFieldInput') },
  { type: 'boolean', editor: 'checkbox', component: core('CheckboxFieldInput') },
  { type: 'boolean', component: core('SwitchFieldInput') },
  { type: 'dateTime', component: core('DateTimeFieldInput') },
  { type: 'select', editor: 'radios', component: core('RadiosFieldInput') },
  { type: 'select', component: core('SelectFieldInput') },
  { type: 'multiSelect', component: core('MultiSelectFieldInput') },
  { type: 'slug', component: core('SlugFieldInput') },
  { type: 'color', component: core('ColorFieldInput') },
  { type: 'json', component: core('JsonFieldInput') },
  { type: 'location', component: core('LocationFieldInput') },
  { type: 'media', component: core('MediaFieldInput') },
  { type: 'gallery', component: core('MediaFieldInput') },
  { type: 'blocks', component: BlocksFieldInput },
  { type: 'seo', component: core('SeoFieldInput') },
  { type: 'link', component: core('LinkFieldInput') },
  { type: 'relation', component: core('RelationFieldInput') },
  { type: 'relations', component: core('RelationFieldInput') },
]
