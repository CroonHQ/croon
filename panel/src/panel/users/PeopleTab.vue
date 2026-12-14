<script setup lang="ts">
import { Trash2 } from '@lucide/vue'
import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import { useRoles } from '../auth/useRoles'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import TabIntro from '../components/TabIntro.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import { displayName, userState, type PanelUser, type UserState } from './users'

/**
 * Settings › Team › Users in Croon Community, for admins: everyone who has
 * or had an account, with their role, where they stand, and when they last
 * signed in. Without a team (Croon Pro), only the administrator signs in:
 * a notice says so, and the others show as suspended, keeping their
 * account and role until Pro is active. People are only deleted here,
 * handing their tokens and planned publications to someone who signs in,
 * or revoking the tokens; inviting people and changing roles are Pro's,
 * whose tab replaces this one (`registries.people`). The server refuses
 * deleting oneself, and the list does not offer it.
 */
const { t, te } = useI18n()
const dates = useDateFormat()
const session = useSession()
const toasts = useToasts()
const roleList = useRoles()

const users = ref<PanelUser[]>([])
const team = ref(true)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const header = useTemplateRef('header')
const busy = ref(false)

/** The person being deleted, who takes over what runs in their name ('' for nobody), and why the server refused. */
const deleting = ref<PanelUser | null>(null)
const heir = ref('')
const deleteError = ref('')
const deleteOpen = computed({
  get: () => deleting.value !== null,
  set: (open: boolean) => {
    if (!open) deleting.value = null
  },
})

/** Who can take over a person's tokens and planned publications: anyone else who signs in. */
const heirs = computed(() =>
  users.value.filter((user) => userState(user) === 'active' && user.id !== deleting.value?.id),
)

async function load(): Promise<void> {
  try {
    const [list] = await Promise.all([
      operation<{ users: PanelUser[]; team: boolean }>('users.list'),
      roleList.load(),
    ])
    users.value = list.users
    team.value = list.team
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

function menuItems(): ActionMenuItem<'delete'>[] {
  return [{ key: 'delete', label: t('panel.users.delete'), icon: Trash2, danger: true }]
}

function confirmDelete(user: PanelUser): void {
  deleteError.value = ''
  heir.value = session.actor.value?.id ?? ''
  deleting.value = user
}

async function remove(): Promise<void> {
  const user = deleting.value

  if (!user) return

  busy.value = true
  deleteError.value = ''

  try {
    const handsOver = user.tokens + user.schedules > 0 && heir.value !== ''
    await operation(
      'users.delete',
      handsOver ? { id: user.id, transferTo: heir.value } : { id: user.id },
    )
    toasts.show(t('panel.users.deleted', { name: displayName(user) }))
    deleting.value = null
  } catch (error) {
    deleteError.value =
      error instanceof ApiError && error.reason && te(`panel.reasons.${error.reason}`)
        ? t(`panel.reasons.${error.reason}`)
        : t('panel.errors.unexpected')
    return
  } finally {
    busy.value = false
  }

  await load()
  await nextTick()
  header.value?.focus()
}

function stateLabel(user: PanelUser): string {
  const state = userState(user)

  return state === 'invited' && user.link
    ? t('panel.users.states.invitedUntil', { date: dates.dateTime(user.link.expiresAt) })
    : t(`panel.users.states.${state}`)
}

const STATE_TONES: Record<UserState, string> = {
  active: 'success',
  suspended: 'warning',
  invited: 'accent',
  expired: 'warning',
  deactivated: 'neutral',
}

onMounted(load)
</script>

<template>
  <div class="people" :aria-busy="loadState === 'loading'">
    <TabIntro ref="header" :description="t('panel.users.listIntro')" />

    <AppNotice v-if="loadState === 'ready' && !team">
      {{ t('panel.users.communityNotice') }}
    </AppNotice>

    <p v-if="loadState === 'failed'" class="people__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <div v-else-if="users.length > 0 || showSkeleton" class="people__table-wrapper">
      <table class="people__table">
        <thead>
          <tr>
            <th scope="col">{{ t('panel.users.name') }}</th>
            <th scope="col">{{ t('panel.users.email') }}</th>
            <th scope="col">{{ t('panel.users.role') }}</th>
            <th scope="col">{{ t('panel.users.status') }}</th>
            <th scope="col">{{ t('panel.users.lastSignIn') }}</th>
            <th scope="col">
              <span class="visually-hidden">{{ t('panel.users.actions') }}</span>
            </th>
          </tr>
        </thead>
        <tbody v-if="loadState === 'loading'">
          <tr v-for="row in 3" :key="row">
            <td><AppSkeleton width="8rem" /></td>
            <td><AppSkeleton width="10rem" /></td>
            <td><AppSkeleton width="5rem" /></td>
            <td><AppSkeleton width="5rem" /></td>
            <td><AppSkeleton width="7rem" /></td>
            <td />
          </tr>
        </tbody>
        <tbody v-else>
          <tr v-for="user in users" :key="user.id">
            <th scope="row" class="people__name">
              <span class="people__title">
                <span>{{ user.name || '—' }}</span>
                <span v-if="user.id === session.actor.value?.id" class="people__you">
                  {{ t('panel.users.you') }}
                </span>
              </span>
            </th>
            <td>{{ user.email }}</td>
            <td>{{ roleList.nameOf(user.role) }}</td>
            <td>
              <span class="people__state" :class="`people__state--${STATE_TONES[userState(user)]}`">
                {{ stateLabel(user) }}
              </span>
            </td>
            <td>
              {{ user.lastSignInAt ? dates.dateTime(user.lastSignInAt) : t('panel.users.never') }}
            </td>
            <td class="people__menu">
              <ActionMenu
                v-if="user.id !== session.actor.value?.id"
                :label="t('panel.users.menu', { name: displayName(user) })"
                :items="menuItems()"
                :disabled="busy"
                @select="confirmDelete(user)"
              />
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t('panel.users.deleteTitle', { name: deleting ? displayName(deleting) : '' })"
      :action="t('panel.users.delete')"
      :type-to-confirm="deleting ? displayName(deleting) : ''"
      :busy="busy"
      :error="deleteError"
      @confirm="remove"
    >
      <p>{{ t('panel.users.deleteText') }}</p>
      <FormField
        v-if="deleting && deleting.tokens + deleting.schedules > 0"
        id="user-heir"
        v-slot="{ describedBy }"
        :label="t('panel.users.heir')"
        :hint="
          t('panel.users.heirHint', {
            tokens: t('panel.users.tokenCount', deleting.tokens),
            schedules: t('panel.users.scheduleCount', deleting.schedules),
          })
        "
      >
        <select id="user-heir" v-model="heir" :aria-describedby="describedBy">
          <option v-for="person in heirs" :key="person.id" :value="person.id">
            {{ displayName(person) }}
          </option>
          <option value="">{{ t('panel.users.noHeir') }}</option>
        </select>
      </FormField>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.people {
  display: grid;
  gap: var(--space-m);
  padding-bottom: var(--space-xl);

  &__error {
    margin: 0 0 var(--space-s);
    color: var(--color-danger);
  }

  &__table-wrapper {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;
  }

  &__table &__name {
    font-weight: 500;
    color: var(--color-text);
  }

  &__title {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
  }

  &__you {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    font-weight: 400;
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: 999px;
  }

  &__state {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;
    padding: 0.0625rem var(--space-xs) 0.0625rem 0.375rem;
    font-size: var(--text-xs);
    font-weight: 500;
    border-radius: 999px;

    &::before {
      width: 0.375rem;
      height: 0.375rem;
      background: currentcolor;
      border-radius: 50%;
      content: '';
    }

    &--success {
      color: var(--color-success);
      background: var(--color-success-soft);
    }

    &--accent {
      color: var(--color-accent);
      background: var(--color-accent-soft);
    }

    &--warning {
      color: var(--color-warning);
      background: var(--color-warning-soft);
    }

    &--neutral {
      color: var(--color-muted);
      background: var(--color-neutral-soft);
    }
  }

  &__menu {
    width: 1%;
    text-align: right;
  }
}
</style>
