<script setup lang="ts">
import { Info, Send, TriangleAlert } from '@lucide/vue'
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { config } from '../../shared/config'
import { useSession } from '../auth/session'
import {
  isMailErrorShown,
  MAIL_TRANSPORTS,
  ownPanelUrl,
  SMTP_ENCRYPTIONS,
  toForm,
  toInput,
  type MailAnswer,
  type MailForm,
} from './mail'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'

/**
 * How the panel sends email, for admins (the form of Settings › Email): through
 * the server's mail function, an SMTP server, or not at all; the sender; and
 * the panel's address, which links in emails point to (offered from where the
 * panel is open until one is saved). The SMTP password is never shown: the
 * form says whether one is saved and sends one only to change it. A test
 * email goes to the admin with the saved settings and shows the server's
 * answer when it fails, or what to do when it never arrives. Leaving with
 * unsaved changes asks first.
 */
const { t, locale } = useI18n()
const session = useSession()
const toasts = useToasts()
const { message, capture, clear, fieldError } = useFormErrors((key) =>
  isMailErrorShown(key, form.transport),
)

const fallbackUrl = ownPanelUrl(window.location.origin, config.baseUrl)
const form = reactive<MailForm>(toForm(emptySettings(), fallbackUrl))
const answer = ref<MailAnswer | null>(null)
const saved = ref('')
const saving = ref(false)
const loadFailed = ref(false)

/** How the last test went: sent, or why it failed. */
const test = ref<{ state: 'sent' | 'failed'; text: string } | null>(null)
const testing = ref(false)

function emptySettings(): MailAnswer['mail'] {
  return {
    transport: 'php',
    fromAddress: '',
    fromName: '',
    panelUrl: null,
    smtpHost: '',
    smtpPort: 587,
    smtpEncryption: 'auto',
    smtpUsername: '',
    smtpPasswordSet: false,
    smtpPasswordUnreadable: false,
  }
}

function fill(loaded: MailAnswer): void {
  answer.value = loaded
  Object.assign(form, toForm(loaded.mail, fallbackUrl))
  // A panel address offered but never saved counts as an unsaved change.
  saved.value = JSON.stringify(toForm(loaded.mail, ''))
}

const dirty = computed(() => answer.value !== null && JSON.stringify(form) !== saved.value)
const { asking, leave } = useLeaveGuard(() => dirty.value && !saving.value)

onMounted(async () => {
  try {
    fill(await operation<MailAnswer>('mail.get'))
  } catch (error) {
    loadFailed.value = true
    capture(error)
  }
})

const transportOptions = computed(() =>
  MAIL_TRANSPORTS.map((value) => ({ value, label: t(`panel.mail.transports.${value}`) })),
)
const mail = computed(() => answer.value?.mail ?? emptySettings())
/** A saved password is for the saved server: another one takes it again. */
const serverChanged = computed(
  () =>
    mail.value.smtpPasswordSet &&
    (form.smtpHost.trim().toLowerCase() !== mail.value.smtpHost.toLowerCase() ||
      String(form.smtpPort).trim() !== String(mail.value.smtpPort) ||
      form.smtpEncryption !== mail.value.smtpEncryption ||
      form.smtpUsername.trim() !== mail.value.smtpUsername),
)
const passwordHint = computed(() => {
  if (form.clearSmtpPassword) return t('panel.mail.passwordRemoving')
  if (serverChanged.value && form.smtpPassword === '') return t('panel.mail.passwordAgain')
  if (mail.value.smtpPasswordUnreadable) return undefined

  return mail.value.smtpPasswordSet ? t('panel.mail.passwordSaved') : undefined
})

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    fill(await operation<MailAnswer>('mail.update', toInput(form, mail.value)))
    test.value = null
    toasts.show(t('panel.toasts.mailSaved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}

async function sendTest(): Promise<void> {
  testing.value = true
  test.value = null

  try {
    const { sentTo } = await operation<{ sentTo: string }>('mail.test', { locale: locale.value })

    const sent = t('panel.mail.testSent', { email: sentTo })

    test.value = {
      state: 'sent',
      // An SMTP server is already the way out of a server others do not trust.
      text: mail.value.transport === 'php' ? `${sent} ${t('panel.mail.testMissing')}` : sent,
    }
  } catch (error) {
    const reason = error instanceof ApiError ? error.reason : null
    const detail = error instanceof ApiError ? error.details.error : undefined

    test.value = {
      state: 'failed',
      text:
        reason === 'mail_failed' && typeof detail === 'string'
          ? t('panel.mail.testFailed', { error: detail })
          : reason === 'mail_off'
            ? t('panel.mail.testOff')
            : t('panel.errors.unexpected'),
    }
  } finally {
    testing.value = false
  }
}
</script>

<template>
  <div class="mail">
    <AppSkeleton v-if="!answer && !loadFailed" class="mail__skeleton" />
    <form v-else-if="answer" class="mail__form" novalidate @submit.prevent="save">
      <p v-if="message" class="mail__error" role="alert">{{ message }}</p>
      <AppNotice
        v-if="!answer.passwordReset && answer.mail.transport !== 'off'"
        tone="warning"
        :icon="TriangleAlert"
      >
        {{ t('panel.mail.resetOff') }}
      </AppNotice>
      <AppNotice v-if="form.transport === 'php'" :icon="Info">
        {{ t('panel.mail.spamNotice') }}
      </AppNotice>

      <section class="mail__section">
        <FormField
          id="mail-transport"
          :label="t('panel.mail.transport')"
          :hint="t(`panel.mail.transportHints.${form.transport}`)"
          :error="fieldError('transport')"
          group
        >
          <template #default="{ describedBy }">
            <SegmentedControl
              v-model="form.transport"
              name="mail-transport"
              :options="transportOptions"
              labelledby="mail-transport-label"
              :described-by="describedBy"
            />
          </template>
        </FormField>
        <template v-if="form.transport !== 'off'">
          <div class="mail__pair">
            <FormField
              id="mail-from-name"
              :label="t('panel.mail.fromName')"
              :error="fieldError('fromName')"
            >
              <input
                id="mail-from-name"
                v-model="form.fromName"
                maxlength="100"
                autocomplete="off"
                :placeholder="answer.defaults.fromName"
              />
            </FormField>
            <FormField
              id="mail-from-address"
              :label="t('panel.mail.fromAddress')"
              :error="fieldError('fromAddress')"
            >
              <input
                id="mail-from-address"
                v-model="form.fromAddress"
                type="email"
                autocomplete="off"
                :placeholder="answer.defaults.fromAddress ?? undefined"
              />
            </FormField>
          </div>
          <p class="mail__hint">{{ t('panel.mail.senderHint') }}</p>
          <FormField
            id="mail-panel-url"
            :label="t('panel.mail.panelUrl')"
            :hint="t('panel.mail.panelUrlHint')"
            :error="fieldError('panelUrl')"
            required
          >
            <template #default="{ describedBy }">
              <input
                id="mail-panel-url"
                v-model="form.panelUrl"
                type="url"
                autocomplete="off"
                :aria-describedby="describedBy"
                :aria-invalid="fieldError('panelUrl') !== undefined"
              />
            </template>
          </FormField>
        </template>
      </section>

      <section
        v-if="form.transport === 'smtp'"
        class="mail__section"
        aria-labelledby="mail-smtp-heading"
      >
        <h2 id="mail-smtp-heading" class="mail__heading">{{ t('panel.mail.smtp') }}</h2>
        <div class="mail__server">
          <FormField
            id="mail-smtp-host"
            :label="t('panel.mail.smtpHost')"
            :error="fieldError('smtpHost')"
            required
          >
            <input
              id="mail-smtp-host"
              v-model="form.smtpHost"
              autocomplete="off"
              spellcheck="false"
            />
          </FormField>
          <FormField
            id="mail-smtp-port"
            :label="t('panel.mail.smtpPort')"
            :error="fieldError('smtpPort')"
          >
            <input
              id="mail-smtp-port"
              v-model="form.smtpPort"
              type="number"
              min="1"
              max="65535"
              step="1"
              inputmode="numeric"
            />
          </FormField>
        </div>
        <FormField
          id="mail-smtp-encryption"
          :label="t('panel.mail.smtpEncryption')"
          :error="fieldError('smtpEncryption')"
        >
          <select id="mail-smtp-encryption" v-model="form.smtpEncryption">
            <option v-for="value in SMTP_ENCRYPTIONS" :key="value" :value="value">
              {{ t(`panel.mail.encryptions.${value}`) }}
            </option>
          </select>
        </FormField>
        <div class="mail__pair">
          <FormField
            id="mail-smtp-username"
            :label="t('panel.mail.smtpUsername')"
            :error="fieldError('smtpUsername')"
          >
            <input
              id="mail-smtp-username"
              v-model="form.smtpUsername"
              autocomplete="off"
              spellcheck="false"
            />
          </FormField>
          <FormField
            id="mail-smtp-password"
            :label="t('panel.mail.smtpPassword')"
            :hint="passwordHint"
            :error="fieldError('smtpPassword', { required: t('panel.mail.passwordAgain') })"
          >
            <template #default="{ describedBy }">
              <input
                id="mail-smtp-password"
                v-model="form.smtpPassword"
                type="password"
                autocomplete="new-password"
                :disabled="form.clearSmtpPassword"
                :placeholder="
                  mail.smtpPasswordSet && !mail.smtpPasswordUnreadable && !serverChanged
                    ? '••••••••'
                    : ''
                "
                :aria-describedby="describedBy"
              />
            </template>
          </FormField>
        </div>
        <AppNotice v-if="mail.smtpPasswordUnreadable" tone="warning" :icon="TriangleAlert">
          {{ t('panel.mail.passwordUnreadable') }}
        </AppNotice>
        <label v-if="mail.smtpPasswordSet" class="mail__check">
          <input v-model="form.clearSmtpPassword" type="checkbox" />
          {{ t('panel.mail.removePassword') }}
        </label>
      </section>

      <section
        v-if="form.transport !== 'off'"
        class="mail__section"
        aria-labelledby="mail-test-heading"
      >
        <h2 id="mail-test-heading" class="mail__heading">{{ t('panel.mail.testTitle') }}</h2>
        <p class="mail__hint">
          {{
            dirty
              ? t('panel.mail.testSaveFirst')
              : t('panel.mail.testHint', { email: session.actor.value?.email ?? '' })
          }}
        </p>
        <div>
          <AppButton
            variant="secondary"
            :busy="testing"
            :disabled="dirty || mail.transport === 'off'"
            @click="sendTest"
          >
            <AppIcon :icon="Send" />
            {{ t('panel.mail.test') }}
          </AppButton>
        </div>
        <p v-if="test" class="mail__result" :class="`mail__result--${test.state}`" role="status">
          {{ test.text }}
        </p>
      </section>

      <footer class="mail__actions">
        <AppButton type="submit" :busy="saving">{{ t('panel.common.save') }}</AppButton>
        <span v-if="dirty" class="mail__unsaved">{{ t('panel.common.unsaved') }}</span>
      </footer>
    </form>
    <p v-else class="mail__error" role="alert">{{ message }}</p>

    <ConfirmDialog
      v-model:open="asking"
      :title="t('panel.mail.leave.title')"
      :action="t('panel.mail.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.mail.leave.text') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.mail {
  display: grid;
  gap: var(--space-m);
  padding-bottom: var(--space-xl);

  &__skeleton {
    max-width: var(--form-width);
    height: 20rem;
  }

  &__form {
    display: grid;
    gap: var(--space-l);
    max-width: var(--form-width);
  }

  &__section {
    display: grid;
    gap: var(--space-m);

    & + & {
      padding-top: var(--space-l);
      border-top: 1px solid var(--color-border);
    }
  }

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: calc(var(--space-s) * -1) 0 0;
    font-size: var(--text-hint);
    color: var(--color-faint);

    &:first-child,
    .mail__heading + & {
      margin-top: calc(var(--space-xs) * -1);
    }
  }

  &__pair,
  &__server {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
    gap: var(--space-m);
    align-items: start;
  }

  // The port needs a few digits beside the host.
  &__server {
    grid-template-columns: minmax(0, 1fr) 7rem;
  }

  &__check {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
  }

  &__result {
    margin: 0;
    font-size: var(--text-s);
    overflow-wrap: anywhere;

    &--sent {
      color: var(--color-muted);
    }

    &--failed {
      color: var(--color-danger);
    }
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__unsaved {
    font-size: var(--text-s);
    color: var(--color-faint);
  }
}
</style>
