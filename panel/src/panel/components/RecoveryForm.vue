<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, ApiError } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import FormField from '../../shared/components/FormField.vue'
import type { Actor } from '../auth/session'
import { useFormErrors } from '../useFormErrors'
import { keptRecoveryCode } from '../auth/recoveryCode'
import { MINIMUM_PASSWORD_LENGTH } from '../users/users'

/**
 * The sign-in screen's way back in for the administrator, while the file
 * `storage/recover` someone created by FTP is open (`GET /api/auth/recover`):
 * the code written in the file (filled in when this tab suggested it), and
 * a new password for the administrator who signs in, typed twice, which
 * signs them in. Too many wrong codes make the person wait. Once the file has expired, or someone used it, the screen
 * goes back to signing in.
 */
const emit = defineEmits<{
  /** The administrator, signed in with the new password. */
  'signed-in': [actor: Actor]
  /** The file is no longer open. */
  closed: []
}>()

const { t } = useI18n()
const { message, capture, clear, fieldError } = useFormErrors(['code', 'password'])

const form = reactive({ code: keptRecoveryCode(), password: '', confirmation: '' })
const mismatch = ref(false)
const submitting = ref(false)

async function submit(): Promise<void> {
  clear()
  mismatch.value = form.password !== form.confirmation

  if (mismatch.value) return

  submitting.value = true

  try {
    emit(
      'signed-in',
      await api<Actor>('/auth/recover', {
        method: 'POST',
        body: JSON.stringify({ code: form.code, password: form.password }),
      }),
    )
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) {
      emit('closed')
    } else {
      capture(error)
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <form class="recovery-form" novalidate @submit.prevent="submit">
    <p class="recovery-form__text">{{ t('panel.login.recover.intro') }}</p>
    <p v-if="message" class="recovery-form__error" role="alert">{{ message }}</p>
    <FormField
      id="recover-code"
      v-slot="{ describedBy }"
      :label="t('panel.login.recover.code')"
      :hint="t('panel.login.recover.codeHint')"
      :error="fieldError('code', { invalid: t('panel.login.recover.invalid') })"
    >
      <input
        id="recover-code"
        v-model.trim="form.code"
        type="text"
        autocomplete="off"
        spellcheck="false"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('code'))"
        required
      />
    </FormField>
    <FormField
      id="recover-password"
      v-slot="{ describedBy }"
      :label="t('panel.accountLink.newPassword')"
      :hint="t('panel.accountLink.passwordHint', { min: MINIMUM_PASSWORD_LENGTH })"
      :error="fieldError('password')"
    >
      <input
        id="recover-password"
        v-model="form.password"
        type="password"
        autocomplete="new-password"
        :minlength="MINIMUM_PASSWORD_LENGTH"
        :aria-describedby="describedBy"
        :aria-invalid="Boolean(fieldError('password'))"
        required
      />
    </FormField>
    <FormField
      id="recover-confirmation"
      :label="t('panel.login.recover.confirmation')"
      :error="mismatch ? t('panel.login.recover.mismatch') : undefined"
    >
      <input
        id="recover-confirmation"
        v-model="form.confirmation"
        type="password"
        autocomplete="new-password"
        :aria-invalid="mismatch"
        required
      />
    </FormField>
    <AppButton type="submit" block :busy="submitting">
      {{ t('panel.accountLink.savePassword') }}
    </AppButton>
  </form>
</template>

<style lang="scss" scoped>
.recovery-form {
  display: grid;
  gap: var(--space-m);

  &__text {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}
</style>
