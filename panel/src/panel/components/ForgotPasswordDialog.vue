<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, ApiError } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import { suggestedRecoveryCode } from '../auth/recoveryCode'
import { useFormErrors } from '../useFormErrors'

/**
 * "Forgot your password?" on the sign-in screen: asks for a link to choose
 * a new password at an email, prefilled from the sign-in form. The server
 * answers the same whether or not the email has an account, so the dialog
 * says only that a link is on its way if it does. Where the installation
 * sends no email (`available` false, or the server says so), it tells the
 * person to ask an admin for a reset link instead, and the administrator
 * how to open the recovery file, with a code to write in it.
 */
const props = defineProps<{
  /** The email typed in the sign-in form. */
  email: string
  /** Whether the installation sends password reset emails, as `GET /api/project` said. */
  available: boolean
}>()

const open = defineModel<boolean>('open', { required: true })
const { t, locale } = useI18n()
const { message, capture, clear, fieldError } = useFormErrors(['email'])

const address = ref('')
const state = ref<'form' | 'sent' | 'unavailable'>('form')
const sending = ref(false)
/** The code to write in the recovery file, made only once the dialog says how. */
const recoveryCode = computed(() => (state.value === 'unavailable' ? suggestedRecoveryCode() : ''))

watch(open, (opened) => {
  if (!opened) return

  address.value = props.email
  state.value = props.available ? 'form' : 'unavailable'
  clear()
})

async function send(): Promise<void> {
  sending.value = true
  clear()

  try {
    await api('/auth/password-reset', {
      method: 'POST',
      body: JSON.stringify({ email: address.value, locale: locale.value }),
    })
    state.value = 'sent'
  } catch (error) {
    if (error instanceof ApiError && error.reason === 'mail_unavailable') {
      state.value = 'unavailable'
    } else if (error instanceof ApiError && error.status === 429) {
      message.value = t('panel.login.forgot.throttled')
    } else {
      capture(error)
    }
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="t('panel.login.forgot.title')"
    :description="state === 'form' ? t('panel.login.forgot.intro') : undefined"
    width="s"
    :locked="sending"
  >
    <div v-if="state === 'sent'" class="forgot-password">
      <p class="forgot-password__text" role="status">
        {{ t('panel.login.forgot.sent', { email: address }) }}
      </p>
      <p class="forgot-password__text">{{ t('panel.login.forgot.spam') }}</p>
      <footer class="forgot-password__actions">
        <AppButton @click="open = false">{{ t('panel.common.close') }}</AppButton>
      </footer>
    </div>
    <div v-else-if="state === 'unavailable'" class="forgot-password">
      <p class="forgot-password__text">{{ t('panel.login.forgot.unavailable') }}</p>
      <p class="forgot-password__text">{{ t('panel.login.forgot.recoveryFile') }}</p>
      <code class="forgot-password__code">{{ recoveryCode }}</code>
      <footer class="forgot-password__actions">
        <AppButton @click="open = false">{{ t('panel.common.close') }}</AppButton>
      </footer>
    </div>
    <form v-else class="forgot-password" novalidate @submit.prevent="send">
      <p v-if="message" class="forgot-password__error" role="alert">{{ message }}</p>
      <FormField id="forgot-email" :label="t('panel.login.email')" :error="fieldError('email')">
        <input
          id="forgot-email"
          v-model.trim="address"
          type="email"
          autocomplete="username"
          required
        />
      </FormField>
      <footer class="forgot-password__actions">
        <AppButton variant="secondary" :disabled="sending" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="sending">{{ t('panel.login.forgot.send') }}</AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.forgot-password {
  display: grid;
  gap: var(--space-m);

  &__text {
    margin: 0;
    font-size: var(--text-s);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__code {
    justify-self: start;
    padding: var(--space-xs) var(--space-s);
    font-family: var(--font-mono);
    font-size: var(--text-m);
    letter-spacing: 0.05em;
    user-select: all;
    background: var(--color-neutral-soft);
    border-radius: var(--radius-s);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
