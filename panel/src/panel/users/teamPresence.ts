import { computed, shallowRef } from 'vue'
import { onOperation, operation } from '../../shared/api'
import { userState, type PanelUser } from './users'

/**
 * Whether Settings › Team has anything to manage: a team, which Croon Pro
 * allows, or anyone besides the one administrator Croon Community lets in,
 * such as people a package or backup brought, who wait suspended.
 */
export function showsTeam(team: boolean, people: number): boolean {
  return team || people > 1
}

/** What can activate Croon Pro or end its activation, and with it who may sign in. */
const LICENSE_OPERATIONS = ['license.activate', 'license.remove', 'pro.check', 'updates.check']

/** Whether who has an account, or who may sign in, can be different after this operation. */
export function changesTeam(operation: string): boolean {
  // Its own listing is an operation too.
  if (operation === 'users.list') return false

  return operation.startsWith('users.') || LICENSE_OPERATIONS.includes(operation)
}

const people = shallowRef<PanelUser[] | null>(null)
const team = shallowRef(false)
let listening = false

/**
 * Who has an account and whether a team is allowed, as `users.list` gives
 * them to the people who manage the team, shared by the sidebar (which
 * lists Settings › Team only when it has something to manage) and the
 * notice about suspended people. It loads again after any change to
 * people or to Pro's activation, wherever it was made.
 */
export function useTeamPresence() {
  async function load(): Promise<void> {
    if (!listening) {
      listening = true
      onOperation((name) => {
        if (changesTeam(name)) void load()
      })
    }

    try {
      const answer = await operation<{ users: PanelUser[]; team: boolean }>('users.list')
      people.value = answer.users
      team.value = answer.team
    } catch {
      // Kept as it was: the sidebar and the notice wait for the next load.
    }
  }

  return {
    load,
    /** Whether the sidebar lists Settings › Team; false until loaded. */
    shown: computed(() => people.value !== null && showsTeam(team.value, people.value.length)),
    /** How many people cannot sign in until Croon Pro is active. */
    suspended: computed(
      () => people.value?.filter((user) => userState(user) === 'suspended').length ?? 0,
    ),
  }
}
