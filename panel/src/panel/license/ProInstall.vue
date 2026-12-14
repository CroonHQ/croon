<script setup lang="ts">
import { CircleCheck, Download, RefreshCw, Sparkles, TriangleAlert } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { onOperation, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import { formatBytes } from '../media/assets'
import { useUpdateBadge } from '../navBadges'
import { useDateFormat } from '../preferences/usePreferences'
import { isRunning, progressPercent, runUpdateJob } from '../updates/updates'
import { useFormErrors } from '../useFormErrors'
import type { ProCheck, ProInstallJob, ProInstallStatus } from './license'

/**
 * Installing and updating Croon Pro, under the key in Settings › Updates ›
 * Pro: the Pro installed, the release the key offers (checked once when the
 * page opens without a check of the day, and on Check now), and Install or
 * Update, which runs the install batch by batch with its progress; closing
 * the page pauses it and opening it again resumes it, and an install that
 * stopped on an error can be tried again or cancelled. Once installed, the
 * panel asks to be reloaded, since Pro's panel code loads with the page.
 * The tab stays mounted, so it follows what Check for updates on the Croon
 * tab finds.
 */
const { t, te } = useI18n()
const dates = useDateFormat()
const { message, capture, clear } = useFormErrors()
const updateBadge = useUpdateBadge()

const status = ref<ProInstallStatus | null>(null)
const job = ref<ProInstallJob | null>(null)
const checking = ref(false)
const starting = ref(false)
const installed = ref<string | null>(null)
const confirmCancel = ref(false)
const cancelling = ref(false)
let closed = false

const check = computed(() => status.value?.check ?? null)
const pro = computed(() => status.value?.installed ?? null)
const available = computed(() => check.value?.available?.version ?? null)
const running = computed(() => job.value !== null && isRunning(job.value))
const percent = computed(() => (job.value === null ? null : progressPercent(job.value)))
const cancellable = computed(() => running.value && job.value?.report.stage !== 'install')
const blocked = computed(() => (status.value?.requirements.length ?? 0) > 0)
/** The badge's modifier for each state, under `panel.license.install.badges`. */
const BADGE_CLASSES = {
  installed: 'installed',
  notInstalled: 'not-installed',
  notLoaded: 'not-loaded',
} as const

const badge = computed<keyof typeof BADGE_CLASSES>(() => {
  if (pro.value === null) return 'notInstalled'

  return pro.value.loaded ? 'installed' : 'notLoaded'
})

function reason(prefix: string, code: string): string {
  return te(`${prefix}.${code}`) ? t(`${prefix}.${code}`) : t(`${prefix}.other`, { code })
}

/** Tells the sidebar and the tab what there is to install, unless the key was changed meanwhile. */
function rememberPro(): void {
  if (!closed) updateBadge.rememberPro(available.value)
}

async function load(): Promise<void> {
  status.value = await operation<ProInstallStatus>('pro.status')
  job.value = status.value.job
  rememberPro()
}

async function checkNow(): Promise<void> {
  checking.value = true
  clear()

  try {
    const answer = await operation<{ check: ProCheck }>('pro.check')

    if (status.value) status.value = { ...status.value, check: answer.check }

    rememberPro()
  } catch (error) {
    capture(error)
  } finally {
    checking.value = false
  }
}

async function follow(): Promise<void> {
  if (job.value === null) return

  clear()

  try {
    const last = await runUpdateJob(
      job.value,
      async (id) => (await operation<{ job: ProInstallJob }>('pro.run', { id })).job,
      (current) => (job.value = current),
      () => closed,
    )

    if (last.state === 'done') {
      installed.value = last.input.version
      job.value = null
      await load()
    }
  } catch (error) {
    capture(error)
  }
}

async function cancel(): Promise<void> {
  if (job.value === null) return

  cancelling.value = true

  try {
    await operation('pro.cancel', { id: job.value.id })
    confirmCancel.value = false
    await load()
  } catch (error) {
    confirmCancel.value = false
    capture(error)
  } finally {
    cancelling.value = false
  }
}

async function install(version: string): Promise<void> {
  starting.value = true
  clear()

  try {
    job.value = (await operation<{ job: ProInstallJob }>('pro.install', { version })).job
    await follow()
  } catch (error) {
    capture(error)
  } finally {
    starting.value = false
  }
}

function reload(): void {
  window.location.reload()
}

// What the Croon tab's check found for Pro.
const stopListening = onOperation(async (name) => {
  if (name !== 'updates.check' || status.value === null || running.value) return

  try {
    await load()
  } catch (error) {
    capture(error)
  }
})

onMounted(async () => {
  try {
    await load()

    if (running.value) await follow()
    else if (check.value === null) await checkNow()
  } catch (error) {
    capture(error)
  }
})

onBeforeUnmount(() => {
  closed = true
  stopListening()
})
</script>

<template>
  <section class="pro-install" aria-labelledby="pro-install-heading">
    <h2 id="pro-install-heading" class="pro-install__heading">
      {{ t('panel.license.install.title') }}
    </h2>
    <AppSkeleton v-if="!status && !message" class="pro-install__skeleton" />
    <template v-else-if="status">
      <div class="pro-install__card">
        <span class="pro-install__mark"><AppIcon :icon="Sparkles" :size="18" /></span>
        <div class="pro-install__summary">
          <p class="pro-install__name">
            <span>
              {{ t('panel.license.title') }}
              <span v-if="pro?.version" class="pro-install__version">{{ pro.version }}</span>
            </span>
            <span class="pro-install__badge" :class="`pro-install__badge--${BADGE_CLASSES[badge]}`">
              {{ t(`panel.license.install.badges.${badge}`) }}
            </span>
          </p>
          <template v-if="!running">
            <p v-if="check?.available" class="pro-install__offer">
              {{
                t('panel.license.install.available', {
                  version: check.available.version,
                  size: formatBytes(check.available.archiveBytes),
                })
              }}
            </p>
            <p v-else-if="check && !check.error" class="pro-install__hint">
              {{
                check.latest
                  ? t('panel.license.install.upToDate')
                  : t('panel.license.install.noRelease')
              }}
            </p>
          </template>
        </div>
        <AppButton
          v-if="!running && check?.available"
          class="pro-install__action"
          :busy="starting"
          :disabled="blocked"
          @click="install(check.available.version)"
        >
          <AppIcon :icon="Download" />
          {{
            pro
              ? t('panel.license.install.update', { version: check.available.version })
              : t('panel.license.install.install', { version: check.available.version })
          }}
        </AppButton>
      </div>

      <AppNotice v-if="pro && !pro.loaded" tone="warning" :icon="TriangleAlert">
        {{ t('panel.license.install.notLoaded', { version: pro.version ?? '—' }) }}
      </AppNotice>

      <AppNotice v-if="installed" tone="success" :icon="CircleCheck">
        {{ t('panel.license.install.done', { version: installed }) }}
        <template #actions>
          <AppButton variant="secondary" @click="reload">
            {{ t('panel.license.install.reload') }}
          </AppButton>
        </template>
      </AppNotice>

      <div v-if="running && job" class="pro-install__progress" role="status">
        <span>{{
          t(`panel.license.install.stages.${job.report.stage}`, { version: job.input.version })
        }}</span>
        <progress
          v-if="percent !== null"
          :value="percent"
          max="100"
          :aria-label="t('panel.license.install.progress')"
        />
      </div>

      <AppNotice v-if="job?.error" tone="warning" :icon="TriangleAlert">
        {{ reason('panel.license.install.errors', job.error) }}
        <template #actions>
          <AppButton v-if="cancellable" variant="ghost" @click="confirmCancel = true">
            {{ t('panel.license.install.cancel') }}
          </AppButton>
          <AppButton v-if="job.state !== 'failed'" variant="secondary" @click="follow">
            {{ t('panel.license.install.retry') }}
          </AppButton>
        </template>
      </AppNotice>

      <template v-if="!running">
        <AppNotice v-if="check?.error" tone="warning" :icon="TriangleAlert">
          {{ reason('panel.license.install.checkErrors', check.error) }}
        </AppNotice>
        <AppNotice v-else-if="check?.available && blocked" tone="warning" :icon="TriangleAlert">
          {{
            t('panel.license.install.requirements', {
              missing: status.requirements
                .map((id) => t(`panel.license.install.requirementNames.${id}`))
                .join(', '),
            })
          }}
        </AppNotice>
        <div class="pro-install__check">
          <AppButton variant="ghost" :busy="checking" @click="checkNow">
            <AppIcon :icon="RefreshCw" />
            {{ t('panel.license.install.check') }}
          </AppButton>
          <span v-if="check" class="pro-install__hint">
            {{ t('panel.license.install.checkedAt', { date: dates.dateTime(check.checkedAt) }) }}
          </span>
        </div>
      </template>
    </template>
    <p v-if="message" class="pro-install__error" role="alert">{{ message }}</p>
    <ConfirmDialog
      v-model:open="confirmCancel"
      :title="t('panel.license.install.cancelTitle')"
      :action="t('panel.license.install.cancel')"
      :busy="cancelling"
      @confirm="cancel"
    >
      <p>{{ t('panel.license.install.cancelText') }}</p>
    </ConfirmDialog>
  </section>
</template>

<style lang="scss" scoped>
.pro-install {
  display: grid;
  gap: var(--space-m);

  &__heading {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__skeleton {
    height: 6rem;
  }

  // Where Pro stands on this site: its mark, version, a badge whose colour
  // does not depend on the project's accent, and the release the key offers.
  &__card {
    display: flex;
    gap: var(--space-m);
    align-items: center;
    padding: var(--space-m);
    background: var(--color-surface);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 2.5rem;
    height: 2.5rem;
    color: var(--color-on-accent);
    background: var(--color-accent);
    border-radius: var(--radius);
  }

  &__summary {
    display: grid;
    flex: 1;
    gap: var(--space-2xs);
    min-width: 0;
  }

  &__name {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-weight: 600;
  }

  &__version {
    font-weight: 400;
    color: var(--color-muted);
  }

  &__badge {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;
    padding: 0.0625rem var(--space-xs) 0.0625rem 0.375rem;
    font-size: var(--text-xs);
    font-weight: 500;
    white-space: nowrap;
    border-radius: 999px;

    &::before {
      width: 0.375rem;
      height: 0.375rem;
      background: currentcolor;
      border-radius: 50%;
      content: '';
    }

    &--installed {
      color: var(--color-success);
      background: var(--color-success-soft);

      &::before {
        background: var(--color-success-fill);
      }
    }

    &--not-installed {
      color: var(--color-muted);
      background: var(--color-neutral-soft);
    }

    &--not-loaded {
      color: var(--color-warning);
      background: var(--color-warning-soft);

      &::before {
        background: var(--color-warning-fill);
      }
    }
  }

  &__offer {
    margin: 0;
    font-size: var(--text-s);
  }

  &__action {
    flex: none;
  }

  // On a phone the button takes its own line below the card's text.
  @media (width < 40rem) {
    &__card {
      flex-wrap: wrap;
    }

    &__action {
      flex-basis: 100%;
    }
  }

  &__progress {
    display: grid;
    gap: var(--space-xs);
    font-size: var(--text-s);

    progress {
      width: 100%;
    }
  }

  &__check {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }
}
</style>
