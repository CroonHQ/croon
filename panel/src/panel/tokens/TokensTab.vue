<script setup lang="ts">
import { ExternalLink, KeyRound } from '@lucide/vue'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import FormField from '../../shared/components/FormField.vue'
import { config } from '../../shared/config'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useRoles } from '../auth/useRoles'
import TabIntro from '../components/TabIntro.vue'
import { useDateFormat } from '../preferences/usePreferences'
import RoleAbilities from '../roles/RoleAbilities.vue'
import { useToasts } from '../toasts'

/** What a token does with destructive operations outside development. */
type DestructiveCalls = 'never' | 'ask' | 'always'

const DESTRUCTIVE_CALLS: readonly DestructiveCalls[] = ['ask', 'never', 'always']

interface ApiToken {
  id: string
  name: string
  role: string
  readOnly: boolean
  destructive: DestructiveCalls
  createdAt: string
  lastUsedAt: string | null
}

/**
 * Settings › Integrations › API tokens, for agents and integrations:
 * create one with a role the person may hand out (built-in or custom, and
 * only Admin without Croon Pro; its secret is shown once), choose what it does with destructive operations
 * outside development (ask the person first, never, or always), and
 * revoke those the person's access covers. A link
 * opens the admin API's OpenAPI document, which the session may read.
 */
const openApiUrl = `${config.apiBase}/admin/openapi.json`
const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const roleList = useRoles()

const tokens = ref<ApiToken[]>([])
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const form = reactive<{
  name: string
  role: string
  readOnly: boolean
  destructive: DestructiveCalls
}>({
  name: '',
  role: '',
  readOnly: false,
  destructive: 'ask',
})
const errors = ref<Record<string, string>>({})
const formError = ref('')
const creating = ref(false)
const newSecret = ref('')
// How long "Copied" stays on the button before it offers to copy again.
const COPIED_RESET_DELAY = 3000

const copied = ref(false)
let copiedTimer: ReturnType<typeof setTimeout> | undefined
const copyFailed = ref(false)
/** The token whose revocation is being confirmed. */
const confirmingRevoke = ref<ApiToken | null>(null)
const revoking = ref(false)
const revokeOpen = computed({
  get: () => confirmingRevoke.value !== null,
  set: (open) => {
    if (!open) confirmingRevoke.value = null
  },
})
const listError = ref('')
const secretBox = useTemplateRef('secretBox')
const header = useTemplateRef('header')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))

async function load(): Promise<void> {
  try {
    const [list] = await Promise.all([
      operation<{ tokens: ApiToken[] }>('tokens.list'),
      roleList.load(),
    ])
    tokens.value = list.tokens
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

async function create(): Promise<void> {
  creating.value = true
  errors.value = {}
  formError.value = ''

  try {
    const result = await operation<{ secret: string }>('tokens.create', form)
    newSecret.value = result.secret
    copied.value = false
    copyFailed.value = false
    toasts.show(t('panel.tokens.createdMessage', { name: form.name }))
    form.name = ''
    form.readOnly = false
    form.destructive = 'ask'
    await load()
    await nextTick()
    secretBox.value?.focus()
  } catch (error) {
    if (error instanceof ApiError && Object.keys(error.errors).length > 0) {
      errors.value = error.errors
    } else {
      formError.value = t('panel.errors.unexpected')
    }
  } finally {
    creating.value = false
  }
}

async function copySecret(): Promise<void> {
  try {
    // The Clipboard API exists only on HTTPS; plain HTTP falls back to manual copy.
    if (!('clipboard' in navigator)) throw new Error('Clipboard unavailable')
    await navigator.clipboard.writeText(newSecret.value)
    copied.value = true
    clearTimeout(copiedTimer)
    copiedTimer = setTimeout(() => (copied.value = false), COPIED_RESET_DELAY)
  } catch {
    copyFailed.value = true
  }
}

onBeforeUnmount(() => clearTimeout(copiedTimer))

async function revoke(): Promise<void> {
  const token = confirmingRevoke.value

  if (!token) return

  revoking.value = true
  listError.value = ''

  try {
    await operation('tokens.revoke', { id: token.id })
    toasts.show(t('panel.tokens.revokedMessage', { name: token.name }))
  } catch (error) {
    listError.value =
      error instanceof ApiError && error.status === 403
        ? t('panel.tokens.revokeDenied')
        : error instanceof ApiError && error.status === 404
          ? ''
          : t('panel.errors.unexpected')
  } finally {
    revoking.value = false
    confirmingRevoke.value = null
  }

  await load()
  await nextTick()
  header.value?.focus()
}

function fieldError(field: string): string | undefined {
  const code = errors.value[field]

  if (code === undefined) return undefined

  return field === 'role' && code === 'pro_required'
    ? t('panel.roles.needsPro')
    : t(`panel.errors.${code}`)
}

/** Editor when the person may hand it out, as the narrowest built-in role; else their first. */
function defaultRole(): string {
  const grantable = roleList.grantable.value

  return grantable.find((role) => role.id === 'editor')?.id ?? grantable[0]?.id ?? ''
}

onMounted(async () => {
  await load()
  form.role = defaultRole()
})
</script>

<template>
  <div class="tokens" :aria-busy="loadState === 'loading'">
    <div class="tokens__body">
      <TabIntro ref="header" :description="t('panel.tokens.intro')">
        <template #actions>
          <a class="tokens__link" :href="openApiUrl" target="_blank" rel="noopener">
            <AppIcon :icon="ExternalLink" :size="14" />
            {{ t('panel.tokens.openApi') }}
            <span class="visually-hidden">{{ t('panel.common.newTab') }}</span>
          </a>
        </template>
      </TabIntro>

      <div v-if="newSecret" ref="secretBox" class="tokens__secret" tabindex="-1">
        <p class="tokens__secret-text">{{ t('panel.tokens.secretOnce') }}</p>
        <code class="tokens__secret-value">{{ newSecret }}</code>
        <p v-if="copyFailed" class="tokens__hint">{{ t('panel.tokens.copyManually') }}</p>
        <div class="tokens__secret-actions">
          <AppButton variant="secondary" @click="copySecret">
            {{ copied ? t('panel.tokens.copied') : t('panel.tokens.copy') }}
          </AppButton>
          <AppButton variant="secondary" @click="newSecret = ''">{{
            t('panel.tokens.done')
          }}</AppButton>
        </div>
      </div>

      <form class="tokens__form" novalidate @submit.prevent="create">
        <h2 class="tokens__subtitle">{{ t('panel.tokens.create') }}</h2>
        <p v-if="formError" class="tokens__error" role="alert">{{ formError }}</p>
        <FormField
          id="token-name"
          v-slot="{ describedBy }"
          :label="t('panel.tokens.name')"
          :hint="t('panel.tokens.nameHint')"
          :error="fieldError('name')"
        >
          <input
            id="token-name"
            v-model.trim="form.name"
            :aria-describedby="describedBy"
            :aria-invalid="Boolean(fieldError('name'))"
            maxlength="100"
            required
          />
        </FormField>
        <FormField
          id="token-role"
          v-slot="{ describedBy }"
          :label="t('panel.tokens.role')"
          :error="fieldError('role')"
        >
          <select
            id="token-role"
            v-model="form.role"
            :aria-describedby="[describedBy, 'token-role-abilities'].filter(Boolean).join(' ')"
          >
            <option v-for="role in roleList.grantable.value" :key="role.id" :value="role.id">
              {{ roleList.nameOf(role.id) }}
            </option>
          </select>
        </FormField>
        <RoleAbilities id="token-role-abilities" :role-id="form.role" />
        <label class="tokens__check">
          <AppSwitch v-model="form.readOnly" />
          {{ t('panel.tokens.readOnly') }}
        </label>
        <FormField
          v-if="!form.readOnly"
          id="token-destructive"
          v-slot="{ describedBy }"
          :label="t('panel.tokens.destructive.label')"
          :hint="t(`panel.tokens.destructive.hints.${form.destructive}`)"
          :error="fieldError('destructive')"
        >
          <select id="token-destructive" v-model="form.destructive" :aria-describedby="describedBy">
            <option v-for="value in DESTRUCTIVE_CALLS" :key="value" :value="value">
              {{ t(`panel.tokens.destructive.options.${value}`) }}
            </option>
          </select>
        </FormField>
        <div>
          <AppButton type="submit" :busy="creating">{{ t('panel.tokens.submit') }}</AppButton>
        </div>
      </form>

      <p v-if="listError" class="tokens__error" role="alert">{{ listError }}</p>
      <p v-if="loadState === 'failed'" class="tokens__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <EmptyState
        v-else-if="loadState === 'ready' && tokens.length === 0"
        :icon="KeyRound"
        :title="t('panel.tokens.empty')"
      />
      <div v-else-if="tokens.length > 0 || showSkeleton" class="tokens__table-wrapper">
        <table class="tokens__table">
          <thead>
            <tr>
              <th scope="col">{{ t('panel.tokens.name') }}</th>
              <th scope="col">{{ t('panel.tokens.role') }}</th>
              <th scope="col">{{ t('panel.tokens.created') }}</th>
              <th scope="col">{{ t('panel.tokens.lastUsed') }}</th>
              <th scope="col">
                <span class="visually-hidden">{{ t('panel.tokens.actions') }}</span>
              </th>
            </tr>
          </thead>
          <tbody v-if="loadState === 'loading'">
            <tr v-for="row in 3" :key="row">
              <td><AppSkeleton width="8rem" /></td>
              <td><AppSkeleton width="4rem" /></td>
              <td><AppSkeleton width="7rem" /></td>
              <td><AppSkeleton width="7rem" /></td>
              <td><AppSkeleton width="5rem" /></td>
            </tr>
          </tbody>
          <tbody v-else>
            <tr v-for="token in tokens" :key="token.id">
              <td class="tokens__name">{{ token.name }}</td>
              <td>
                {{ roleList.nameOf(token.role) }}
                <span v-if="token.readOnly" class="tokens__badge">{{
                  t('panel.tokens.readOnlyBadge')
                }}</span>
                <span v-else-if="token.destructive !== 'ask'" class="tokens__badge">{{
                  t(`panel.tokens.destructive.badges.${token.destructive}`)
                }}</span>
              </td>
              <td>{{ dates.dateTime(token.createdAt) }}</td>
              <td>
                {{ token.lastUsedAt ? dates.dateTime(token.lastUsedAt) : t('panel.tokens.never') }}
              </td>
              <td>
                <div class="tokens__row-actions">
                  <AppButton variant="secondary" @click="confirmingRevoke = token">
                    {{ t('panel.tokens.revoke', { name: token.name }) }}
                  </AppButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <ConfirmDialog
      v-model:open="revokeOpen"
      :title="t('panel.tokens.revokeTitle', { name: confirmingRevoke?.name ?? '' })"
      :action="t('panel.tokens.revokeAction')"
      :busy="revoking"
      @confirm="revoke"
    >
      <p>{{ t('panel.tokens.revokeText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.tokens {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  &__secret {
    display: grid;
    gap: var(--space-s);
    padding: var(--space-m);
    background: var(--color-accent-soft);
    border: 1px solid var(--color-accent);
    border-radius: var(--radius-l);

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__secret-text {
    margin: 0;
    font-weight: 500;
  }

  &__secret-value {
    padding: var(--space-xs) var(--space-s);
    user-select: all;
    overflow-wrap: anywhere;
    background: var(--color-input);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__secret-actions {
    display: flex;
    gap: var(--space-xs);
  }

  // As wide as the column, like the table under it; its controls keep the
  // measure of a settings form.
  &__form {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-m);
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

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

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__link {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    font-size: var(--text-hint);
    color: var(--color-accent-text);
  }

  &__row-actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
