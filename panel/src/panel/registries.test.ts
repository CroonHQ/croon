import { describe, expect, it } from 'vitest'
import {
  conditionEditor,
  fieldConditions,
  fieldEditorFor,
  generationEditor,
  isFieldLocked,
  registries,
} from './registries'
import { fieldTypes } from './schema/fieldTypes'
import type { Field, FieldTypeName } from './schema/types'

/** A field of `type` whose presentation chooses `editor`. */
function field(type: FieldTypeName, editor = ''): Pick<Field, 'type' | 'presentation'> {
  return { type, presentation: { help: '', placeholder: '', editor, width: 100 } }
}

describe('field editors', () => {
  it('has an editor for every field type', () => {
    for (const type of fieldTypes()) {
      expect(fieldEditorFor(field(type.name)), type.name).toBeDefined()
    }
  })

  it('takes the editor a field chooses, and else its type’s', () => {
    const editorOf = (type: FieldTypeName, editor: string) =>
      fieldEditorFor(field(type, editor))?.component

    expect(editorOf('longText', 'markdown')).toBe(
      registries.fieldEditors.find('longText:markdown')?.component,
    )
    expect(editorOf('longText', 'wysiwyg')).toBe(
      registries.fieldEditors.find('longText:wysiwyg')?.component,
    )
    expect(editorOf('boolean', 'checkbox')).toBe(
      registries.fieldEditors.find('boolean:checkbox')?.component,
    )
    expect(editorOf('select', 'radios')).toBe(
      registries.fieldEditors.find('select:radios')?.component,
    )
    expect(editorOf('longText', 'textarea')).toBe(
      registries.fieldEditors.find('longText')?.component,
    )
    expect(editorOf('select', 'dropdown')).toBe(registries.fieldEditors.find('select')?.component)
    expect(editorOf('boolean', 'switch')).not.toBe(editorOf('boolean', 'checkbox'))
  })

  it('has none for a type nobody registered', () => {
    expect(fieldEditorFor(field('acme.rating' as FieldTypeName))).toBeUndefined()
  })
})

describe('field locks', () => {
  it('makes a field read only when a registered lock says so', () => {
    expect(isFieldLocked({ type: 'acme.locked' as FieldTypeName, settings: {} })).toBe(false)

    registries.fieldLocks.add({
      name: 'acme.locked',
      locks: (lockedField) => lockedField.type === 'acme.locked',
    })

    expect(isFieldLocked({ type: 'acme.locked' as FieldTypeName, settings: {} })).toBe(true)
    expect(isFieldLocked({ type: 'text', settings: {} })).toBe(false)
  })

  it('lets a lock read the field’s settings', () => {
    registries.fieldLocks.add({
      name: 'acme.frozen',
      locks: (lockedField) => lockedField.settings.frozen === true,
    })

    expect(isFieldLocked({ type: 'text', settings: { frozen: true } })).toBe(true)
    expect(isFieldLocked({ type: 'text', settings: {} })).toBe(false)
  })
})

describe('conditions', () => {
  it('takes one interpreter and one editor at most', () => {
    expect(fieldConditions()).toBeUndefined()
    expect(conditionEditor()).toBeUndefined()

    const interpreter = { shows: () => true }
    const editor = { component: {} }
    registries.fieldConditions.add(interpreter)
    registries.conditionEditors.add(editor)

    expect(fieldConditions()).toBe(interpreter)
    expect(conditionEditor()).toBe(editor)
    expect(() => registries.fieldConditions.add({ shows: () => false })).toThrow('registered twice')
    expect(() => registries.conditionEditors.add({ component: {} })).toThrow('registered twice')
  })
})

describe('generations', () => {
  it('takes one editor at most', () => {
    expect(generationEditor()).toBeUndefined()

    const editor = { component: {}, label: 'AI', offers: () => true }
    registries.generationEditors.add(editor)

    expect(generationEditor()).toBe(editor)
    expect(() => registries.generationEditors.add({ ...editor })).toThrow('registered twice')
  })
})

describe('actions', () => {
  it('starts with none beside fields, in the record header, or on assets', () => {
    expect(registries.fieldActions.all()).toEqual([])
    expect(registries.recordActions.all()).toEqual([])
    expect(registries.assetActions.all()).toEqual([])
  })

  it('keeps each package’s actions in the order they registered, by a name of their own', () => {
    const component = { render: () => null }

    registries.fieldActions.add({ name: 'acme.first', component })
    registries.fieldActions.add({ name: 'acme.second', component })

    expect(registries.fieldActions.all().map((action) => action.name)).toEqual([
      'acme.first',
      'acme.second',
    ])
    expect(() => registries.fieldActions.add({ name: 'acme.first', component })).toThrow()
  })
})
