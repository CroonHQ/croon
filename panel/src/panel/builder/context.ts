import { inject, type ComputedRef, type InjectionKey, type Ref } from 'vue'
import type { Field, LayoutItem, Model, Section } from '../schema/types'

/** A place a field can move to: a tab, a group, or the top level (`null`). */
export interface Place {
  container: string | null
  label: string
}

/**
 * What the model builder shares with the lists and cards of its layout, so
 * nested lists act on the same model without passing every action down.
 * Fields, groups, and tabs are named by their IDs, and by `name` in what is
 * announced.
 */
export interface LayoutBuilder {
  model: ComputedRef<Model>
  /** The layout shown: the one being saved, or the stored one. */
  layout: ComputedRef<LayoutItem[]>
  editable: ComputedRef<boolean>
  /** True while a new layout is being saved. */
  busy: Ref<boolean>
  /** Reordering from the keyboard on the items' drag handles. */
  reorder: {
    picked: Ref<string | null>
    onKeydown(event: KeyboardEvent, id: string): Promise<void>
    onBlur(id: string): void
  }
  editField(field: Field): void
  addField(container: string | null): void
  editSection(section: Section): void
  /** The places an item may move to, other than where it is. */
  placesFor(id: string): Place[]
  /** Whether an item can move one place up (-1) or down (1). */
  canMove(id: string, offset: -1 | 1): boolean
  move(id: string, name: string, offset: -1 | 1): Promise<void>
  moveTo(id: string, name: string, container: string | null): Promise<void>
  /** Asks to delete a field, or a tab or group (which keeps its fields). */
  remove(item: Field | Section): Promise<void>
}

export const layoutBuilderKey: InjectionKey<LayoutBuilder> = Symbol('layoutBuilder')

export function useLayoutBuilder(): LayoutBuilder {
  const builder = inject(layoutBuilderKey)

  if (!builder) throw new Error('Layout components need the model builder around them.')

  return builder
}
