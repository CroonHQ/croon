import { i18n } from '../../shared/i18n'
import { summarize, type ContentScope, type Role } from '../auth/access'
import { registries } from '../registries'
import type { Locale, Model } from '../schema/types'

/** A list as people write it in the panel's language: "A, B, and C". */
function list(items: string[]): string {
  return new Intl.ListFormat(i18n.global.locale.value, { type: 'conjunction' }).format(items)
}

/** A built-in role's description in the panel's language, or a custom role's own. */
export function roleDescription(role: Pick<Role, 'id' | 'builtIn' | 'description'>): string {
  return role.builtIn ? i18n.global.t(`panel.roles.descriptions.${role.id}`) : role.description
}

/**
 * Languages by the names the project gives them, as a list in the panel's
 * language ("Català and English"); one the project no longer has keeps
 * its code.
 */
export function languageNames(
  codes: readonly string[],
  locales: readonly Pick<Locale, 'code' | 'name'>[],
): string {
  return list(codes.map((code) => locales.find((item) => item.code === code)?.name ?? code))
}

/**
 * What a role lets people do, in a few short sentences for the Roles screen
 * and the role editor: its permissions, the content it reaches, and the
 * languages it edits. Models and languages are named as the project names
 * them; those it no longer has are left out by the server. A permission
 * only a package gives a use to is named only while one registers it.
 */
export function describeRole(
  role: Pick<Role, 'permissions' | 'scope'>,
  models: readonly Pick<Model, 'id' | 'label'>[],
  locales: readonly Pick<Locale, 'code' | 'name'>[],
  registered: readonly string[] = registries.permissions.all().map(({ name }) => name),
): string[] {
  const { t } = i18n.global
  const summary = summarize(role, registered)
  const sentences: string[] = []

  if (summary.content === null && summary.permissions.length === 0) {
    return [t('panel.roles.summary.nothing')]
  }

  if (summary.content !== null) {
    sentences.push(contentSentence(role.scope, models))
    sentences.push(
      summary.locales === null
        ? t('panel.roles.summary.everyLanguage')
        : t('panel.roles.summary.someLanguages', {
            languages: languageNames(summary.locales, locales),
          }),
    )
  }

  if (summary.permissions.length > 0) {
    sentences.push(
      t(summary.content === null ? 'panel.roles.summary.only' : 'panel.roles.summary.also', {
        permissions: list(summary.permissions.map((name) => t(`panel.permissions.${name}.name`))),
      }),
    )
  }

  return sentences
}

/**
 * The models a scope reaches and what it does with them: every model, or
 * the models that share each set of actions.
 */
function contentSentence(
  scope: ContentScope,
  models: readonly Pick<Model, 'id' | 'label'>[],
): string {
  const { t } = i18n.global

  if (scope.models === null) return t('panel.roles.summary.everyModel')

  const groups = new Map<string, string[]>()

  for (const entry of scope.models) {
    const label = models.find((model) => model.id === entry.modelId)?.label ?? entry.modelId
    const actions = list(entry.actions.map((action) => t(`panel.roles.verbs.${action}`)))
    groups.set(actions, [...(groups.get(actions) ?? []), label])
  }

  return [...groups]
    .map(([actions, labels]) => t('panel.roles.summary.models', { actions, models: list(labels) }))
    .join(' ')
}
