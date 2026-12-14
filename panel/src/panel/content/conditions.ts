import { fieldConditions } from '../registries'
import { fieldIdsOf, keyBelongsTo, layoutOf, sectionsOf } from '../schema/layout'
import type { Condition, Model, Section } from '../schema/types'

/**
 * The fields and groups of `model` that their conditions hide, by ID, for
 * the values of a record or a block as the form holds them (by API key, a
 * translated field's as `{locale: value}`), in the language shown
 * (`locale`, null inside blocks, whose fields are never translated). A
 * field is hidden when its own condition, or that of the group holding it,
 * does not show it, or when the field a condition reads is hidden itself.
 * The interpreter a package registers says what a condition means; without
 * one, nothing is hidden. A condition read from a field whose type is
 * missing (`missingTypes`, its package not loaded) shows its target, as on
 * the server.
 */
export function hiddenIds(
  model: Model,
  values: Readonly<Record<string, unknown>>,
  locale: string | null,
  missingTypes: readonly string[] = [],
): Set<string> {
  const interpreter = fieldConditions()
  const hidden = new Set<string>()

  if (interpreter === undefined) return hidden

  const fields = new Map(model.fields.map((field) => [field.id, field]))
  const groups = sectionsOf(layoutOf(model)).filter(
    (section): section is Section & { id: string } =>
      section.kind === 'group' && section.id !== undefined,
  )
  const groupOf = new Map(groups.flatMap((group) => fieldIdsOf(group).map((id) => [id, group])))
  const known = new Map<string, boolean>()
  /** IDs being worked out, so a cycle the server would refuse never loops. */
  const working = new Set<string>()

  const valueOf = (fieldId: string): unknown => {
    const field = fields.get(fieldId)
    const value = field === undefined ? null : (values[field.apiKey] ?? null)

    if (field?.localized !== true) return value

    return locale !== null && typeof value === 'object' && value !== null && !Array.isArray(value)
      ? ((value as Record<string, unknown>)[locale] ?? null)
      : null
  }

  const hides = (condition: Condition | null | undefined, translated: boolean): boolean =>
    condition !== null &&
    condition !== undefined &&
    !missingTypes.includes(fields.get(condition.field)?.type ?? '') &&
    (isHidden(condition.field) ||
      !interpreter.shows(condition, model, valueOf, translated ? locale : null))

  /** Whether the field or group `id` is hidden, worked out once. */
  function isHidden(id: string): boolean {
    const answer = known.get(id)

    if (answer !== undefined) return answer
    if (working.has(id)) return false

    working.add(id)

    const group = groups.find((section) => section.id === id)
    const field = fields.get(id)
    let result = false

    if (group !== undefined) {
      const translated = fieldIdsOf(group).some((fieldId) => fields.get(fieldId)?.localized)
      result = hides(group.condition, translated)
    } else if (field !== undefined) {
      const holder = groupOf.get(id)
      result =
        hides(field.condition, field.localized) || (holder !== undefined && isHidden(holder.id))
    }

    working.delete(id)
    known.set(id, result)

    return result
  }

  for (const id of [...groups.map((group) => group.id), ...fields.keys()]) {
    if (isHidden(id)) hidden.add(id)
  }

  return hidden
}

/**
 * `hidden` without the fields named by one of `errorKeys` (such as `url` or
 * `url.ca`, relative to the record or block) and the groups holding them:
 * a field the last save found wrong stays in view, with its error, until
 * the errors change, even when its condition hides it now.
 */
export function withFailingShown(
  model: Model,
  hidden: ReadonlySet<string>,
  errorKeys: readonly string[],
): Set<string> {
  const shown = new Set(hidden)
  const failing = model.fields.filter(
    (field) => hidden.has(field.id) && errorKeys.some((key) => keyBelongsTo(key, field)),
  )

  for (const field of failing) {
    shown.delete(field.id)

    for (const section of sectionsOf(layoutOf(model))) {
      if (section.id !== undefined && fieldIdsOf(section).includes(field.id))
        shown.delete(section.id)
    }
  }

  return shown
}
