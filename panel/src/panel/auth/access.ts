/**
 * Roles and content scopes as the admin API describes them, and the rules
 * the panel mirrors to show only what someone may do. The server enforces
 * every one of them again.
 */

export const CONTENT_ACTIONS = ['read', 'create', 'edit', 'publish', 'delete'] as const

export type ContentAction = (typeof CONTENT_ACTIONS)[number]

/**
 * What a role may do with a form's records, the submissions it receives:
 * read and delete them, never write them (the server refuses).
 */
export const FORM_ACTIONS = ['read', 'delete'] as const satisfies readonly ContentAction[]

/** Permissions a custom role may grant; people and project settings stay with admins. */
export const CUSTOM_ROLE_PERMISSIONS = [
  'content.manage',
  'forms.manage',
  'media.manage',
  'schema.manage',
  'tokens.manage',
  'operations.view',
  'project.note',
  'ai.use',
  'deploys.trigger',
] as const

/**
 * Those only a package gives a use to: the role editor offers each while a
 * package registers it (`registries.permissions`).
 */
export const PACKAGE_PERMISSIONS: readonly string[] = ['ai.use']

/**
 * Whether the panel shows `permission`: always, or for one only a package
 * gives a use to, while a package registers it (`registered`, the names in
 * `registries.permissions`), so Community never names AI.
 */
export function isOffered(permission: string, registered: readonly string[]): boolean {
  return !PACKAGE_PERMISSIONS.includes(permission) || registered.includes(permission)
}

/**
 * The permissions the role editor offers a custom role: Forms only while
 * a package offers forms, and those only a package gives a use to while
 * one registers them.
 */
export function offeredPermissions(
  registered: readonly string[],
  formsShown: boolean,
): (typeof CUSTOM_ROLE_PERMISSIONS)[number][] {
  return CUSTOM_ROLE_PERMISSIONS.filter(
    (permission) =>
      (permission !== 'forms.manage' || formsShown) && isOffered(permission, registered),
  )
}

export const BUILT_IN_ROLES = ['admin', 'developer', 'editor'] as const

export interface ModelScope {
  modelId: string
  actions: ContentAction[]
}

/** A form a role reaches, with the actions allowed on its submissions. */
export interface FormScope {
  formId: string
  actions: ContentAction[]
}

/**
 * Which content a role reaches: `null` is every model, or every language;
 * and, apart, with the forms permission, which forms (`null` for every one).
 */
export interface ContentScope {
  models: ModelScope[] | null
  locales: string[] | null
  forms: FormScope[] | null
}

export interface Role {
  id: string
  name: string
  description: string
  builtIn: boolean
  permissions: string[]
  scope: ContentScope
  people: number
  tokens: number
  /** Whether the person asking may hand it out, to an API token for example. */
  grantable: boolean
}

/**
 * The roles a person may hand out to an API token or an agent: those the
 * server marks `grantable`, and without a team (Croon Pro) only the
 * administrator's, as the server refuses any other then.
 */
export function grantableRoles<T extends Pick<Role, 'id' | 'grantable'>>(
  roles: readonly T[],
  team: boolean,
): T[] {
  return roles.filter((role) => role.grantable && (team || role.id === 'admin'))
}

export const EVERYTHING: ContentScope = { models: null, locales: null, forms: null }

/** Whether `scope` allows `action` on the records of a model. */
export function allows(scope: ContentScope, modelId: string, action: ContentAction): boolean {
  return (
    scope.models === null ||
    (scope.models.find((entry) => entry.modelId === modelId)?.actions.includes(action) ?? false)
  )
}

/** Whether `scope` allows `action` on the submissions of a form. */
export function allowsForm(scope: ContentScope, formId: string, action: ContentAction): boolean {
  return (
    scope.forms === null ||
    (scope.forms.find((entry) => entry.formId === formId)?.actions.includes(action) ?? false)
  )
}

/**
 * Whether values in `locale` may change; `null` asks about values shared by
 * every language, which only a role with every language may change.
 */
export function editsLocale(scope: ContentScope, locale: string | null): boolean {
  return scope.locales === null || (locale !== null && scope.locales.includes(locale))
}

/**
 * The actions of a model after one is switched on or off: every other
 * action includes reading, so switching one on adds reading, and switching
 * reading off removes them all. Actions stay in their usual order.
 */
export function toggleAction(
  actions: readonly ContentAction[],
  action: ContentAction,
  on: boolean,
): ContentAction[] {
  if (!on) {
    return action === 'read' ? [] : actions.filter((item) => item !== action)
  }

  const next = new Set([...actions, action, 'read' as const])

  return CONTENT_ACTIONS.filter((item) => next.has(item))
}

/**
 * A scope with an action switched on or off for one model; models left
 * without actions drop out.
 */
export function withAction(
  models: readonly ModelScope[],
  modelId: string,
  action: ContentAction,
  on: boolean,
  order: readonly string[],
): ModelScope[] {
  const current = models.find((entry) => entry.modelId === modelId)?.actions ?? []
  const others = models.filter((entry) => entry.modelId !== modelId)
  const actions = toggleAction(current, action, on)
  const next = actions.length > 0 ? [...others, { modelId, actions }] : others

  return next.sort((a, b) => order.indexOf(a.modelId) - order.indexOf(b.modelId))
}

/**
 * Every model of `order` with the same action switched, as the first row
 * of the scope matrix switches one action for all of them.
 */
export function withActionForAll(
  models: readonly ModelScope[],
  action: ContentAction,
  on: boolean,
  order: readonly string[],
): ModelScope[] {
  return order.reduce<ModelScope[]>(
    (scope, modelId) => withAction(scope, modelId, action, on, order),
    [...models],
  )
}

/** Whether every model in `order` has `action`: all, some, or none of them. */
export function actionCoverage(
  models: readonly ModelScope[],
  action: ContentAction,
  order: readonly string[],
): 'all' | 'some' | 'none' {
  const count = order.filter((modelId) =>
    models.find((entry) => entry.modelId === modelId)?.actions.includes(action),
  ).length

  if (count === 0) return 'none'

  return count === order.length ? 'all' : 'some'
}

/**
 * What a role lets people do, for a short summary: its permissions and,
 * with content, how many models it reaches with which actions, and its
 * languages. Names come from the caller, so the summary follows the
 * project's labels.
 */
export interface RoleSummary {
  permissions: string[]
  /** Null without content; else every model, or a count of models for each action. */
  content:
    | null
    | { models: 'all'; actions: ContentAction[] }
    | { models: number; actions: Partial<Record<ContentAction, number>> }
  /** Null for every language. */
  locales: string[] | null
}

/**
 * `registered` names the permissions packages registered: one only a
 * package gives a use to is left out without it (`isOffered`).
 */
export function summarize(
  role: Pick<Role, 'permissions' | 'scope'>,
  registered: readonly string[] = [],
): RoleSummary {
  const permissions = role.permissions.filter(
    (permission) => permission !== 'content.manage' && isOffered(permission, registered),
  )

  if (!role.permissions.includes('content.manage')) {
    return { permissions, content: null, locales: null }
  }

  if (role.scope.models === null) {
    return {
      permissions,
      content: { models: 'all', actions: [...CONTENT_ACTIONS] },
      locales: role.scope.locales,
    }
  }

  const actions: Partial<Record<ContentAction, number>> = {}

  for (const entry of role.scope.models) {
    for (const action of entry.actions) actions[action] = (actions[action] ?? 0) + 1
  }

  return {
    permissions,
    content: { models: role.scope.models.length, actions },
    locales: role.scope.locales,
  }
}
