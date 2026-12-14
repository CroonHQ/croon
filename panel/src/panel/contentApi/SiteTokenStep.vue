<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'

interface ContentToken {
  id: string
  name: string
  createdAt: string
  lastUsedAt: string | null
}

/**
 * The read tokens sites use: creates one, whose secret goes to the guide
 * once (`created`), and lists the others to revoke them. A content token
 * reads every model and language, so the server refuses roles limited to
 * some of them, and this step says so.
 */
const emit = defineEmits<{ created: [secret: string, id: string]; revoked: [id: string] }>()

const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const errors = useFormErrors(['name'])

const tokens = ref<ContentToken[]>([])
const loadState = ref<'loading' | 'ready' | 'limited' | 'failed'>('loading')
const name = ref('')
const creating = ref(false)
const revoking = ref(false)
const confirming = ref<ContentToken | null>(null)
const confirmOpen = computed({
  get: () => confirming.value !== null,
  set: (open) => {
    if (!open) confirming.value = null
  },
})

async function load(): Promise<void> {
  try {
    tokens.value = (await operation<{ tokens: ContentToken[] }>('contentTokens.list')).tokens
    loadState.value = 'ready'
  } catch (error) {
    loadState.value = error instanceof ApiError && error.status === 403 ? 'limited' : 'failed'
  }
}

async function create(): Promise<void> {
  creating.value = true
  errors.clear()

  try {
    const { secret, token } = await operation<{ secret: string; token: ContentToken }>(
      'contentTokens.create',
      { name: name.value },
    )

    emit('created', secret, token.id)
    toasts.show(t('panel.connectSite.token.created', { name: name.value }))
    name.value = ''
    await load()
  } catch (error) {
    errors.capture(error)
  } finally {
    creating.value = false
  }
}

async function revoke(): Promise<void> {
  const token = confirming.value

  if (!token) return

  revoking.value = true

  try {
    await operation('contentTokens.revoke', { id: token.id })
    emit('revoked', token.id)
    toasts.show(t('panel.connectSite.token.revoked', { name: token.name }))
  } catch {
    toasts.show(t('panel.errors.unexpected'), 'error')
  } finally {
    revoking.value = false
    confirming.value = null
  }

  await load()
}

onMounted(load)
</script>

<template>
  <div class="site-token" :aria-busy="loadState === 'loading'">
    <p v-if="loadState === 'limited'" class="site-token__hint" role="status">
      {{ t('panel.connectSite.token.limited') }}
    </p>
    <p v-else-if="loadState === 'failed'" class="site-token__error" role="alert">
      {{ t('panel.errors.unexpected') }}
    </p>
    <template v-else-if="loadState === 'ready'">
      <form class="site-token__form" novalidate @submit.prevent="create">
        <FormField
          id="site-token-name"
          v-slot="{ describedBy }"
          :label="t('panel.connectSite.token.name')"
          :error="errors.fieldError('name')"
        >
          <input
            id="site-token-name"
            v-model.trim="name"
            maxlength="100"
            autocomplete="off"
            :aria-describedby="describedBy"
            :aria-invalid="Boolean(errors.fieldError('name'))"
          />
        </FormField>
        <AppButton type="submit" variant="secondary" :busy="creating">
          {{ t('panel.connectSite.token.create') }}
        </AppButton>
      </form>
      <p v-if="errors.message.value" class="site-token__error" role="alert">
        {{ errors.message.value }}
      </p>
      <ul v-if="tokens.length > 0" class="site-token__list" role="list">
        <li v-for="token in tokens" :key="token.id" class="site-token__item">
          <span class="site-token__name">{{ token.name }}</span>
          <span class="site-token__hint">
            {{
              token.lastUsedAt
                ? t('panel.connectSite.token.lastUsed', { date: dates.dateTime(token.lastUsedAt) })
                : t('panel.connectSite.token.neverUsed')
            }}
          </span>
          <AppButton
            variant="ghost"
            :aria-label="t('panel.connectSite.token.revokeLabel', { name: token.name })"
            @click="confirming = token"
          >
            {{ t('panel.connectSite.token.revoke') }}
          </AppButton>
        </li>
      </ul>
    </template>
    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="t('panel.connectSite.token.revokeTitle', { name: confirming?.name ?? '' })"
      :action="t('panel.connectSite.token.revokeAction')"
      :busy="revoking"
      @confirm="revoke"
    >
      <p>{{ t('panel.connectSite.token.revokeText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.site-token {
  display: grid;
  gap: var(--space-s);
  min-width: 0;

  &__form {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-s);
    align-items: flex-end;

    > :first-child {
      flex: 0 1 var(--form-width);
      min-width: min(100%, 14rem);
    }
  }

  &__hint,
  &__error {
    margin: 0;
    font-size: var(--text-hint);
  }

  &__hint {
    color: var(--color-muted);
  }

  &__error {
    color: var(--color-danger);
  }

  &__list {
    display: grid;
    margin: 0;
    padding: 0;
    list-style: none;
    border-top: 1px solid var(--color-border);
  }

  &__item {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-s);
    align-items: center;
    padding: var(--space-2xs) 0;
    border-bottom: 1px solid var(--color-border);
  }

  &__name {
    font-weight: 500;
  }

  &__item > :last-child {
    margin-left: auto;
  }
}
</style>
