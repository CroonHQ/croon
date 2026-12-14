<script setup lang="ts">
import { ArrowUpRight, Check, CircleCheck, KeyRound, Sparkles, TriangleAlert } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { onOperation, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import TabIntro from '../components/TabIntro.vue'
import { LICENSE_CHANGED, licenseState, PRO_URL, type License } from './license'
import ProInstall from './ProInstall.vue'
import { useUpdateBadge } from '../navBadges'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'

/**
 * The Croon Pro key, for admins (Settings › Updates › Pro): entered once,
 * activated with the license service for the domain the panel is open at, and
 * shown afterwards by its last four characters only, with the domains it
 * covers and when the service last answered, then installing or updating Pro
 * with it (`ProInstall`). The key can be replaced or removed; either way
 * Pro's own notice loads the activation again. A check, here or on the
 * Croon tab, renews the activation, so the key is read again after it and a
 * cancelled one never shows as activated. Without a key, the tab first
 * says what Pro adds and links to where a key is bought.
 */
const { t } = useI18n()
const toasts = useToasts()
const dates = useDateFormat()
const { message, capture, clear, fieldError } = useFormErrors(['key'])

const updateBadge = useUpdateBadge()

const license = ref<License | null>(null)
const loaded = ref(false)
const loadFailed = ref(false)
const key = ref('')
const editing = ref(false)
const activating = ref(false)
const removing = ref(false)
const confirmRemove = ref(false)

/** What the card for a site without a key lists, under `panel.license.about.features`. */
const PRO_FEATURES = ['fields', 'ai', 'team', 'forms', 'exports', 'extensions', 'support'] as const

const state = computed(() => (license.value === null ? null : licenseState(license.value)))
const showForm = computed(() => loaded.value && (license.value === null || editing.value))

onMounted(async () => {
  try {
    license.value = (await operation<{ license: License | null }>('license.get')).license
    loaded.value = true
  } catch (error) {
    loadFailed.value = true
    capture(error)
  }
})

function changed(next: License | null): void {
  license.value = next
  // The last check was for the key before; `ProInstall` checks for this one.
  updateBadge.rememberPro(null)
  window.dispatchEvent(new Event(LICENSE_CHANGED))
}

/** Shows what the license service answered for the key in a check, here or on the Croon tab. */
async function reload(): Promise<void> {
  const shown = license.value

  if (shown === null) return

  try {
    const kept = (await operation<{ license: License | null }>('license.get')).license

    // Not over a key activated or removed meanwhile.
    if (license.value !== shown) return

    license.value = kept
    window.dispatchEvent(new Event(LICENSE_CHANGED))
  } catch {
    // Kept as it was: the next check reads it again.
  }
}

onBeforeUnmount(
  onOperation((name) => {
    if (name === 'pro.check' || name === 'updates.check') void reload()
  }),
)

async function activate(): Promise<void> {
  activating.value = true
  clear()

  try {
    const answer = await operation<{ license: License }>('license.activate', { key: key.value })

    changed(answer.license)
    key.value = ''
    editing.value = false
    toasts.show(t('panel.license.activated'))
  } catch (error) {
    capture(error)
  } finally {
    activating.value = false
  }
}

async function remove(): Promise<void> {
  removing.value = true

  try {
    await operation('license.remove')
    changed(null)
    confirmRemove.value = false
    toasts.show(t('panel.license.removed'))
  } catch (error) {
    confirmRemove.value = false
    capture(error)
  } finally {
    removing.value = false
  }
}

function cancelEditing(): void {
  editing.value = false
  key.value = ''
  clear()
}
</script>

<template>
  <div class="license">
    <TabIntro :description="t('panel.license.description')" />
    <AppSkeleton v-if="!loaded && !loadFailed" class="license__skeleton" />
    <p v-else-if="loadFailed" class="license__error" role="alert">{{ message }}</p>
    <div v-else class="license__body">
      <p v-if="message && !showForm" class="license__error" role="alert">{{ message }}</p>
      <section v-if="license" class="license__section" aria-labelledby="license-key-heading">
        <h2 id="license-key-heading" class="license__heading">{{ t('panel.license.section') }}</h2>
        <AppNotice v-if="state === 'activated'" tone="success" :icon="CircleCheck">
          {{ t('panel.license.states.activated') }}
        </AppNotice>
        <AppNotice v-else-if="state === 'noDomain'" tone="warning" :icon="TriangleAlert">
          {{ t('panel.license.states.noDomain') }}
        </AppNotice>
        <AppNotice v-else-if="state === 'refused'" tone="warning" :icon="TriangleAlert">
          {{
            t('panel.license.states.refused', {
              reason: t(`panel.errors.${license.error}`, t('panel.errors.invalid_key')),
            })
          }}
        </AppNotice>
        <AppNotice v-else tone="warning" :icon="TriangleAlert">
          {{ t('panel.license.states.unanswered') }}
        </AppNotice>
        <dl class="license__facts">
          <div class="license__fact">
            <dt>{{ t('panel.license.key') }}</dt>
            <dd class="license__key">{{ license.key }}</dd>
          </div>
          <div class="license__fact">
            <dt>{{ t('panel.license.domains') }}</dt>
            <dd>
              <ul v-if="license.domains.length > 0" class="license__domains">
                <li v-for="domain in license.domains" :key="domain">{{ domain }}</li>
              </ul>
              <template v-else>{{ t('panel.license.noDomains') }}</template>
            </dd>
          </div>
          <div class="license__fact">
            <dt>{{ t('panel.license.checkedAt') }}</dt>
            <dd>{{ dates.dateTime(license.checkedAt) }}</dd>
          </div>
        </dl>
        <p class="license__hint">{{ t('panel.license.renewHint') }}</p>
        <div v-if="!editing" class="license__actions">
          <AppButton variant="secondary" @click="editing = true">
            {{ t('panel.license.change') }}
          </AppButton>
          <AppButton variant="ghost" @click="confirmRemove = true">
            {{ t('panel.license.remove') }}
          </AppButton>
        </div>
      </section>

      <ProInstall v-if="license && !editing" class="license__section" />

      <section
        v-if="loaded && license === null"
        class="license__pro"
        aria-labelledby="license-about-heading"
      >
        <p class="license__pro-name">
          <AppIcon :icon="Sparkles" :size="14" />
          {{ t('panel.license.title') }}
        </p>
        <h2 id="license-about-heading" class="license__pro-title">
          {{ t('panel.license.about.title') }}
        </h2>
        <p class="license__pro-text">{{ t('panel.license.about.text') }}</p>
        <ul class="license__pro-features">
          <li v-for="feature in PRO_FEATURES" :key="feature" class="license__pro-feature">
            <AppIcon class="license__pro-check" :icon="Check" :size="16" />
            {{ t(`panel.license.about.features.${feature}`) }}
          </li>
        </ul>
        <a class="license__get" :href="PRO_URL" target="_blank" rel="noopener noreferrer">
          {{ t('panel.license.about.get') }}
          <AppIcon :icon="ArrowUpRight" :size="16" />
          <span class="visually-hidden">{{ t('panel.common.newTab') }}</span>
        </a>
      </section>

      <form v-if="showForm" class="license__section" novalidate @submit.prevent="activate">
        <p v-if="message" class="license__error" role="alert">{{ message }}</p>
        <FormField
          id="license-key"
          :label="license ? t('panel.license.newKey') : t('panel.license.enterKey')"
          :hint="t('panel.license.keyHint')"
          :error="fieldError('key')"
          required
        >
          <template #default="{ describedBy }">
            <input
              id="license-key"
              v-model="key"
              maxlength="100"
              autocomplete="off"
              spellcheck="false"
              :aria-describedby="describedBy"
              :aria-invalid="fieldError('key') !== undefined"
            />
          </template>
        </FormField>
        <div class="license__actions">
          <AppButton type="submit" :busy="activating">
            <AppIcon :icon="KeyRound" />
            {{ t('panel.license.activate') }}
          </AppButton>
          <AppButton v-if="license" variant="ghost" @click="cancelEditing">
            {{ t('panel.common.cancel') }}
          </AppButton>
        </div>
      </form>
    </div>

    <ConfirmDialog
      v-model:open="confirmRemove"
      :title="t('panel.license.removeTitle')"
      :action="t('panel.license.remove')"
      :busy="removing"
      @confirm="remove"
    >
      <p>{{ t('panel.license.removeText') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.license {
  display: grid;
  gap: var(--space-m);
  padding-bottom: var(--space-xl);

  &__skeleton {
    max-width: var(--form-width);
    height: 14rem;
  }

  &__body {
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

  // The card that says what Pro adds, for a site without a key.
  &__pro {
    display: grid;
    gap: var(--space-s);
    padding: var(--space-l);
    background: var(--color-accent-soft);
    border-radius: var(--radius-xl);
  }

  &__pro-name {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-accent-text);
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  &__pro-title {
    margin: 0;
    font-size: var(--text-xl);
    line-height: 1.3;
    letter-spacing: -0.01em;
  }

  &__pro-text {
    margin: 0;
    color: var(--color-muted);
  }

  &__pro-features {
    display: grid;
    gap: var(--space-xs);
    margin: var(--space-2xs) 0 var(--space-xs);
    padding: 0;
    list-style: none;
  }

  &__pro-feature {
    display: flex;
    gap: var(--space-xs);
    align-items: flex-start;
  }

  &__pro-check {
    flex: none;
    margin-top: 0.125rem;
    color: var(--color-accent);
  }

  // Looks like the panel's main button: it is the card's one action.
  &__get {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;
    justify-self: start;
    height: calc(var(--control-height) + 0.5rem);
    padding: 0 var(--space-m);
    font-size: var(--text-s);
    font-weight: 500;
    color: var(--color-on-accent);
    text-decoration: none;
    background: var(--color-accent);
    border-radius: var(--radius);

    &:hover {
      background: var(--color-accent-hover);
    }
  }

  &__facts {
    display: grid;
    gap: var(--space-s);
    margin: 0;
    font-size: var(--text-s);
  }

  &__fact {
    display: grid;
    grid-template-columns: 10rem minmax(0, 1fr);
    gap: var(--space-m);

    dt {
      color: var(--color-muted);
    }

    dd {
      margin: 0;
      overflow-wrap: anywhere;
    }
  }

  &__key {
    font-family: var(--font-mono);
  }

  &__domains {
    padding: 0;
    margin: 0;
    list-style: none;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }
}
</style>
