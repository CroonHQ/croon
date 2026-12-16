<script setup lang="ts">
import { CircleCheck, GitCommitHorizontal, TriangleAlert } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation, serverStopped } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import FileInput from '../../shared/components/FileInput.vue'
import FormField from '../../shared/components/FormField.vue'
import { useSession } from '../auth/session'
import { isBuilding, isInFlight } from '../deploys/deploys'
import { useDeployStatus } from '../deploys/useDeployStatus'
import { formatBytes } from '../media/assets'
import { sendFile } from '../media/upload'
import { moduleFailures } from '../modules/moduleFailures'
import { useUpdateBadge } from '../navBadges'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'
import {
  failedRequirements,
  isRunning,
  offeredReleases,
  progressPercent,
  runUpdateJob,
  installedInRepository,
  updatesLock,
  type AvailableRelease,
  type OfferedRelease,
  type UpdateCheck,
  type UpdateCheckAnswer,
  type UpdateJob,
  type UpdateRequirement,
  type InstalledExtension,
  type ProStatus,
  type UpdateStatus,
} from './updates'

/**
 * Settings › Updates › Croon, for admins: the installed version, a check for
 * a newer release (only when asked; the last one is shown for a day), what
 * that release needs from the server, a strong nudge to make a backup, and
 * the update itself, followed batch by batch while the page stays open:
 * download, verification, and staging, then, once confirmed, the swap of the
 * code and the database update. Before that swap it warns while a site is
 * building, since its build would find Croon being updated; it only warns,
 * so a build that never reports its end cannot hold an update. A release
 * can also be uploaded by hand, for servers that cannot reach the release
 * channel. A newer major than the loaded Croon Pro was made for is
 * installed only when the license offers the Pro for it, once the person
 * accepts that Pro waits for that version;
 * otherwise the page says why it is held back. It also says whether Croon
 * Pro is loaded, why not when it is installed but refused, which of its
 * extensions loaded and why the others did not, and which panel modules did
 * not load.
 */
const { t, te, locale } = useI18n()
const updateBadge = useUpdateBadge()
const dates = useDateFormat()
const toasts = useToasts()
const session = useSession()
const deployStatus = useDeployStatus()

const status = ref<UpdateStatus | null>(null)
const refusedPro = computed(() => (status.value?.pro?.loaded === false ? status.value.pro : null))
const extensions = computed(() => status.value?.pro?.extensions ?? [])
const loadedExtensions = computed(() => extensions.value.filter((extension) => extension.loaded))
const refusedExtensions = computed(() => extensions.value.filter((extension) => !extension.loaded))
const job = ref<UpdateJob | null>(null)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const checking = ref(false)
const starting = ref(false)
const confirming = ref(false)
const running = ref(false)
const backedUp = ref(false)
const acceptPro = ref(false)
const message = ref('')
const installed = ref<string | null>(null)
const archive = ref<File | null>(null)
const manifest = ref<File | null>(null)
const uploaded = ref<number | null>(null)
/** The Pro to install after the release uploaded, which waits for its acceptance. */
const uploadPro = ref<string | null>(null)
const acceptUploadPro = ref(false)
/** The upload already sent, not sent again once that Pro is accepted. */
let sent: { upload: string; manifest: string } | null = null

/** The loop that may run: a new one, a cancellation, or leaving the page moves it on. */
let generation = 0

const check = computed<UpdateCheck | null>(() => status.value?.check ?? null)
const offered = computed(() => offeredReleases(check.value))
const lock = computed(() => (status.value ? updatesLock(status.value) : null))
const committedVersion = computed(() => (status.value ? installedInRepository(status.value) : null))
const held = computed(() => (check.value?.next?.pro?.version ? null : check.value?.heldBack))
const blocking = computed(() => failedRequirements(status.value?.requirements ?? []))
const busy = computed(
  () => job.value !== null && (isRunning(job.value) || job.value.state === 'checked'),
)
const percent = computed(() => (job.value ? progressPercent(job.value) : null))
/** Whether the update waits for the person to install it. */
const ready = computed(() => job.value?.state === 'checked')
/** The sites building, or about to: a run on its way to a site that reports its builds. */
const buildingSites = computed(() =>
  deployStatus.deploys.value
    .filter((deploy) => isBuilding(deploy) || (deploy.reported && isInFlight(deploy.lastRun)))
    .map((deploy) => deploy.name),
)
const listFormat = computed(() => new Intl.ListFormat(locale.value, { type: 'conjunction' }))

function canStart(offer: OfferedRelease): boolean {
  return (
    failedRequirements(offer.release.requirements).length === 0 &&
    backedUp.value &&
    (offer.pro === null || acceptPro.value) &&
    !busy.value &&
    status.value?.trusted === true
  )
}

async function load(): Promise<void> {
  try {
    const answer = await operation<UpdateStatus>('updates.status')
    status.value = answer
    updateBadge.remember(answer)
    loadState.value = 'ready'

    if (answer.job && answer.job.error === null && isRunning(answer.job) && !running.value) {
      void follow(answer.job)
    } else if (answer.job) {
      job.value = answer.job
      message.value = answer.job.error ? reason(answer.job.error) : ''
    }
  } catch {
    loadState.value = 'failed'
  }
}

async function checkNow(): Promise<void> {
  checking.value = true
  message.value = ''

  try {
    const answer = await operation<UpdateCheckAnswer>('updates.check')

    if (status.value) {
      status.value = { ...status.value, ...answer }
      updateBadge.remember(status.value)
    }
  } catch (error) {
    message.value = errorMessage(error)
  } finally {
    checking.value = false
  }
}

/** Runs the job while the page stays open, then shows how it ended. */
async function follow(started: UpdateJob): Promise<void> {
  const mine = ++generation
  const stopped = (): boolean => mine !== generation

  job.value = started
  message.value = ''
  running.value = true

  try {
    const last = await runUpdateJob(
      started,
      async (id) => (await operation<{ job: UpdateJob }>('updates.run', { id })).job,
      (seen) => {
        job.value = seen
      },
      stopped,
    )

    if (stopped()) return

    job.value = last

    if (last.error !== null) {
      message.value = reason(last.error)
    } else if (last.state === 'done') {
      installed.value = last.report.release.version
      job.value = null
      toasts.show(t('panel.updates.doneMessage', { version: last.report.release.version }))
    }
  } catch (error) {
    if (!stopped()) message.value = errorMessage(error)
  } finally {
    if (!stopped()) running.value = false
  }
}

async function start(offer: OfferedRelease): Promise<void> {
  starting.value = true
  message.value = ''

  try {
    const { job: started } = await operation<{ job: UpdateJob }>('updates.start', {
      version: offer.release.version,
      ...(offer.pro === null ? {} : { acceptPro: acceptPro.value }),
    })
    void follow(started)
  } catch (error) {
    message.value = errorMessage(error)
  } finally {
    starting.value = false
  }
}

async function upload(): Promise<void> {
  if (!archive.value || !manifest.value) return

  starting.value = true
  message.value = ''

  try {
    if (sent === null) {
      uploaded.value = 0
      const [upload, text] = await Promise.all([
        sendFile(archive.value, {
          onProgress: (received) => {
            uploaded.value = received
          },
        }),
        manifest.value.text(),
      ])
      sent = { upload, manifest: text }
    }

    const { job: started } = await operation<{ job: UpdateJob }>('updates.upload', {
      ...sent,
      ...(uploadPro.value === null ? {} : { acceptPro: acceptUploadPro.value }),
    })
    forgetUpload()
    void follow(started)
  } catch (error) {
    const pro = error instanceof ApiError && error.reason === 'pro_needs_update'

    // Only a release waiting for Pro's acceptance is sent again as it is.
    if (pro && typeof error.details.pro === 'string') {
      uploadPro.value = error.details.pro
    } else {
      forgetUpload()
      message.value = errorMessage(error)
    }
  } finally {
    starting.value = false
    uploaded.value = null
  }
}

/** Forgets the upload sent, such as when another file is chosen. */
function forgetUpload(): void {
  sent = null
  uploadPro.value = null
  acceptUploadPro.value = false
}

async function confirm(): Promise<void> {
  const current = job.value

  if (!current) return

  confirming.value = true
  message.value = ''

  try {
    const { job: confirmed } = await operation<{ job: UpdateJob }>('updates.confirm', {
      id: current.id,
    })
    void follow(confirmed)
  } catch (error) {
    message.value = errorMessage(error)
  } finally {
    confirming.value = false
  }
}

async function cancel(): Promise<void> {
  const current = job.value

  if (!current) return

  generation++
  running.value = false
  message.value = ''

  try {
    await operation('updates.cancel', { id: current.id })
    toasts.show(t('panel.updates.cancelledMessage'))
    job.value = null
  } catch (error) {
    message.value = errorMessage(error)
  }

  await load()
}

/** Runs the job again after the reason it stopped was dealt with. */
function retry(): void {
  if (!job.value) return

  if (job.value.state === 'checked') {
    void confirm()
  } else {
    void follow({ ...job.value, error: null })
  }
}

function reload(): void {
  window.location.reload()
}

/** An extension by its name, with its version when known. */
function extensionName(extension: InstalledExtension): string {
  return extension.version ? `${extension.name} ${extension.version}` : extension.name
}

/** Why Pro was not loaded, as a sentence naming its version when known. */
function proRefusal(pro: ProStatus): string {
  const why = t(`panel.updates.pro.reasons.${pro.reason ?? 'manifest_invalid'}`)

  return pro.version
    ? t('panel.updates.pro.refused', { version: pro.version, reason: why })
    : t('panel.updates.pro.refusedUnknown', { reason: why })
}

function reason(code: string): string {
  return te(`panel.updates.reasons.${code}`)
    ? t(`panel.updates.reasons.${code}`)
    : t('panel.updates.reasons.unexpected')
}

/** Why the license offers no Pro for a newer major, as a sentence. */
function proWhy(code: unknown): string {
  if (typeof code !== 'string') return ''

  return te(`panel.updates.proWhy.${code}`)
    ? t(`panel.updates.proWhy.${code}`)
    : t('panel.updates.proWhy.other', { code })
}

function errorMessage(error: unknown): string {
  if (serverStopped(error)) return t('panel.errors.serverStopped')
  if (!(error instanceof ApiError) || !error.reason) return t('panel.errors.unexpected')

  return error.reason === 'pro_unsupported'
    ? `${reason(error.reason)} ${proWhy(error.details.why)}`.trim()
    : reason(error.reason)
}

function requirementHelp(requirement: UpdateRequirement): string {
  const value =
    requirement.id === 'disk_space'
      ? formatBytes(Number(requirement.value), locale.value)
      : requirement.value

  return t(`panel.updates.requirements.${requirement.id}.help`, { value })
}

function requirementLabel(requirement: UpdateRequirement, release: AvailableRelease): string {
  return t(`panel.updates.requirements.${requirement.id}.label`, { php: release.php })
}

function stageText(current: UpdateJob): string {
  const { processed, total } = current.progress
  const stage = current.report.stage
  const sizes = stage === 'download'

  return t(`panel.updates.stages.${stage}`, {
    processed: sizes ? formatBytes(processed, locale.value) : processed,
    total: sizes ? formatBytes(total, locale.value) : total,
    version: current.report.release.version,
  })
}

watch([archive, manifest], forgetUpload)
// The top bar keeps the deploys up to date after this read.
watch(ready, (isReady) => {
  if (isReady && session.can('deploys.trigger')) void deployStatus.refresh()
})
onMounted(load)
onBeforeUnmount(() => {
  generation++
})
</script>

<template>
  <div class="updates" :aria-busy="loadState === 'loading'">
    <div class="updates__body">
      <p v-if="loadState === 'failed'" class="updates__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <AppSkeleton v-else-if="loadState === 'loading'" width="16rem" />
      <template v-else-if="status">
        <section class="updates__card" :aria-label="t('panel.updates.title')">
          <p class="updates__version">
            {{ t('panel.updates.installed', { version: status.version, php: status.php }) }}
          </p>
          <p v-if="status.pro?.loaded" class="updates__hint">
            {{ t('panel.updates.pro.loaded', { version: status.pro.version }) }}
          </p>
          <p v-if="loadedExtensions.length > 0" class="updates__hint">
            {{
              t('panel.updates.extensions.loaded', {
                list: loadedExtensions.map(extensionName).join(', '),
              })
            }}
          </p>
          <p v-if="status.rollback" class="updates__hint">
            {{ t('panel.updates.rollbackKept', { from: status.rollback.from }) }}
          </p>
          <AppNotice v-if="committedVersion" tone="accent" :icon="GitCommitHorizontal">
            <strong>{{
              t('panel.updates.repository.updatedTitle', { to: committedVersion })
            }}</strong>
            {{ t('panel.updates.repository.updatedText') }}
          </AppNotice>
          <p
            v-if="check && !check.error && offered.length === 0 && !check.heldBack"
            class="updates__current"
            role="status"
          >
            <AppIcon :icon="CircleCheck" :size="16" />
            {{ t('panel.updates.upToDate') }}
          </p>
          <div class="updates__recheck">
            <AppButton :busy="checking" :disabled="busy" @click="checkNow">
              {{ t('panel.updates.check') }}
            </AppButton>
            <span v-if="check" class="updates__hint">
              {{ t('panel.updates.checkedAt', { date: dates.dateTime(check.checkedAt) }) }}
            </span>
          </div>
          <p v-if="check?.error" class="updates__error" role="alert">{{ reason(check.error) }}</p>
          <p v-if="held" class="updates__hint">
            {{ t('panel.updates.heldBack', { version: held }) }}
            {{ proWhy(check?.next?.pro?.error) }}
          </p>
        </section>

        <AppNotice v-if="refusedPro" tone="warning" :icon="TriangleAlert">
          {{ proRefusal(refusedPro) }}
        </AppNotice>
        <AppNotice v-if="refusedExtensions.length > 0" tone="warning" :icon="TriangleAlert">
          {{ t('panel.updates.extensions.refused') }}
          <template #details>
            <ul class="updates__failures">
              <li v-for="extension in refusedExtensions" :key="extension.name">
                <code>{{ extensionName(extension) }}</code>
                {{
                  t(`panel.updates.extensions.reasons.${extension.reason ?? 'manifest_invalid'}`)
                }}
              </li>
            </ul>
          </template>
        </AppNotice>
        <AppNotice v-if="moduleFailures.length > 0" tone="warning" :icon="TriangleAlert">
          {{ t('panel.updates.modulesFailed') }}
          <template #details>
            <ul class="updates__failures">
              <li v-for="failure in moduleFailures" :key="failure.url">
                <code>{{ failure.url }}</code> {{ failure.reason }}
              </li>
            </ul>
          </template>
        </AppNotice>
        <AppNotice v-if="!status.trusted" tone="warning" :icon="TriangleAlert">
          {{ t('panel.updates.untrusted') }}
        </AppNotice>
        <AppNotice v-if="blocking.length > 0" tone="warning" :icon="TriangleAlert">
          {{ t('panel.updates.cannotUpdate') }}
          {{ blocking.map((requirement) => requirementHelp(requirement)).join(' ') }}
        </AppNotice>
        <AppNotice
          v-if="status.maintenance === 'rollback_failed'"
          tone="warning"
          :icon="TriangleAlert"
        >
          {{ t('panel.updates.reasons.rollback_failed') }}
        </AppNotice>
        <AppNotice v-else-if="status.maintenance && !running" tone="warning" :icon="TriangleAlert">
          {{
            t(
              status.maintenance === 'update'
                ? 'panel.updates.maintenance'
                : 'panel.updates.restoring',
            )
          }}
        </AppNotice>

        <section v-if="installed" class="updates__card" role="status">
          <h2 class="updates__subtitle">
            {{ t('panel.updates.doneTitle', { version: installed }) }}
          </h2>
          <p class="updates__hint">{{ t('panel.updates.doneHint') }}</p>
          <div>
            <AppButton @click="reload">{{ t('panel.updates.reload') }}</AppButton>
          </div>
        </section>

        <section
          v-for="offer in job || installed ? [] : offered"
          :key="offer.release.version"
          class="updates__card"
          :aria-labelledby="`updates-available-${offer.release.version}`"
        >
          <h2 :id="`updates-available-${offer.release.version}`" class="updates__subtitle">
            {{ t('panel.updates.available', { version: offer.release.version }) }}
          </h2>
          <p class="updates__hint">
            {{ t('panel.updates.released', { date: dates.calendarDate(offer.release.released) }) }}
            ·
            {{
              t('panel.updates.size', {
                archive: formatBytes(offer.release.archiveBytes, locale),
                unpacked: formatBytes(offer.release.unpackedBytes, locale),
              })
            }}
            <template v-if="offer.release.notes">
              ·
              <a :href="offer.release.notes" target="_blank" rel="noopener noreferrer">
                {{ t('panel.updates.notes') }}
              </a>
            </template>
          </p>

          <AppNotice v-if="lock" tone="warning" :icon="TriangleAlert">
            <strong>{{ t(`panel.updates.locked.${lock}.title`) }}</strong>
            {{ t(`panel.updates.locked.${lock}.text`) }}
          </AppNotice>

          <AppNotice v-if="!lock && status.repository" tone="accent" :icon="GitCommitHorizontal">
            <strong>{{ t('panel.updates.repository.title') }}</strong>
            {{ t('panel.updates.repository.text') }}
          </AppNotice>

          <h3 v-if="!lock" class="updates__heading">
            {{ t('panel.updates.requirementsTitle') }}
          </h3>
          <ul v-if="!lock" class="updates__requirements">
            <li
              v-for="requirement in offer.release.requirements"
              :key="requirement.id"
              class="updates__requirement"
              :class="{ 'updates__requirement--failed': !requirement.passed }"
            >
              <span>{{ requirementLabel(requirement, offer.release) }}</span>
              <span class="updates__state">
                {{
                  requirement.passed
                    ? t('install.requirements.passed')
                    : t('install.requirements.failed')
                }}
              </span>
              <span v-if="!requirement.passed" class="updates__requirement-help">
                {{ requirementHelp(requirement) }}
              </span>
            </li>
          </ul>

          <div v-if="!lock" class="updates__backup">
            <h3 class="updates__heading">{{ t('panel.updates.backupTitle') }}</h3>
            <p class="updates__hint">{{ t('panel.updates.backupHint') }}</p>
            <RouterLink class="updates__link" :to="{ name: 'backups' }">
              {{ t('panel.updates.backupLink') }}
            </RouterLink>
            <label class="updates__check">
              <AppSwitch v-model="backedUp" />
              {{ t('panel.updates.backupConfirm') }}
            </label>
          </div>
          <div v-if="offer.pro && !lock" class="updates__backup">
            <h3 class="updates__heading">{{ t('panel.updates.proTitle') }}</h3>
            <p class="updates__hint">{{ t('panel.updates.proNeeded', { pro: offer.pro }) }}</p>
            <label class="updates__check">
              <AppSwitch v-model="acceptPro" />
              {{ t('panel.updates.proAccept', { pro: offer.pro }) }}
            </label>
          </div>
          <div v-if="!lock">
            <AppButton :busy="starting" :disabled="!canStart(offer)" @click="start(offer)">
              {{ t('panel.updates.start', { version: offer.release.version }) }}
            </AppButton>
          </div>
        </section>

        <section v-if="job" class="updates__card" :aria-label="t('panel.updates.progress')">
          <p class="updates__job-label" role="status" aria-live="polite">{{ stageText(job) }}</p>
          <template v-if="job.state === 'checked'">
            <p v-if="job.report.changes" class="updates__hint">
              {{ t('panel.updates.changes', job.report.changes) }}
            </p>
            <AppNotice v-if="job.report.changes?.kept?.length" tone="warning" :icon="TriangleAlert">
              {{
                t(
                  'panel.updates.keptRules',
                  { files: listFormat.format(job.report.changes.kept) },
                  job.report.changes.kept.length,
                )
              }}
            </AppNotice>
            <p class="updates__hint">{{ t('panel.updates.installHint') }}</p>
            <AppNotice v-if="buildingSites.length > 0" tone="warning" :icon="TriangleAlert">
              {{
                t(
                  'panel.updates.sitesBuilding',
                  { sites: listFormat.format(buildingSites) },
                  buildingSites.length,
                )
              }}
            </AppNotice>
          </template>
          <template v-else>
            <progress
              class="updates__bar"
              :value="percent ?? undefined"
              max="100"
              :aria-label="t('panel.updates.progress')"
            />
            <p class="updates__hint">
              {{ t(running ? 'panel.updates.keepOpen' : 'panel.updates.paused') }}
            </p>
          </template>
          <div class="updates__actions">
            <AppButton
              v-if="job.state === 'checked' && !job.error"
              :busy="confirming"
              @click="confirm"
            >
              {{ t('panel.updates.install') }}
            </AppButton>
            <AppButton v-else-if="!running" variant="secondary" @click="retry">
              {{ t(job.error ? 'panel.updates.retry' : 'panel.updates.resume') }}
            </AppButton>
            <AppButton
              v-if="job.state !== 'converting'"
              variant="secondary"
              :disabled="confirming"
              @click="cancel"
            >
              {{ t('panel.updates.cancel') }}
            </AppButton>
          </div>
        </section>

        <p v-if="message" class="updates__error" role="alert">{{ message }}</p>

        <details v-if="!lock" class="updates__upload" :open="!status.outbound">
          <summary>{{ t('panel.updates.upload') }}</summary>
          <form class="updates__upload-form" novalidate @submit.prevent="upload">
            <p class="updates__hint">{{ t('panel.updates.uploadHint') }}</p>
            <FormField id="updates-archive" :label="t('panel.updates.uploadArchive')">
              <FileInput
                id="updates-archive"
                v-model="archive"
                accept=".zip,application/zip"
                :disabled="busy"
              />
            </FormField>
            <FormField id="updates-manifest" :label="t('panel.updates.uploadManifest')">
              <FileInput
                id="updates-manifest"
                v-model="manifest"
                accept=".json,application/json"
                :disabled="busy"
              />
            </FormField>
            <p v-if="uploaded !== null && archive" class="updates__hint" role="status">
              {{
                t('panel.updates.uploading', {
                  received: formatBytes(uploaded, locale),
                  size: formatBytes(archive.size, locale),
                })
              }}
            </p>
            <div v-if="uploadPro" class="updates__backup" role="status">
              <h3 class="updates__heading">{{ t('panel.updates.proTitle') }}</h3>
              <p class="updates__hint">{{ t('panel.updates.proNeeded', { pro: uploadPro }) }}</p>
              <label class="updates__check">
                <AppSwitch v-model="acceptUploadPro" />
                {{ t('panel.updates.proAccept', { pro: uploadPro }) }}
              </label>
            </div>
            <div>
              <AppButton
                type="submit"
                variant="secondary"
                :busy="starting"
                :disabled="
                  !archive ||
                  !manifest ||
                  busy ||
                  !status.trusted ||
                  (uploadPro !== null && !acceptUploadPro)
                "
              >
                {{ t('panel.updates.uploadSubmit') }}
              </AppButton>
            </div>
          </form>
        </details>
      </template>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.updates {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  &__card,
  &__upload {
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__card {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-s);
  }

  &__version {
    margin: 0;
    font-weight: 500;
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);
  }

  &__heading {
    margin: var(--space-xs) 0 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);

    a {
      color: var(--color-accent);
    }
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__failures {
    margin: var(--space-xs) 0 0;
    padding-left: var(--space-m);
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs) var(--space-s);
    align-items: center;
  }

  // The answer of the last check, read before the button that asks again.
  &__current {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    justify-self: start;
    margin: 0;
    padding: var(--space-2xs) var(--space-s);
    font-size: var(--text-s);
    font-weight: 500;
    color: var(--color-success);
    background: var(--color-success-soft);
    border-radius: 999px;
  }

  // The button, with when it last asked right under it.
  &__recheck {
    display: grid;
    gap: var(--space-2xs);
    justify-items: start;
  }

  &__requirements {
    display: grid;
    margin: 0;
    padding: 0;
    list-style: none;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__requirement {
    display: grid;
    grid-template-columns: 1fr auto;
    gap: var(--space-2xs) var(--space-m);
    align-items: center;
    padding: var(--space-xs) var(--space-m);
    font-size: var(--text-s);

    & + & {
      border-top: 1px solid var(--color-border);
    }
  }

  &__state {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    font-weight: 500;
    color: var(--color-success);
    background: var(--color-success-soft);
    border-radius: 999px;
  }

  &__requirement--failed &__state {
    color: var(--color-danger);
    background: var(--color-danger-soft);
  }

  &__requirement-help {
    grid-column: 1 / -1;
    color: var(--color-muted);
  }

  &__backup {
    display: grid;
    gap: var(--space-xs);
    padding: var(--space-s) var(--space-m);
    background: var(--color-warning-soft);
    border-radius: var(--radius-l);
  }

  &__backup &__heading {
    margin: 0;
  }

  &__link {
    justify-self: start;
    font-size: var(--text-s);
    color: var(--color-accent);
  }

  &__check {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__job-label {
    margin: 0;
    font-weight: 500;
  }

  &__bar {
    width: 100%;
    height: 0.5rem;
    overflow: hidden;
    appearance: none;
    background: var(--color-neutral-soft);
    border: 0;
    border-radius: 999px;

    &::-webkit-progress-bar {
      background: var(--color-neutral-soft);
    }

    &::-webkit-progress-value {
      background: var(--color-accent);
      border-radius: 999px;
      transition: width 0.2s ease;
    }

    &::-moz-progress-bar {
      background: var(--color-accent);
      border-radius: 999px;
    }
  }

  &__upload summary {
    font-weight: 600;
    cursor: pointer;
  }

  // The upload panel is a <details> and stays a block: as a grid it would
  // keep a row for its closed content, leaving more room below the summary
  // than above it. Its form sets the width instead.
  &__upload-form {
    display: grid;
    gap: var(--space-s);
    max-width: var(--form-width);
    margin-top: var(--space-s);
  }
}
</style>
