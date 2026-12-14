import { computed, shallowRef } from 'vue'
import { operation } from '../../shared/api'
import { i18n } from '../../shared/i18n'
import { BUILT_IN_ROLES, grantableRoles, type Role } from './access'

const roles = shallowRef<Role[]>([])
const team = shallowRef(false)

/**
 * The installation's roles, built-in first, as `roles.list` gives them to
 * the signed-in person: shared by the screens that show or hand out roles,
 * and reloaded by each of them, so a role changed elsewhere shows.
 */
export function useRoles() {
  async function load(): Promise<Role[]> {
    const answer = await operation<{ roles: Role[]; team: boolean }>('roles.list')
    roles.value = answer.roles
    team.value = answer.team

    return roles.value
  }

  /** A role's name: built-in ones in the panel's language, custom ones as their admin named them. */
  function nameOf(id: string): string {
    const { t } = i18n.global

    if ((BUILT_IN_ROLES as readonly string[]).includes(id)) return t(`panel.roles.${id}`)

    return roles.value.find((role) => role.id === id)?.name ?? t('panel.roles.unknown')
  }

  return {
    roles: computed(() => roles.value),
    /** The roles the person may hand out (`grantableRoles`). */
    grantable: computed(() => grantableRoles(roles.value, team.value)),
    /** Whether several people may sign in, each with a role, which needs Croon Pro on the server. */
    team: computed(() => team.value),
    load,
    nameOf,
  }
}
