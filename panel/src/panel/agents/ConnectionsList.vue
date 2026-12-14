<script setup lang="ts">
import { Bot } from '@lucide/vue'
import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useRoles } from '../auth/useRoles'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'

interface Connection {
  id: string
  client: string
  userId: string
  userName: string
  role: string
  destructive: 'ask' | 'never'
  createdAt: string
  lastUsedAt: string | null
  /** Whether the viewer connected it, as opposed to someone whose connections they may manage. */
  own: boolean
}

/**
 * The agents connected by signing in here, such as Claude's or ChatGPT's
 * custom connectors: the person's own, or everyone's for those who manage
 * API tokens. Each shows its role, when it was connected and last used,
 * and can be disconnected, which ends its access at once. The column of
 * who connected it appears only when the list holds someone else's. With
 * `own`, as on the person's account, it lists only those they connected.
 */
const props = defineProps<{ own?: boolean }>()

const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const roleList = useRoles()

const connections = ref<Connection[]>([])
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
/** The connection whose disconnection is being confirmed. */
const confirming = ref<Connection | null>(null)
const disconnecting = ref(false)
const error = ref('')
const confirmOpen = computed({
  get: () => confirming.value !== null,
  set: (open) => {
    if (!open) confirming.value = null
  },
})
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))
const root = useTemplateRef('root')
const showOwner = computed(() => connections.value.some((connection) => !connection.own))

async function load(): Promise<void> {
  try {
    const [list] = await Promise.all([
      operation<{ connections: Connection[] }>('connections.list'),
      roleList.load(),
    ])
    connections.value = props.own
      ? list.connections.filter((connection) => connection.own)
      : list.connections
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function disconnect(): Promise<void> {
  const connection = confirming.value

  if (!connection) return

  disconnecting.value = true
  error.value = ''

  try {
    await operation('connections.revoke', { id: connection.id })
    toasts.show(t('panel.connections.disconnected', { name: connection.client }))
  } catch (caught) {
    error.value =
      caught instanceof ApiError && caught.status === 404 ? '' : t('panel.errors.unexpected')
  } finally {
    disconnecting.value = false
    confirming.value = null
  }

  await load()
  // The row and its button are gone: focus moves to the list.
  await nextTick()
  root.value?.focus()
}

onMounted(load)
</script>

<template>
  <div ref="root" class="connections" tabindex="-1" :aria-busy="loadState === 'loading'">
    <p v-if="error" class="connections__error" role="alert">{{ error }}</p>
    <p v-if="loadState === 'failed'" class="connections__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <EmptyState
      v-else-if="loadState === 'ready' && connections.length === 0"
      :icon="Bot"
      :title="t('panel.connections.empty')"
    />
    <div v-else-if="connections.length > 0 || showSkeleton" class="connections__table-wrapper">
      <table class="connections__table">
        <thead>
          <tr>
            <th scope="col">{{ t('panel.connections.application') }}</th>
            <th v-if="showOwner" scope="col">{{ t('panel.connections.connectedBy') }}</th>
            <th scope="col">{{ t('panel.connections.role') }}</th>
            <th scope="col">{{ t('panel.connections.connected') }}</th>
            <th scope="col">{{ t('panel.connections.lastUsed') }}</th>
            <th scope="col">
              <span class="visually-hidden">{{ t('panel.connections.actions') }}</span>
            </th>
          </tr>
        </thead>
        <tbody v-if="loadState === 'loading'">
          <tr v-for="row in 2" :key="row">
            <td><AppSkeleton width="8rem" /></td>
            <td v-if="showOwner"><AppSkeleton width="6rem" /></td>
            <td><AppSkeleton width="4rem" /></td>
            <td><AppSkeleton width="7rem" /></td>
            <td><AppSkeleton width="7rem" /></td>
            <td><AppSkeleton width="5rem" /></td>
          </tr>
        </tbody>
        <tbody v-else>
          <tr v-for="connection in connections" :key="connection.id">
            <td class="connections__name">{{ connection.client }}</td>
            <td v-if="showOwner">{{ connection.userName }}</td>
            <td>
              {{ roleList.nameOf(connection.role) }}
              <span v-if="connection.destructive === 'never'" class="connections__badge">{{
                t('panel.tokens.destructive.badges.never')
              }}</span>
            </td>
            <td>{{ dates.dateTime(connection.createdAt) }}</td>
            <td>
              {{
                connection.lastUsedAt
                  ? dates.dateTime(connection.lastUsedAt)
                  : t('panel.connections.never')
              }}
            </td>
            <td>
              <div class="connections__row-actions">
                <AppButton variant="secondary" @click="confirming = connection">
                  {{ t('panel.connections.disconnect', { name: connection.client }) }}
                </AppButton>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="t('panel.connections.disconnectTitle', { name: confirming?.client ?? '' })"
      :action="t('panel.connections.disconnectAction')"
      :busy="disconnecting"
      @confirm="disconnect"
    >
      <p>{{ t('panel.connections.disconnectText') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.connections {
  display: grid;
  gap: var(--space-s);

  &__error {
    margin: 0;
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

  &__badge {
    margin-left: var(--space-xs);
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    background: var(--color-neutral-soft);
    border-radius: 999px;
  }

  &__row-actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
