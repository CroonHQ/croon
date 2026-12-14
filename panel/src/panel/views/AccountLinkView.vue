<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import FormField from '../../shared/components/FormField.vue'
import LanguageSwitcher from '../../shared/components/LanguageSwitcher.vue'
import { useSession, type Actor } from '../auth/session'
import ProjectBrand from '../components/ProjectBrand.vue'
import { useProject } from '../project/useProject'
import { usePreferences } from '../preferences/usePreferences'
import { useSchema } from '../schema/useSchema'
import { useFormErrors } from '../useFormErrors'
import { MINIMUM_PASSWORD_LENGTH } from '../users/users'

/**
 * The page of a one-time link an admin passed on, styled like the sign-in
 * screen with the project's logo and name: accepting an invitation (the
 * person chooses their name and password) or choosing a new password.
 * Once the server accepts, the person is signed in and the panel opens. A
 * link that was used, expired, or replaced says so and offers the sign-in
 * screen, as does the link of someone Croon Community would not let in,
 * which says to ask the administrator for Croon Pro.
 */
const props = defineProps<{ purpose: 'invitation' | 'reset' }>()

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSession()
const project = useProject()
const schema = useSchema()
const preferences = usePreferences()
const { message, capture, clear, fieldError } = useFormErrors(['name', 'password'])

const secret = String(route.params.secret)
const state = ref<'loading' | 'ready' | 'invalid' | 'suspended' | 'failed' | 'done'>('loading')
const email = ref('')
const form = reactive({ name: '', password: '' })
const submitting = ref(false)

onMounted(async () => {
  try {
    const link = await api<{ purpose: string; email: string; name: string }>(
      `/auth/links/${encodeURIComponent(secret)}`,
    )

    if (link.purpose !== props.purpose) {
      state.value = 'invalid'

      return
    }

    email.value = link.email
    form.name = link.name
    state.value = 'ready'
  } catch (error) {
    state.value = refusedState(error) ?? 'failed'
  }
})

/** What a refused link says: it no longer works, or its person may not sign in. */
function refusedState(error: unknown): 'invalid' | 'suspended' | null {
  if (!(error instanceof ApiError)) return null
  if (error.status === 404) return 'invalid'

  return error.reason === 'suspended' ? 'suspended' : null
}

const refusal = computed(() =>
  state.value === 'invalid'
    ? t('panel.accountLink.invalid')
    : state.value === 'suspended'
      ? t('panel.accountLink.suspended')
      : t('panel.errors.unexpected'),
)

async function submit(): Promise<void> {
  submitting.value = true
  clear()

  try {
    const actor = await api<Actor>(`/auth/links/${encodeURIComponent(secret)}`, {
      method: 'POST',
      body: JSON.stringify(props.purpose === 'invitation' ? form : { password: form.password }),
    })
    state.value = 'done'
    // Whoever was signed in before, the panel now belongs to this person.
    schema.reset()
    preferences.reset()
    session.start(actor)
    await router.replace({ name: 'dashboard' })
  } catch (error) {
    const refused = refusedState(error)

    if (refused) {
      state.value = refused
    } else {
      capture(error)
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <main class="account-link" :aria-busy="state === 'loading' || state === 'done'">
    <div class="account-link__card">
      <div class="account-link__brand">
        <ProjectBrand :brand="project.brand.value" size="l" :with-name="false" />
        <h1 class="account-link__title">
          {{
            t(
              purpose === 'invitation'
                ? 'panel.accountLink.joinTitle'
                : 'panel.accountLink.resetTitle',
              { name: project.brand.value.name },
            )
          }}
        </h1>
      </div>

      <template v-if="state === 'loading'">
        <AppSkeleton width="70%" />
        <AppSkeleton height="var(--control-height)" />
      </template>
      <template v-else-if="state === 'invalid' || state === 'suspended' || state === 'failed'">
        <p class="account-link__text" role="alert">
          {{ refusal }}
        </p>
        <RouterLink class="account-link__link" :to="{ name: 'login' }">
          {{ t('panel.accountLink.signIn') }}
        </RouterLink>
      </template>
      <form
        v-else-if="state === 'ready'"
        class="account-link__form"
        novalidate
        @submit.prevent="submit"
      >
        <p class="account-link__text">
          {{
            t(
              purpose === 'invitation'
                ? 'panel.accountLink.joinIntro'
                : 'panel.accountLink.resetIntro',
              { email },
            )
          }}
        </p>
        <p v-if="message" class="account-link__error" role="alert">{{ message }}</p>
        <input
          type="email"
          class="visually-hidden"
          :value="email"
          autocomplete="username"
          readonly
          tabindex="-1"
          aria-hidden="true"
        />
        <FormField
          v-if="purpose === 'invitation'"
          id="account-name"
          :label="t('panel.accountLink.name')"
          :error="fieldError('name')"
        >
          <input
            id="account-name"
            v-model.trim="form.name"
            autocomplete="name"
            maxlength="191"
            required
          />
        </FormField>
        <FormField
          id="account-password"
          v-slot="{ describedBy }"
          :label="
            purpose === 'invitation'
              ? t('panel.accountLink.password')
              : t('panel.accountLink.newPassword')
          "
          :hint="t('panel.accountLink.passwordHint', { min: MINIMUM_PASSWORD_LENGTH })"
          :error="fieldError('password')"
        >
          <input
            id="account-password"
            v-model="form.password"
            type="password"
            autocomplete="new-password"
            :minlength="MINIMUM_PASSWORD_LENGTH"
            :aria-describedby="describedBy"
            :aria-invalid="Boolean(fieldError('password'))"
            required
          />
        </FormField>
        <AppButton type="submit" block :busy="submitting">
          {{
            purpose === 'invitation'
              ? t('panel.accountLink.join')
              : t('panel.accountLink.savePassword')
          }}
        </AppButton>
      </form>
    </div>
    <LanguageSwitcher
      v-if="session.actor.value === null && state !== 'done'"
      :label="t('panel.login.language')"
    />
  </main>
</template>

<style lang="scss" scoped>
.account-link {
  display: grid;
  gap: var(--space-m);
  place-items: center;
  align-content: center;
  min-height: 100vh;
  min-height: 100dvh;
  padding: var(--space-m);
  background: var(--color-surface);

  &__card {
    display: grid;
    gap: var(--space-m);
    width: min(100%, 23rem);
    padding: 1.75rem;
    background: var(--color-background);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow);
  }

  &__form {
    display: grid;
    gap: var(--space-m);
  }

  &__brand {
    display: grid;
    gap: var(--space-s);
    justify-items: start;
    margin-bottom: var(--space-2xs);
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

  &__link {
    font-size: var(--text-s);
    color: var(--color-accent);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}
</style>
