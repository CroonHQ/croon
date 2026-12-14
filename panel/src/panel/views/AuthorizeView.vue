<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import FormField from '../../shared/components/FormField.vue'
import { invalidReason, readAuthorizeRequest, type InvalidReason } from '../agents/authorizeRequest'
import { useRoles } from '../auth/useRoles'
import { useSession } from '../auth/session'
import ProjectBrand from '../components/ProjectBrand.vue'
import { useProject } from '../project/useProject'
import RoleAbilities from '../roles/RoleAbilities.vue'

interface Preparation {
  client: { name: string }
  redirectHost: string
  loopback: boolean
  /** Where the server says to send the browser when the person declines. */
  refusal: string
}

/** What a connection does with destructive operations; "always" is never offered here. */
const DESTRUCTIVE_CALLS = ['ask', 'never'] as const

/**
 * Where an application such as Claude's or ChatGPT's custom connectors
 * sends people to be let in (the OAuth authorization endpoint): a card
 * outside the panel's frame, since any role reaches it. The server checks
 * the request first, and nothing is ever sent back to the application
 * unless it accepts it. The person sees who asks and where the answer
 * goes, chooses the role (never above their own, and only Admin without
 * Croon Pro) and what it does with
 * destructive operations, and connects it or refuses.
 */
const { t } = useI18n()
const route = useRoute()
const session = useSession()
const project = useProject()
const roleList = useRoles()

const request = readAuthorizeRequest(route.query)
const state = ref<'loading' | 'ready' | 'invalid' | 'failed'>('loading')
const reason = ref<InvalidReason>('incomplete')
const preparation = ref<Preparation | null>(null)
const form = reactive<{ role: string; destructive: (typeof DESTRUCTIVE_CALLS)[number] }>({
  role: '',
  destructive: 'ask',
})
const error = ref('')
const submitting = ref(false)
const leaving = ref(false)

const projectName = computed(() => project.brand.value.name)

async function prepare(): Promise<void> {
  try {
    const [result] = await Promise.all([
      operation<Preparation>('connections.prepare', request),
      roleList.load(),
    ])
    preparation.value = result
    // Editor when the person may hand it out, as the narrowest built-in role; else their first.
    form.role =
      roleList.grantable.value.find((role) => role.id === 'editor')?.id ??
      roleList.grantable.value[0]?.id ??
      ''
    state.value = 'ready'
  } catch (caught) {
    if (caught instanceof ApiError && caught.status === 422) {
      reason.value = invalidReason(caught.errors)
      state.value = 'invalid'
    } else {
      state.value = 'failed'
    }
  }
}

async function connect(): Promise<void> {
  submitting.value = true
  error.value = ''

  try {
    const result = await operation<{ redirect: string }>('connections.authorize', {
      ...request,
      role: form.role,
      destructive: form.destructive,
    })
    leaving.value = true
    window.location.assign(result.redirect)
  } catch (caught) {
    error.value =
      caught instanceof ApiError && caught.reason === 'role_too_high'
        ? t('panel.authorize.roleTooHigh')
        : caught instanceof ApiError && caught.errors.role === 'pro_required'
          ? t('panel.roles.needsPro')
          : t('panel.errors.unexpected')
  } finally {
    submitting.value = false
  }
}

function cancel(): void {
  if (!preparation.value) return

  leaving.value = true
  window.location.assign(preparation.value.refusal)
}

onMounted(prepare)
</script>

<template>
  <main class="authorize" :aria-busy="state === 'loading'">
    <div class="authorize__card">
      <div class="authorize__brand">
        <ProjectBrand :brand="project.brand.value" size="l" :with-name="false" />
      </div>

      <div v-if="state === 'loading'" class="authorize__skeleton">
        <AppSkeleton width="14rem" height="1.5rem" />
        <AppSkeleton width="100%" />
        <AppSkeleton width="80%" />
      </div>

      <template v-else-if="state === 'invalid' || state === 'failed'">
        <h1 class="authorize__title">{{ t('panel.authorize.invalidTitle') }}</h1>
        <p class="authorize__error" role="alert">
          {{
            state === 'failed'
              ? t('panel.errors.unexpected')
              : t(`panel.authorize.invalid.${reason}`)
          }}
        </p>
        <RouterLink class="authorize__back" :to="{ name: 'dashboard' }">
          {{ t('panel.authorize.back') }}
        </RouterLink>
      </template>

      <form v-else-if="preparation" class="authorize__form" novalidate @submit.prevent="connect">
        <h1 class="authorize__title">
          {{ t('panel.authorize.title', { client: preparation.client.name, name: projectName }) }}
        </h1>
        <p class="authorize__text">
          {{ t('panel.authorize.signedInAs', { person: session.actor.value?.name ?? '' }) }}
        </p>
        <p class="authorize__text">
          {{ t('panel.authorize.acts', { client: preparation.client.name, name: projectName }) }}
        </p>
        <p class="authorize__text">
          {{ t('panel.authorize.sentTo') }}
          <strong class="authorize__host">{{ preparation.redirectHost }}</strong>
        </p>
        <p v-if="preparation.loopback" class="authorize__warning">
          {{ t('panel.authorize.loopback') }}
        </p>

        <p v-if="error" class="authorize__error" role="alert">{{ error }}</p>
        <FormField id="authorize-role" v-slot="{ describedBy }" :label="t('panel.authorize.role')">
          <select
            id="authorize-role"
            v-model="form.role"
            :aria-describedby="[describedBy, 'authorize-role-abilities'].filter(Boolean).join(' ')"
          >
            <option v-for="role in roleList.grantable.value" :key="role.id" :value="role.id">
              {{ roleList.nameOf(role.id) }}
            </option>
          </select>
        </FormField>
        <RoleAbilities id="authorize-role-abilities" :role-id="form.role" />
        <FormField
          id="authorize-destructive"
          v-slot="{ describedBy }"
          :label="t('panel.tokens.destructive.label')"
          :hint="t(`panel.tokens.destructive.hints.${form.destructive}`)"
        >
          <select
            id="authorize-destructive"
            v-model="form.destructive"
            :aria-describedby="describedBy"
          >
            <option v-for="value in DESTRUCTIVE_CALLS" :key="value" :value="value">
              {{ t(`panel.tokens.destructive.options.${value}`) }}
            </option>
          </select>
        </FormField>

        <div class="authorize__actions">
          <AppButton type="submit" :busy="submitting || leaving" :disabled="form.role === ''">
            {{ t('panel.authorize.connect') }}
          </AppButton>
          <AppButton variant="secondary" :disabled="submitting || leaving" @click="cancel">
            {{ t('panel.authorize.cancel') }}
          </AppButton>
        </div>
      </form>
    </div>
  </main>
</template>

<style lang="scss" scoped>
.authorize {
  display: grid;
  place-items: center;
  align-content: center;
  min-height: 100vh;
  min-height: 100dvh;
  padding: var(--space-m);
  background: var(--color-surface);

  &__card {
    display: grid;
    gap: var(--space-m);
    width: min(100%, 28rem);
    padding: 1.75rem;
    background: var(--color-background);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow);
  }

  &__form,
  &__skeleton {
    display: grid;
    gap: var(--space-m);
  }

  &__brand {
    display: grid;
    justify-items: start;
  }

  &__title {
    margin: 0;
    font-size: var(--text-xl);
  }

  &__text {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  // The person must see where the answer goes.
  &__host {
    font-family: var(--font-mono);
    font-weight: 600;
    color: var(--color-text);
    overflow-wrap: anywhere;
  }

  &__warning {
    margin: 0;
    padding: var(--space-s);
    font-size: var(--text-s);
    background: var(--color-warning-soft);
    border-radius: var(--radius-m);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
  }

  &__back {
    justify-self: start;
    font-size: var(--text-s);
    color: var(--color-accent-text);
  }
}
</style>
