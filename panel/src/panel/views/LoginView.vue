<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { api, ApiError } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import FormField from '../../shared/components/FormField.vue'
import LanguageSwitcher from '../../shared/components/LanguageSwitcher.vue'
import { useSession, type Actor } from '../auth/session'
import ForgotPasswordDialog from '../components/ForgotPasswordDialog.vue'
import ProjectBrand from '../components/ProjectBrand.vue'
import RecoveryForm from '../components/RecoveryForm.vue'
import { useProject } from '../project/useProject'

/**
 * The sign-in screen, with the project's logo and name, in the browser's
 * language until the person's own preference loads (a menu below changes
 * it). Once the server accepts the credentials the form goes away at once,
 * while the panel loads behind it. "Forgot your password?" asks for a
 * reset link by email, or, where email is off, says to ask an admin or to
 * open the recovery file. While that file (`storage/recover`) is open, the
 * screen asks for a new administrator password instead (`RecoveryForm`).
 * Someone Croon Community keeps from signing in is told to ask the
 * administrator for Croon Pro. Opened with `?restored` after a backup was
 * restored, which signs everyone out, it says with what to sign in.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSession()
const project = useProject()

const form = reactive({ email: '', password: '' })
const error = ref('')
const submitting = ref(false)
const signedIn = ref(false)
const forgetting = ref(false)
const recovering = ref(false)

onMounted(async () => {
  try {
    recovering.value = (await api<{ open: boolean }>('/auth/recover')).open
  } catch {
    // Signing in works the same without the recovery check.
  }
})

/** Opens the panel where the person was going, once signed in. */
async function enter(): Promise<void> {
  signedIn.value = true
  const redirect = route.query.redirect
  await router.replace(typeof redirect === 'string' && redirect.startsWith('/') ? redirect : '/')
}

async function submit(): Promise<void> {
  submitting.value = true
  error.value = ''

  try {
    await session.signIn(form.email, form.password)
    await enter()
  } catch (caught) {
    signedIn.value = false
    error.value = signInError(caught)
  } finally {
    submitting.value = false
  }
}

function signInError(caught: unknown): string {
  if (!(caught instanceof ApiError)) return t('panel.errors.unexpected')
  if (caught.status === 401) return t('panel.login.invalid')
  if (caught.status === 429) return t('panel.login.throttled')

  return caught.reason === 'suspended' ? t('panel.login.suspended') : t('panel.errors.unexpected')
}

async function recovered(actor: Actor): Promise<void> {
  session.start(actor)
  await enter()
}
</script>

<template>
  <main class="login" :aria-busy="signedIn">
    <div v-if="!signedIn && recovering" class="login__form">
      <div class="login__brand">
        <ProjectBrand :brand="project.brand.value" size="l" :with-name="false" />
        <h1 class="login__title">{{ t('panel.login.recover.title') }}</h1>
      </div>
      <RecoveryForm @signed-in="recovered" @closed="recovering = false" />
    </div>
    <form v-else-if="!signedIn" class="login__form" novalidate @submit.prevent="submit">
      <div class="login__brand">
        <ProjectBrand :brand="project.brand.value" size="l" :with-name="false" />
        <h1 class="login__title">
          {{ t('panel.login.title', { name: project.brand.value.name }) }}
        </h1>
      </div>
      <AppNotice v-if="route.query.restored !== undefined" tone="success">
        {{ t('panel.login.restored') }}
      </AppNotice>
      <p v-if="error" class="login__error" role="alert">{{ error }}</p>
      <FormField id="login-email" :label="t('panel.login.email')">
        <input
          id="login-email"
          v-model.trim="form.email"
          type="email"
          autocomplete="username"
          required
        />
      </FormField>
      <FormField id="login-password" :label="t('panel.login.password')">
        <input
          id="login-password"
          v-model="form.password"
          type="password"
          autocomplete="current-password"
          required
        />
      </FormField>
      <button type="button" class="login__forgot" @click="forgetting = true">
        {{ t('panel.login.forgot.link') }}
      </button>
      <AppButton type="submit" block :busy="submitting">{{ t('panel.login.submit') }}</AppButton>
    </form>
    <LanguageSwitcher v-if="!signedIn" :label="t('panel.login.language')" />
    <ForgotPasswordDialog
      v-model:open="forgetting"
      :email="form.email"
      :available="project.passwordReset.value !== false"
    />
  </main>
</template>

<style lang="scss" scoped>
.login {
  display: grid;
  gap: var(--space-m);
  place-items: center;
  align-content: center;
  min-height: 100vh;
  min-height: 100dvh;
  padding: var(--space-m);
  background: var(--color-surface);

  &__form {
    display: grid;
    gap: var(--space-m);
    width: min(100%, 23rem);
    padding: 1.75rem;
    background: var(--color-background);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-xl);
    box-shadow: var(--shadow);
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

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  // Quiet, under the password it is about.
  &__forgot {
    justify-self: start;
    margin-top: calc(var(--space-xs) * -1);
    padding: 0;
    font: inherit;
    font-size: var(--text-s);
    color: var(--color-accent);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      text-decoration: underline;
    }
  }
}
</style>
