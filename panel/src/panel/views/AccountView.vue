<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import ConnectionsList from '../agents/ConnectionsList.vue'
import { useSession } from '../auth/session'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { MINIMUM_PASSWORD_LENGTH } from '../users/users'

/**
 * The signed-in person's own account, opened from the menu under their
 * name: their name and email, which nobody else may have, and their
 * password, and the agents connected as them, which they can disconnect.
 * A new email or password
 * needs the current password (wrong guesses are throttled); a new
 * password signs them out everywhere else.
 */
const { t } = useI18n()
const session = useSession()
const toasts = useToasts()
const profileErrors = useFormErrors(['name', 'email', 'currentPassword'])
const passwordErrors = useFormErrors(['currentPassword', 'password'])

const profile = reactive({ name: '', email: '', currentPassword: '' })
/** A new email needs the current password, as the server asks. */
const emailChanged = computed(
  () => profile.email.trim().toLowerCase() !== (session.actor.value?.email ?? ''),
)
const password = reactive({ currentPassword: '', password: '' })
const savingProfile = ref(false)
const savingPassword = ref(false)

watch(
  () => session.actor.value,
  (actor) => {
    profile.name = actor?.name ?? ''
    profile.email = actor?.email ?? ''
  },
  { immediate: true },
)

async function saveProfile(): Promise<void> {
  savingProfile.value = true
  profileErrors.clear()

  try {
    await operation('profile.update', {
      name: profile.name,
      email: profile.email,
      ...(emailChanged.value ? { currentPassword: profile.currentPassword } : {}),
    })
    profile.currentPassword = ''
    await session.load()
    toasts.show(t('panel.account.profileSaved'))
  } catch (error) {
    profileErrors.capture(error)
  } finally {
    savingProfile.value = false
  }
}

async function savePassword(): Promise<void> {
  savingPassword.value = true
  passwordErrors.clear()

  try {
    await operation('password.update', password)
    Object.assign(password, { currentPassword: '', password: '' })
    toasts.show(t('panel.account.passwordChanged'))
  } catch (error) {
    passwordErrors.capture(error)
  } finally {
    savingPassword.value = false
  }
}
</script>

<template>
  <PageColumn class="account">
    <PageHeader :title="t('panel.account.title')" :description="t('panel.account.description')" />
    <form class="account__form" novalidate @submit.prevent="saveProfile">
      <fieldset class="account__group">
        <legend class="account__legend">{{ t('panel.account.profileTitle') }}</legend>
        <p v-if="profileErrors.message.value" class="account__error" role="alert">
          {{ profileErrors.message.value }}
        </p>
        <FormField
          id="account-name"
          :label="t('panel.account.name')"
          :error="profileErrors.fieldError('name')"
        >
          <input
            id="account-name"
            v-model.trim="profile.name"
            autocomplete="name"
            maxlength="191"
            required
          />
        </FormField>
        <FormField
          id="account-email"
          :label="t('panel.account.email')"
          :error="profileErrors.fieldError('email', { taken: t('panel.users.emailTaken') })"
        >
          <input
            id="account-email"
            v-model.trim="profile.email"
            type="email"
            autocomplete="email"
            required
          />
        </FormField>
        <FormField
          v-if="emailChanged"
          id="account-email-password"
          v-slot="{ describedBy }"
          :label="t('panel.account.currentPassword')"
          :hint="t('panel.account.emailPasswordHint')"
          :error="profileErrors.fieldError('currentPassword')"
        >
          <input
            id="account-email-password"
            v-model="profile.currentPassword"
            type="password"
            autocomplete="current-password"
            :aria-describedby="describedBy"
            required
          />
        </FormField>
        <div>
          <AppButton type="submit" :busy="savingProfile">
            {{ t('panel.account.saveProfile') }}
          </AppButton>
        </div>
      </fieldset>
    </form>

    <form class="account__form" novalidate @submit.prevent="savePassword">
      <fieldset class="account__group">
        <legend class="account__legend">{{ t('panel.account.passwordTitle') }}</legend>
        <p v-if="passwordErrors.message.value" class="account__error" role="alert">
          {{ passwordErrors.message.value }}
        </p>
        <input
          class="visually-hidden"
          type="email"
          :value="profile.email"
          autocomplete="username"
          readonly
          tabindex="-1"
          aria-hidden="true"
        />
        <FormField
          id="account-current-password"
          :label="t('panel.account.currentPassword')"
          :error="passwordErrors.fieldError('currentPassword')"
        >
          <input
            id="account-current-password"
            v-model="password.currentPassword"
            type="password"
            autocomplete="current-password"
            required
          />
        </FormField>
        <FormField
          id="account-new-password"
          v-slot="{ describedBy }"
          :label="t('panel.account.newPassword')"
          :hint="t('panel.account.passwordHint', { min: MINIMUM_PASSWORD_LENGTH })"
          :error="passwordErrors.fieldError('password')"
        >
          <input
            id="account-new-password"
            v-model="password.password"
            type="password"
            autocomplete="new-password"
            :minlength="MINIMUM_PASSWORD_LENGTH"
            :aria-describedby="describedBy"
            required
          />
        </FormField>
        <div>
          <AppButton type="submit" :busy="savingPassword">
            {{ t('panel.account.changePassword') }}
          </AppButton>
        </div>
      </fieldset>
    </form>

    <section class="account__agents" aria-labelledby="account-agents">
      <h2 id="account-agents" class="account__legend">{{ t('panel.account.agentsTitle') }}</h2>
      <p class="account__hint">{{ t('panel.account.agentsText') }}</p>
      <ConnectionsList own />
    </section>
  </PageColumn>
</template>

<style lang="scss" scoped>
.account {
  padding-bottom: var(--space-xl);

  &__form {
    max-width: var(--form-width);
    margin-bottom: var(--space-l);
  }

  &__group {
    display: grid;
    gap: var(--space-m);
    margin: 0;
    padding: 0;
    border: 0;
  }

  &__legend {
    margin-bottom: var(--space-s);
    padding: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__agents {
    display: grid;
    gap: var(--space-s);
  }

  &__hint {
    max-width: 65ch;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}
</style>
