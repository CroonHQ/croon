/**
 * People as the admin API lists them (`users.list`), how the Users
 * screen tells where each one stands, and how the panel names whoever
 * did something.
 */

/** The shortest password the server accepts, wherever one is chosen (`PasswordRules`). */
export const MINIMUM_PASSWORD_LENGTH = 12

export interface LinkInfo {
  purpose: 'invitation' | 'reset'
  expiresAt: string
}

export interface PanelUser {
  id: string
  email: string
  /** Empty for someone invited without a name, until they choose one. */
  name: string
  role: string
  status: 'active' | 'invited' | 'deactivated'
  lastSignInAt: string | null
  createdAt: string
  /**
   * Active, but kept from signing in because Croon Community lets only its
   * administrator sign in; they sign in again once Croon Pro is active.
   */
  suspended: boolean
  /** Their live one-time link, if any. */
  link: LinkInfo | null
  /** API and content tokens they created, which deleting them hands over or revokes. */
  tokens: number
  /** Publications they planned, which deleting them hands over. */
  schedules: number
}

/** A link just issued: shown once with its secret. */
export interface IssuedLink extends LinkInfo {
  secret: string
  /** Where to open it, from the installation's URL: `/admin/invite/…`. */
  path: string
}

export type UserState = 'active' | 'suspended' | 'invited' | 'expired' | 'deactivated'

/**
 * Where someone stands: active, active but suspended (without a team, only
 * the administrator signs in), invited with a live invitation, invited
 * with one that expired (to be sent a new one), or deactivated.
 */
export function userState(user: Pick<PanelUser, 'status' | 'suspended' | 'link'>): UserState {
  if (user.status === 'active') return user.suspended ? 'suspended' : 'active'
  if (user.status !== 'invited') return user.status

  return user.link?.purpose === 'invitation' ? 'invited' : 'expired'
}

/** What the Users screen calls someone: their name, or their email until they have one. */
export function displayName(user: Pick<PanelUser, 'name' | 'email'>): string {
  return user.name.trim() === '' ? user.email : user.name
}

/** Whoever did something, as the API names them: a person or a token. */
export interface ActorSummary {
  /** Null for a token whose name the reader may not see. */
  name: string | null
}

/**
 * What the panel calls whoever did something: their name, "API token"
 * when a token's name is hidden, or "deleted person" for someone deleted,
 * whose history keeps an empty name.
 */
export function actorName(actor: ActorSummary, t: (key: string) => string): string {
  if (actor.name === null) return t('panel.dashboard.apiToken')

  return actor.name === '' ? t('panel.users.deletedPerson') : actor.name
}
