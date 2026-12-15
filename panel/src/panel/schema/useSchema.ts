import { computed, readonly, shallowRef } from 'vue'
import { ApiError, operation } from '../../shared/api'
import { entryIcon, entryLabel, type VisibleMenu } from '../menu/menu'
import { isContentKind, isShownKind } from './modelKinds'
import type { Field, Model, Schema, SchemaStatus } from './types'

const schema = shallowRef<Schema | null>(null)
const status = shallowRef<SchemaStatus | null>(null)
const menu = shallowRef<VisibleMenu | null>(null)
const pending = shallowRef<number | null>(null)

/**
 * The installation's schema, shared by the whole panel. Every change goes
 * through an admin API operation and then reloads, so the panel always shows
 * what the server stored.
 */
export function useSchema() {
  async function load(): Promise<void> {
    // The status loads even when the schema does not (invalid files), so
    // screens can say why there are no models.
    const [loaded, visible, current] = await Promise.allSettled([
      operation<Schema>('schema.get'),
      // Without its menu, the sidebar lists every model the person reads.
      operation<VisibleMenu>('navigation.get').catch(() => null),
      operation<SchemaStatus>('schema.status'),
    ])

    if (current.status === 'fulfilled') {
      status.value = current.value
      pending.value = await countPending(current.value)
    } else if (current.reason instanceof ApiError && current.reason.status === 403) {
      // Editors may read the schema but not its status: they cannot change it.
      status.value = null
    } else if (loaded.status === 'fulfilled') {
      throw current.reason
    }

    if (loaded.status === 'rejected') throw loaded.reason

    schema.value = loaded.value
    menu.value = visible.status === 'fulfilled' ? visible.value : null
  }

  /**
   * How many changes the files hold that the database has not applied,
   * and how many production seeders have not run here.
   */
  async function countPending(current: SchemaStatus): Promise<number | null> {
    if (!current.valid) return 0
    if (current.inSync) return current.seeders

    try {
      const found = await operation<{ changes: unknown[]; seeders: unknown[] }>('schema.changes')

      return found.changes.length + found.seeders.length
    } catch {
      return null
    }
  }

  /**
   * Runs a schema operation and reloads; rejects with the API error.
   */
  async function change<T>(name: string, input: object): Promise<T> {
    const result = await operation<T>(name, input)
    await load()

    return result
  }

  /** Forgets the schema, for example when the person signs out. */
  function reset(): void {
    schema.value = null
    status.value = null
    menu.value = null
    pending.value = null
  }

  function modelById(id: string): Model | undefined {
    return schema.value?.models.find((model) => model.id === id)
  }

  function modelByApiKey(apiKey: string): Model | undefined {
    return schema.value?.models.find((model) => model.apiKey === apiKey)
  }

  /**
   * How the Content section names a model or the media library (`key`, a
   * model's ID or `media`): the label its menu entry gives it for the
   * person, or else its own name, `own`.
   */
  function menuLabel(key: string, own: string): string {
    return (menu.value && entryLabel(menu.value, key)) || own
  }

  /** The name of the icon a model's or the media library's menu entry gives it for the person, if any. */
  function menuIconName(key: string): string | undefined {
    return menu.value ? entryIcon(menu.value, key) : undefined
  }

  /**
   * The field whose values are being converted in a model's records, if
   * any: one of its own, or of a block model its records hold.
   */
  function convertingField(model: Model): Field | undefined {
    const converting = schema.value?.converting.find((item) => item.modelId === model.id)
    const owner = converting?.blockId ? modelById(converting.blockId) : model

    return owner?.fields.find((field) => field.id === converting?.fieldId)
  }

  /** The block model whose field is being converted in a model's records, if that is why they wait. */
  function convertingBlock(model: Model): Model | undefined {
    const blockId = schema.value?.converting.find((item) => item.modelId === model.id)?.blockId

    return blockId ? modelById(blockId) : undefined
  }

  /** Whether a migration waiting for an apply changed the model's records, so they cannot be written. */
  function isMigrating(model: Model): boolean {
    return schema.value?.migrating.includes(model.id) ?? false
  }

  /**
   * Whether a field's type is missing (its package is not loaded): the
   * field is locked until it is back, and can only be moved or deleted.
   */
  function isLocked(field: Field): boolean {
    return schema.value?.missingTypes.includes(field.type) ?? false
  }

  /**
   * The package a field type comes from (`pro`, or an extension's name), or
   * null for the core's: the model builder shows it to those who build models.
   */
  function typeOrigin(type: string): string | null {
    return schema.value?.typeOrigins[type] ?? null
  }

  /** The collections and singletons, whose records are content. */
  const contentModels = computed(
    () => schema.value?.models.filter((model) => isContentKind(model.kind)) ?? [],
  )
  /** The form models, while a package offers forms; none otherwise. */
  const formModels = computed(
    () =>
      schema.value?.models.filter((model) => model.kind === 'form' && isShownKind(model.kind)) ??
      [],
  )

  return {
    schema: readonly(schema),
    status: readonly(status),
    /** How many changes are pending (`schema.changes`); null when unknown. */
    pending: readonly(pending),
    /** The editorial menu as the person sees it (`navigation.get`); null until loaded. */
    menu: computed(() => menu.value),
    /** The whole editorial menu, as those who arrange it edit it. */
    navigation: computed(() => schema.value?.navigation ?? { items: [] }),
    /**
     * Whether the structure may change here: schema editing is open, and the
     * files hold nothing that is not applied (edits wait for it).
     */
    editable: computed(() => status.value?.editable === true && status.value.inSync),
    /** Whether the files differ from what this installation applied, or are invalid. */
    outOfSync: computed(() => status.value !== null && !status.value.inSync),
    /** Codes of the content languages, the primary one first. */
    localeCodes: computed(() => schema.value?.locales.map((locale) => locale.code) ?? ['en']),
    contentModels,
    formModels,
    load,
    reset,
    change,
    modelById,
    modelByApiKey,
    menuLabel,
    menuIconName,
    convertingField,
    convertingBlock,
    isMigrating,
    isLocked,
    typeOrigin,
  }
}
