<script setup lang="ts">
import { DatabaseBackup, ShieldCheck, Trash2, TriangleAlert } from '@lucide/vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import FileInput from '../../shared/components/FileInput.vue'
import FormField from '../../shared/components/FormField.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import {
  downloadUrl,
  isRunning,
  progressPercent,
  reasonLabel,
  needsCheck,
  runBackupJob,
  stageOf,
  type Backup,
  type BackupJob,
  type BackupList,
  type ContentCount,
  statusOf,
} from '../backups/backups'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { formatBytes } from '../media/assets'
import { sendFile } from '../media/upload'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'

/**
 * Backups of the project for admins: make one (with the media library or
 * not) and watch it being made batch by batch, while the page stays open,
 * and then checked, so nobody has to know that a backup can be damaged;
 * list them with why each was made, download, check again, and delete
 * them; and choose how many to keep. A backup left running when the page closed
 * continues when it opens again. Opened with `?backup={file}` (from the
 * schema history), it marks that backup and scrolls to it, or says it is
 * no longer kept. Any of them, or one uploaded here, can be restored: the
 * page says what that changes first, and then opens the sign-in screen, since
 * it signs everyone out.
 */
const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const dates = useDateFormat()
const toasts = useToasts()

const backups = ref<Backup[]>([])
const job = ref<BackupJob | null>(null)
const keep = ref('')
const savedKeep = ref(0)
const freeBytes = ref<number | null>(null)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const withMedia = ref(false)
const starting = ref(false)
const savingKeep = ref(false)
const keepError = ref('')
const message = ref('')
const running = ref(false)
/** The backup whose deletion is being confirmed. */
const confirmingDelete = ref<Backup | null>(null)
const deleting = ref(false)
const deleteOpen = computed({
  get: () => confirmingDelete.value !== null,
  set: (open) => {
    if (!open) confirmingDelete.value = null
  },
})
/** The backup whose restoring is being confirmed. */
const confirmingRestore = ref<Backup | null>(null)
const restoreError = ref('')
const restoreStarting = ref(false)
const restoreOpen = computed({
  get: () => confirmingRestore.value !== null,
  set: (open) => {
    if (!open) confirmingRestore.value = null
  },
})
/** What content there is now, to compare with a backup's. */
const current = ref<ContentCount | null>(null)
const archive = ref<File | null>(null)
/** Bytes of the archive sent so far, while it uploads. */
const sent = ref<number | null>(null)
const uploadError = ref('')
const header = useTemplateRef('header')
const rows = useTemplateRef('rows')
/** The backup the address points at (`?backup=`), to mark. */
const pointed = computed(() =>
  typeof route.query.backup === 'string' && route.query.backup !== '' ? route.query.backup : null,
)
const pointedGone = computed(
  () =>
    pointed.value !== null &&
    loadState.value === 'ready' &&
    !backups.value.some((backup) => backup.file === pointed.value),
)
/** Whether the pointed backup was scrolled to, once. */
let revealed = false
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))

/**
 * The loop that may run: a new loop, a cancellation, or leaving the page
 * moves it on, so a loop started before stops after its batch.
 */
let generation = 0

const percent = computed(() => (job.value ? progressPercent(job.value) : null))
const busy = computed(() => running.value || (job.value !== null && isRunning(job.value)))

async function load(): Promise<void> {
  try {
    const list = await operation<BackupList>('backups.list')
    backups.value = list.backups
    freeBytes.value = list.freeBytes
    current.value = list.content
    // A reload while someone is typing keeps what they typed.
    if (keep.value === '' || keep.value === String(savedKeep.value)) {
      keep.value = String(list.keep)
    }
    savedKeep.value = list.keep
    loadState.value = 'ready'
    void reveal()

    if (list.job && list.job.error === null && !running.value) {
      void follow(list.job)
    } else if (list.job) {
      job.value = list.job
      message.value = list.job.error ? reason(list.job.error, list.job.report.files) : ''
    }
  } catch {
    loadState.value = 'failed'
  }
}

/** Scrolls to the backup the address points at, the first time the list shows it. */
async function reveal(): Promise<void> {
  if (revealed || pointed.value === null) return

  await nextTick()
  const row = rows.value?.querySelector('[aria-current="true"]')

  if (row) {
    revealed = true
    row.scrollIntoView({ block: 'center' })
  }
}

/** Why a backup was made and when it was uploaded, or a dash when neither is known. */
function reasonText(backup: Backup): string {
  const label = reasonLabel(backup.reason)
  const parts = label ? [t(`panel.backups.origins.${label.key}`, label.count)] : []

  if (backup.uploadedAt !== null)
    parts.push(t('panel.backups.uploaded', { date: dates.dateTime(backup.uploadedAt) }))

  return parts.join(', ') || '—'
}

/**
 * Runs a job while the page stays open, then shows how it ended. A backup
 * just made is checked next; `doneMessage` says that check, or the one of
 * a backup just uploaded, went well.
 */
async function follow(started: BackupJob, doneMessage?: string): Promise<void> {
  const mine = ++generation
  const stopped = (): boolean => mine !== generation

  job.value = started
  message.value = ''
  running.value = true

  try {
    const last = await runBackupJob(
      started,
      async (id) => (await operation<{ job: BackupJob }>('backups.run', { id })).job,
      (seen) => {
        job.value = seen
      },
      stopped,
    )

    if (stopped()) return

    job.value = last

    if (last.kind === 'backups.restore' && last.state === 'done') {
      signInAgain()
    } else if (last.state === 'failed') {
      // Nothing to go on with: the list says what it found about the backup.
      job.value = null
      await load()
      message.value = reason(last.error ?? 'unexpected')
    } else if (last.error !== null) {
      message.value = reason(last.error, last.report.files)
    } else if (needsCheck(last)) {
      // The list shows the backup while it is checked, and whatever happens to the check.
      await load()

      if (stopped()) return

      await checkMade(last)
    } else if (last.state === 'done') {
      finished(last, doneMessage)
    }
  } catch (error) {
    if (stopped()) return

    // The answer of the last step was lost, but the session went with it.
    if (
      job.value?.report.stage === 'swap' &&
      error instanceof ApiError &&
      (error.status === 401 || error.status === 404)
    ) {
      signInAgain()
    } else {
      message.value = errorMessage(error)
    }
  } finally {
    if (!stopped()) running.value = false
  }
}

/**
 * Opens the sign-in screen once a backup is restored. It loads the page
 * again, since everything the panel keeps is of the project as it was.
 */
function signInAgain(): void {
  window.location.assign(router.resolve({ name: 'login', query: { restored: '1' } }).href)
}

/** Checks the backup a job just made; one whose check cannot start stays in the list, not checked. */
async function checkMade(made: BackupJob): Promise<void> {
  const mine = generation

  try {
    const check = await startCheck(made.report.file)

    if (mine === generation) await follow(check, t('panel.backups.createdMessage'))
  } catch {
    if (mine !== generation) return

    job.value = null
    message.value = t('panel.backups.checkNotStarted')
  }
}

async function startCheck(file: string): Promise<BackupJob> {
  return (await operation<{ job: BackupJob }>('backups.verify', { file })).job
}

/**
 * Says how a check ended: of a backup just made or uploaded, with
 * `doneMessage`, or of one in the list. A backup someone else's work made, such as applying schema
 * changes, only joins the list.
 */
function finished(last: BackupJob, doneMessage?: string): void {
  const { file, valid } = last.report

  job.value = null

  if (last.kind === 'backups.create') {
    void load()
    return
  }

  if (!valid) toasts.show(t('panel.backups.damagedMessage', { file }), 'error')
  else toasts.show(doneMessage ?? t('panel.backups.verifiedMessage', { file }))

  void load()
}

async function create(): Promise<void> {
  starting.value = true
  message.value = ''

  try {
    const { job: started } = await operation<{ job: BackupJob }>('backups.create', {
      media: withMedia.value,
    })
    void follow(started)
  } catch (error) {
    message.value = errorMessage(error)
  } finally {
    starting.value = false
  }
}

async function verify(backup: Backup): Promise<void> {
  message.value = ''

  try {
    void follow(await startCheck(backup.file))
  } catch (error) {
    message.value = errorMessage(error)
  }
}

/** Uploads the chosen backup, then checks it, as one made here is. */
async function upload(): Promise<void> {
  if (!archive.value) return

  sent.value = 0
  uploadError.value = ''

  try {
    const id = await sendFile(archive.value, {
      purpose: 'backup',
      onProgress: (received) => {
        sent.value = received
      },
    })
    const { backup } = await operation<{ backup: Backup }>('backups.upload', { upload: id })
    archive.value = null
    await load()
    void follow(await startCheck(backup.file), t('panel.backups.uploadedMessage'))
  } catch (error) {
    uploadError.value = errorMessage(error)
  } finally {
    sent.value = null
  }
}

/** What a row offers behind its "⋯": no check while a job runs. */
function menuItems(backup: Backup): ActionMenuItem<'check' | 'delete'>[] {
  const check = {
    key: 'check' as const,
    label: t(backup.verification ? 'panel.backups.checkAgain' : 'panel.backups.check'),
    icon: ShieldCheck,
  }

  return [
    ...(busy.value ? [] : [check]),
    { key: 'delete', label: t('panel.backups.delete'), icon: Trash2, danger: true },
  ]
}

function act(backup: Backup, key: 'check' | 'delete'): void {
  if (key === 'check') void verify(backup)
  else confirmingDelete.value = backup
}

function askRestore(backup: Backup): void {
  restoreError.value = ''
  confirmingRestore.value = backup
}

async function restore(): Promise<void> {
  const backup = confirmingRestore.value

  if (!backup) return

  restoreStarting.value = true
  restoreError.value = ''

  try {
    const { job: started } = await operation<{ job: BackupJob }>('backups.restore', {
      file: backup.file,
    })
    confirmingRestore.value = null
    void follow(started)
    await nextTick()
    header.value?.focus()
  } catch (error) {
    restoreError.value = errorMessage(error)
  } finally {
    restoreStarting.value = false
  }
}

async function cancel(): Promise<void> {
  const stopping = job.value

  if (!stopping) return

  generation++
  running.value = false
  message.value = ''

  try {
    await operation('backups.cancel', { id: stopping.id })
    toasts.show(t(`panel.backups.cancelledMessage.${stopping.kind.replace('backups.', '')}`))
    job.value = null
  } catch (error) {
    message.value = errorMessage(error)
  }

  await load()
}

/** Runs a job again after the reason it stopped was dealt with. */
function retry(): void {
  if (job.value) void follow({ ...job.value, error: null })
}

async function saveKeep(): Promise<void> {
  savingKeep.value = true
  keepError.value = ''

  try {
    const { settings } = await operation<{ settings: { keepBackups: number } }>(
      'project.settings.update',
      { keepBackups: Number(keep.value) },
    )
    savedKeep.value = settings.keepBackups
    toasts.show(t('panel.backups.keepSaved', { count: settings.keepBackups }))
  } catch (error) {
    keepError.value =
      error instanceof ApiError && error.errors.keepBackups
        ? t('panel.backups.keepInvalid')
        : t('panel.errors.unexpected')
  } finally {
    savingKeep.value = false
  }
}

async function remove(): Promise<void> {
  const backup = confirmingDelete.value

  if (!backup) return

  deleting.value = true
  message.value = ''

  try {
    await operation('backups.delete', { file: backup.file })
    toasts.show(t('panel.backups.deletedMessage'))
  } catch (error) {
    message.value = error instanceof ApiError && error.status === 404 ? '' : errorMessage(error)
  } finally {
    deleting.value = false
    confirmingDelete.value = null
  }

  await load()
  await nextTick()
  header.value?.focus()
}

function reason(code: string, files: string[] = []): string {
  return te(`panel.backups.reasons.${code}`)
    ? t(`panel.backups.reasons.${code}`, { files: files.join(', ') })
    : t('panel.errors.unexpected')
}

function errorMessage(error: unknown): string {
  if (error instanceof ApiError && error.errors.size === 'too_large')
    return t('panel.media.uploadErrors.too_large')

  return error instanceof ApiError && error.reason
    ? reason(error.reason, error.details.files as string[] | undefined)
    : t('panel.errors.unexpected')
}

/** Such as "14 models and 120 records". */
function counted(content: ContentCount): string {
  return new Intl.ListFormat(locale.value, { type: 'conjunction' }).format([
    t('panel.backups.parts.models', content.models),
    t('panel.backups.parts.records', content.records),
  ])
}

/**
 * What a backup holds, such as "14 models, 120 records, project images, and
 * 12 media files", or "Database, structure…" when Croon did not count it.
 */
function contents(backup: Backup): string {
  const parts = backup.content
    ? [
        t('panel.backups.parts.models', backup.content.models),
        t('panel.backups.parts.records', backup.content.records),
      ]
    : [t('panel.backups.parts.database'), t('panel.backups.parts.schema')]

  if (backup.counts.project > 0) parts.push(t('panel.backups.parts.images'))
  if (backup.counts.private > 0) parts.push(t('panel.backups.parts.private', backup.counts.private))
  if (backup.media) parts.push(t('panel.backups.parts.media', backup.counts.media))

  return new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(parts)
}

function stageText(shown: BackupJob): string {
  const { processed, total } = shown.progress

  return t(`panel.backups.stages.${stageOf(shown)}`, { processed, total })
}

onMounted(load)
onBeforeUnmount(() => {
  generation++
})
</script>

<template>
  <PageColumn class="backups" :aria-busy="loadState === 'loading'">
    <PageHeader ref="header" :title="t('panel.backups.title')" docs="backups">
      <template #meta>
        {{ t('panel.backups.intro') }}
        {{ t('panel.backups.otherHint') }}
        <RouterLink :to="{ name: 'packages' }">{{ t('panel.backups.otherLink') }}</RouterLink>
      </template>
    </PageHeader>

    <div class="backups__body">
      <div class="backups__forms">
        <form class="backups__form" novalidate @submit.prevent="create">
          <h2 class="backups__subtitle">{{ t('panel.backups.create') }}</h2>
          <label class="backups__check">
            <AppSwitch v-model="withMedia" :disabled="busy" aria-describedby="backups-media-hint" />
            {{ t('panel.backups.withMedia') }}
          </label>
          <p id="backups-media-hint" class="backups__hint">
            {{ t('panel.backups.withMediaHint') }}
          </p>
          <p v-if="freeBytes !== null" class="backups__hint">
            {{ t('panel.backups.freeSpace', { size: formatBytes(freeBytes, locale) }) }}
          </p>
          <div>
            <AppButton type="submit" :busy="starting" :disabled="busy">
              {{ t('panel.backups.submit') }}
            </AppButton>
          </div>
        </form>

        <form class="backups__form" novalidate @submit.prevent="upload">
          <h2 class="backups__subtitle">{{ t('panel.backups.upload') }}</h2>
          <FormField
            id="backups-archive"
            :label="t('panel.backups.uploadFile')"
            :hint="t('panel.backups.uploadHint')"
            :error="uploadError || undefined"
          >
            <template #default="{ describedBy }">
              <FileInput
                id="backups-archive"
                v-model="archive"
                accept=".zip,application/zip"
                :disabled="sent !== null || busy"
                :described-by="describedBy"
              />
            </template>
          </FormField>
          <p v-if="sent !== null && archive" class="backups__hint" role="status">
            {{
              t('panel.backups.uploading', {
                received: formatBytes(sent, locale),
                size: formatBytes(archive.size, locale),
              })
            }}
          </p>
          <div>
            <AppButton
              type="submit"
              variant="secondary"
              :busy="sent !== null"
              :disabled="!archive || busy"
            >
              {{ t('panel.backups.uploadSubmit') }}
            </AppButton>
          </div>
        </form>
      </div>

      <section v-if="job" class="backups__job" :aria-label="t('panel.backups.progress')">
        <p class="backups__job-label" role="status" aria-live="polite">
          {{ stageText(job) }}
        </p>
        <progress
          class="backups__bar"
          :value="percent ?? undefined"
          max="100"
          :aria-label="t('panel.backups.progress')"
        />
        <p class="backups__hint">
          {{
            t(
              !running
                ? 'panel.backups.paused'
                : job.kind === 'backups.restore'
                  ? 'panel.backups.restoreKeepOpen'
                  : 'panel.backups.keepOpen',
            )
          }}
        </p>
        <div class="backups__job-actions">
          <AppButton v-if="!running" variant="secondary" @click="retry">
            {{ t(job.error ? 'panel.backups.retry' : 'panel.backups.resume') }}
          </AppButton>
          <!-- Nothing to cancel between a backup's end and the start of its check. -->
          <AppButton variant="secondary" :disabled="!isRunning(job)" @click="cancel">
            {{ t('panel.backups.cancel') }}
          </AppButton>
        </div>
      </section>

      <p v-if="message" class="backups__error" role="alert">{{ message }}</p>
      <p v-if="pointedGone" class="backups__hint" role="status">
        {{ t('panel.backups.notKept', { file: pointed }) }}
      </p>
      <p v-if="loadState === 'failed'" class="backups__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <EmptyState
        v-else-if="loadState === 'ready' && backups.length === 0"
        :icon="DatabaseBackup"
        :title="t('panel.backups.empty')"
      />
      <div v-else-if="backups.length > 0 || showSkeleton" class="backups__table-wrapper">
        <table class="backups__table">
          <thead>
            <tr>
              <th scope="col">{{ t('panel.backups.date') }}</th>
              <th scope="col">{{ t('panel.backups.reason') }}</th>
              <th scope="col">{{ t('panel.backups.size') }}</th>
              <th scope="col">{{ t('panel.backups.contents') }}</th>
              <th scope="col">{{ t('panel.backups.status') }}</th>
              <th scope="col">
                <span class="visually-hidden">{{ t('panel.backups.actions') }}</span>
              </th>
            </tr>
          </thead>
          <tbody v-if="loadState === 'loading'">
            <tr v-for="row in 2" :key="row">
              <td><AppSkeleton width="8rem" /></td>
              <td><AppSkeleton width="10rem" /></td>
              <td><AppSkeleton width="4rem" /></td>
              <td><AppSkeleton width="12rem" /></td>
              <td><AppSkeleton width="6rem" /></td>
              <td><AppSkeleton width="10rem" /></td>
            </tr>
          </tbody>
          <tbody v-else ref="rows">
            <tr
              v-for="backup in backups"
              :key="backup.file"
              class="backups__row"
              :class="{ 'backups__row--current': backup.file === pointed }"
              :aria-current="backup.file === pointed ? 'true' : undefined"
            >
              <td class="backups__date">{{ dates.dateTime(backup.createdAt) }}</td>
              <td class="backups__reason">{{ reasonText(backup) }}</td>
              <td>{{ formatBytes(backup.bytes, locale) }}</td>
              <td class="backups__contents">{{ contents(backup) }}</td>
              <td>
                <AppTooltip
                  v-slot="{ id }"
                  :text="t(`panel.backups.statuses.${statusOf(backup)}.help`)"
                >
                  <span
                    class="backups__badge"
                    :class="`backups__badge--${statusOf(backup)}`"
                    tabindex="0"
                    :aria-describedby="id"
                  >
                    {{ t(`panel.backups.statuses.${statusOf(backup)}.label`) }}
                  </span>
                </AppTooltip>
              </td>
              <td>
                <div class="backups__row-actions">
                  <AppButton
                    variant="secondary"
                    :disabled="busy || sent !== null"
                    @click="askRestore(backup)"
                  >
                    {{ t('panel.backups.restore') }}
                  </AppButton>
                  <a
                    class="backups__download"
                    :href="downloadUrl(backup.file)"
                    :download="backup.file"
                    :aria-label="
                      t('panel.backups.downloadLabel', { date: dates.dateTime(backup.createdAt) })
                    "
                  >
                    {{ t('panel.backups.download') }}
                  </a>
                  <ActionMenu
                    :label="t('panel.backups.menu', { date: dates.dateTime(backup.createdAt) })"
                    :items="menuItems(backup)"
                    @select="act(backup, $event)"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="backups.length > 0" class="backups__hint">{{ t('panel.backups.sensitive') }}</p>

      <form class="backups__keep" novalidate @submit.prevent="saveKeep">
        <FormField
          id="backups-keep"
          :label="t('panel.backups.keep')"
          :hint="t('panel.backups.keepHint')"
          :error="keepError || undefined"
        >
          <template #default="{ describedBy }">
            <span class="backups__keep-row">
              <input
                id="backups-keep"
                v-model="keep"
                type="number"
                min="1"
                max="50"
                step="1"
                inputmode="numeric"
                :aria-describedby="describedBy"
                :aria-invalid="keepError !== ''"
              />
              <AppButton
                type="submit"
                variant="secondary"
                :busy="savingKeep"
                :disabled="keep === String(savedKeep)"
              >
                {{ t('panel.common.save') }}
              </AppButton>
            </span>
          </template>
        </FormField>
      </form>
    </div>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="
        t('panel.backups.deleteTitle', {
          date: confirmingDelete ? dates.dateTime(confirmingDelete.createdAt) : '',
        })
      "
      :action="t('panel.backups.deleteAction')"
      :busy="deleting"
      @confirm="remove"
    >
      <p>{{ t('panel.backups.deleteText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="restoreOpen"
      :title="
        t('panel.backups.restoreTitle', {
          date: confirmingRestore ? dates.dateTime(confirmingRestore.createdAt) : '',
        })
      "
      :action="t('panel.backups.restoreAction')"
      :busy="restoreStarting"
      :error="restoreError || undefined"
      @confirm="restore"
    >
      <template v-if="confirmingRestore">
        <p>{{ t('panel.backups.restoreText') }}</p>
        <dl v-if="confirmingRestore.content && current" class="backups__compare">
          <div class="backups__side">
            <dt>{{ t('panel.backups.restoreInBackup') }}</dt>
            <dd>{{ counted(confirmingRestore.content) }}</dd>
          </div>
          <div class="backups__side">
            <dt>{{ t('panel.backups.restoreNow') }}</dt>
            <dd>{{ counted(current) }}</dd>
          </div>
        </dl>
        <AppNotice tone="warning" :icon="TriangleAlert">
          {{ t('panel.backups.restoreLoss') }}
          <template v-if="confirmingRestore.media" #details>
            {{ t('panel.backups.restoreMedia') }}
          </template>
        </AppNotice>
        <ul class="backups__facts">
          <li v-if="!confirmingRestore.media">{{ t('panel.backups.restoreNoMedia') }}</li>
          <li v-if="confirmingRestore.otherInstallation">{{ t('panel.backups.restoreOther') }}</li>
          <li>{{ t('panel.backups.restoreSafety') }}</li>
          <li>{{ t('panel.backups.restoreSignIn') }}</li>
        </ul>
      </template>
    </ConfirmDialog>
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.backups {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  // Side by side where both fit, so the list stays near the top.
  &__forms {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr));
    gap: var(--space-m);
  }

  // Their controls keep the measure of a settings form.
  &__form,
  &__job {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-s);
    align-content: start;
    padding: 1.25rem;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__subtitle {
    margin: 0;
    font-size: var(--text-m);
  }

  &__check {
    display: flex;
    gap: 0.625rem;
    align-items: center;
    font-size: var(--text-s);
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  // What the two hold is the first thing to check before restoring.
  &__compare {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 8rem), 1fr));
    gap: var(--space-s) var(--space-m);
    padding: var(--space-s) var(--space-m);
    margin: var(--space-2xs) 0;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__side {
    dt {
      font-size: var(--text-hint);
    }

    dd {
      margin: 0;
      font-weight: 600;
      color: var(--color-text);
    }
  }

  &__facts {
    display: grid;
    gap: var(--space-xs);
    padding-left: 1.125rem;
    margin: var(--space-2xs) 0 0;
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

  &__job-actions,
  &__row-actions {
    display: flex;
    gap: var(--space-xs);
  }

  &__row-actions {
    align-items: center;
    justify-content: flex-end;
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__table-wrapper {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;
  }

  &__table &__date {
    font-weight: 500;
    color: var(--color-text);
  }

  // These may take two lines, so the row's actions stay in view.
  &__table &__reason,
  &__table &__contents {
    min-width: 8rem;
    white-space: normal;
  }

  // The backup the schema history linked to.
  &__row--current td {
    background: var(--color-accent-soft);
  }

  &__badge {
    padding: 0.0625rem 0.4375rem;
    font-size: var(--text-xs);
    color: var(--color-muted);
    white-space: nowrap;
    background: var(--color-neutral-soft);
    border-radius: 999px;

    &--intact {
      color: var(--color-success);
      background: var(--color-success-soft);
    }

    &--damaged {
      color: var(--color-danger);
      background: var(--color-danger-soft);
    }
  }

  // A link that downloads, drawn as the secondary buttons beside it.
  &__download {
    display: inline-flex;
    align-items: center;
    height: var(--control-height);
    padding: 0 var(--space-s);
    font-size: var(--text-s);
    font-weight: 500;
    line-height: 1;
    color: var(--color-text);
    text-decoration: none;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius);
    transition: background-color 0.12s;

    &:hover {
      background: var(--color-hover);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__keep {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
  }

  &__keep-row {
    display: flex;
    gap: var(--space-xs);
    align-items: center;

    input {
      width: 6rem;
    }
  }
}
</style>
