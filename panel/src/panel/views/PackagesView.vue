<script setup lang="ts">
import {
  CircleCheck,
  FileText,
  Image as ImageIcon,
  KeyRound,
  Layers,
  Package as PackageIcon,
  Users,
} from '@lucide/vue'
import type { Component } from 'vue'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { ApiError, operation, serverStopped } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import AppSwitch from '../../shared/components/AppSwitch.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import FileInput from '../../shared/components/FileInput.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useSession } from '../auth/session'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import InstallPackageDialog from '../packages/InstallPackageDialog.vue'
import PackageStructure from '../packages/PackageStructure.vue'
import SchemaFileList from '../packages/SchemaFileList.vue'
import { formatBytes } from '../media/assets'
import { sendFile } from '../media/upload'
import {
  defaultParts,
  downloadUrl,
  exportInput,
  importedParts,
  isRunning,
  leavesChanges,
  mismatchedModels,
  needsConfirmation,
  needsPassword,
  originName,
  packageTypesFor,
  passwordProblem,
  progressPercent,
  resultRows,
  runPackageJob,
  exportNeedsPassword,
  visiblePasswordProblem,
  writtenFiles,
  type ExportChoice,
  type Package,
  type PackageJob,
  type PackageList,
  type PackagePart,
  type PackageType,
  type ResultRow,
} from '../packages/packages'
import { useDateFormat } from '../preferences/usePreferences'
import { useToasts } from '../toasts'

/**
 * Export packages for admins and developers: make one (project, content,
 * or complete, of the types the person may make; a complete one with a
 * password, which also seals people and secrets when chosen, and with the
 * Croon release unless left out) and watch it being made; list,
 * download, and delete packages; and import one, uploaded or from the
 * list: it is checked and previewed first, then the parts chosen are
 * imported, with the password and, in production, the project's name
 * typed. Work left running when the page closed continues when it opens
 * again. The server decides what each person sees and may do; this only
 * offers what it would allow.
 */
const { t, te, n, locale } = useI18n()
const session = useSession()
const types = packageTypesFor(
  session.actor.value ?? { permissions: [], scope: { models: null, locales: null } },
)
const dates = useDateFormat()
const toasts = useToasts()

const packages = ref<Package[]>([])
const encryption = ref(true)
const freeBytes = ref<number | null>(null)
const keep = ref(0)
const installer = ref<string | null>(null)
const installing = ref<Package | null>(null)
const installOpen = computed({
  get: () => installing.value !== null,
  set: (open: boolean) => {
    if (!open) installing.value = null
  },
})
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')
const choice = reactive<ExportChoice>({
  type: types.includes('content') ? 'content' : 'project',
  media: true,
  personalData: false,
  users: false,
  secrets: false,
  release: true,
  password: '',
  repeat: '',
})
const exportJob = ref<PackageJob | null>(null)
const exportRunning = ref(false)
const exportMessage = ref('')
const starting = ref(false)
const importJob = ref<PackageJob | null>(null)
const importRunning = ref(false)
const importMessage = ref('')
const archive = ref<File | null>(null)
const uploaded = ref<number | null>(null)
const uploading = ref(false)
const parts = ref<PackagePart[]>([])
const password = ref('')
const confirmation = ref('')
const reimport = ref(false)
/** The inspection whose preview the import form was filled for. */
const previewOf = ref<string | null>(null)
const confirming = ref(false)
const confirmingDelete = ref<Package | null>(null)
const deleting = ref(false)
const deleteOpen = computed({
  get: () => confirmingDelete.value !== null,
  set: (open) => {
    if (!open) confirmingDelete.value = null
  },
})
const header = useTemplateRef('header')
const showSkeleton = useDelayedFlag(computed(() => loadState.value === 'loading'))

/**
 * The loops that may run, one for exports and one for imports: a new
 * loop, a cancellation, or leaving the page moves it on, so a loop
 * started before stops after its batch.
 */
const generations = { export: 0, import: 0 }

const typeOptions = computed(() =>
  types.map((value) => ({
    value,
    label: t(`panel.packages.types.${value}`),
  })),
)
const protecting = computed(() => exportNeedsPassword(choice))
const passwordError = computed(() => {
  const problem = visiblePasswordProblem(choice)

  return problem === null ? '' : t(`panel.packages.passwordErrors.${problem}`)
})
const exporting = computed(() => exportJob.value !== null && isRunning(exportJob.value))
const preview = computed(() =>
  importJob.value?.state === 'checked' ? (importJob.value.report.preview ?? null) : null,
)
const mismatch = computed(() => (preview.value ? mismatchedModels(preview.value) : []))
const imported = computed(() => (preview.value ? importedParts(preview.value) : []))
const takesImported = computed(() => parts.value.some((part) => imported.value.includes(part)))
const asksPassword = computed(() => needsPassword(parts.value))
const asksConfirmation = computed(() =>
  preview.value ? needsConfirmation(preview.value, parts.value) : false,
)
const canImport = computed(
  () =>
    parts.value.length > 0 &&
    (!asksPassword.value || password.value !== '') &&
    (!asksConfirmation.value || confirmation.value === preview.value?.confirmation) &&
    (!takesImported.value || reimport.value),
)
const importedFile = computed(() => importJob.value?.report.file ?? '')
/** The schema files the finished import wrote and removed, when its report lists them. */
const importedFiles = computed(() =>
  importJob.value?.report.result ? writtenFiles(importJob.value.report.result) : null,
)
/** Whether the finished import left changes waiting in Schema › Changes. */
const importLeavesChanges = computed(() =>
  importJob.value?.report.result ? leavesChanges(importJob.value.report.result) : false,
)
/** The name of the project the package being imported comes from; null when it has none. */
const importedOrigin = computed(() => {
  const origin = importJob.value?.report.package?.origin

  return origin ? originName(origin) : null
})

async function load(): Promise<void> {
  try {
    const list = await operation<PackageList>('packages.list')
    packages.value = list.packages
    encryption.value = list.encryption
    freeBytes.value = list.freeBytes
    keep.value = list.keep
    installer.value = list.installer
    loadState.value = 'ready'

    if (list.export && list.export.error === null && !exportRunning.value) {
      void followExport(list.export)
    } else if (list.export) {
      exportJob.value = list.export
      exportMessage.value = list.export.error ? reason(list.export.error) : ''
    }

    if (list.import && importJob.value?.id !== list.import.id) showImport(list.import)
  } catch {
    loadState.value = 'failed'
  }
}

/** Runs an export while the page stays open, then shows how it ended. */
async function followExport(started: PackageJob): Promise<void> {
  const mine = ++generations.export
  const stopped = (): boolean => mine !== generations.export

  exportJob.value = started
  exportMessage.value = ''
  exportRunning.value = true

  try {
    const last = await runPackageJob(started, run, (seen) => (exportJob.value = seen), stopped)

    if (stopped()) return

    exportJob.value = last

    if (last.error !== null) {
      exportMessage.value = reason(last.error)
    } else if (last.state === 'done') {
      exportJob.value = null
      toasts.show(t('panel.packages.createdMessage'))
      await load()
      if (!stopped()) offerInstall(packages.value.find((item) => item.file === last.report.file))
    }
  } catch (error) {
    if (!stopped()) exportMessage.value = errorMessage(error)
  } finally {
    if (!stopped()) exportRunning.value = false
  }
}

/** Whether a package carries Croon and this installation knows where its installer is. */
function carriesCroon(item: Package | undefined): item is Package {
  return Boolean(item?.release) && installer.value !== null
}

/** Explains how to install a new server from a package that carries Croon. */
function offerInstall(item: Package | undefined): void {
  if (carriesCroon(item)) installing.value = item
}

/**
 * Downloading a package that carries Croon opens the explanation instead,
 * which offers the package beside the installer it needs; any other
 * package downloads at once.
 */
function download(event: MouseEvent, item: Package): void {
  if (!carriesCroon(item)) return

  event.preventDefault()
  offerInstall(item)
}

/** Shows an inspection or an import, following it while it runs when `follow`. */
function showImport(job: PackageJob, follow = true): void {
  importJob.value = job
  importMessage.value = job.error && job.state !== 'failed' ? reason(job.error) : ''

  // Once per inspection: a later look at the same job keeps what was chosen and typed.
  if (job.state === 'checked' && job.report.preview && previewOf.value !== job.id) {
    previewOf.value = job.id
    parts.value = defaultParts(job.report.preview)
    password.value = ''
    confirmation.value = ''
    reimport.value = false
  }

  if (follow && isRunning(job) && job.error === null) void followImport(job)
}

/** Runs an inspection or an import while the page stays open. */
async function followImport(started: PackageJob): Promise<void> {
  const mine = ++generations.import
  const stopped = (): boolean => mine !== generations.import

  importJob.value = started
  importMessage.value = ''
  importRunning.value = true

  try {
    const last = await runPackageJob(started, run, (seen) => showImport(seen, false), stopped)

    if (stopped()) return

    importRunning.value = false
    showImport(last)

    if (last.state === 'done') toasts.show(t('panel.packages.importedMessage'))
  } catch (error) {
    if (!stopped()) importMessage.value = errorMessage(error)
  } finally {
    if (!stopped()) importRunning.value = false
  }
}

async function run(id: string): Promise<PackageJob> {
  return (await operation<{ job: PackageJob }>('packages.run', { id })).job
}

async function create(): Promise<void> {
  if (passwordProblem(choice) !== null) return

  starting.value = true
  exportMessage.value = ''

  try {
    const { job } = await operation<{ job: PackageJob }>('packages.create', exportInput(choice))
    choice.password = ''
    choice.repeat = ''
    void followExport(job)
  } catch (error) {
    exportMessage.value = errorMessage(error)
  } finally {
    starting.value = false
  }
}

async function upload(): Promise<void> {
  if (!archive.value) return

  uploading.value = true
  uploaded.value = 0
  importMessage.value = ''

  try {
    const id = await sendFile(archive.value, {
      purpose: 'package',
      onProgress: (received) => {
        uploaded.value = received
      },
    })
    const { package: added } = await operation<{ package: Package }>('packages.upload', {
      upload: id,
    })
    archive.value = null
    await load()
    await inspect(added)
  } catch (error) {
    importMessage.value = errorMessage(error)
  } finally {
    uploading.value = false
    uploaded.value = null
  }
}

async function inspect(chosen: Package): Promise<void> {
  importMessage.value = ''

  try {
    const { job } = await operation<{ job: PackageJob }>('packages.inspect', { file: chosen.file })
    void followImport(job)
  } catch (error) {
    importMessage.value = errorMessage(error)
  }
}

async function confirmImport(): Promise<void> {
  const current = importJob.value

  if (!current || !canImport.value) return

  confirming.value = true
  importMessage.value = ''

  try {
    const { job } = await operation<{ job: PackageJob }>('packages.import', {
      id: current.id,
      parts: parts.value,
      reimport: reimport.value,
      ...(asksPassword.value ? { password: password.value } : {}),
      ...(asksConfirmation.value ? { confirmation: confirmation.value } : {}),
    })
    password.value = ''
    void followImport(job)
  } catch (error) {
    importMessage.value = errorMessage(error)
  } finally {
    confirming.value = false
  }
}

async function cancel(kind: 'export' | 'import'): Promise<void> {
  const current = kind === 'export' ? exportJob.value : importJob.value

  if (!current) return

  generations[kind]++

  try {
    await operation('packages.cancel', { id: current.id })
    // An import already confirmed keeps what it wrote.
    const outcome = kind === 'import' && current.state === 'converting' ? 'stopped' : kind
    toasts.show(t(`panel.packages.cancelledMessage.${outcome}`))
  } catch (error) {
    if (!(error instanceof ApiError && error.reason === 'finished')) {
      ;(kind === 'export' ? exportMessage : importMessage).value = errorMessage(error)
    }
  }

  if (kind === 'export') {
    exportJob.value = null
    exportRunning.value = false
  } else {
    closeImport()
  }

  await load()
}

/** Leaves an import that ended, or was cancelled, behind. */
function closeImport(): void {
  generations.import++
  importJob.value = null
  importRunning.value = false
  importMessage.value = ''
}

/** Runs a job again after the reason it stopped was dealt with. */
function retry(kind: 'export' | 'import'): void {
  const current = kind === 'export' ? exportJob.value : importJob.value

  if (!current) return

  if (kind === 'export') void followExport({ ...current, error: null })
  else void followImport({ ...current, error: null })
}

async function remove(): Promise<void> {
  const chosen = confirmingDelete.value

  if (!chosen) return

  deleting.value = true

  try {
    await operation('packages.delete', { file: chosen.file })
    toasts.show(t('panel.packages.deletedMessage'))
  } catch (error) {
    importMessage.value =
      error instanceof ApiError && error.status === 404 ? '' : errorMessage(error)
  } finally {
    deleting.value = false
    confirmingDelete.value = null
  }

  await load()
  await nextTick()
  header.value?.focus()
}

function togglePart(part: PackagePart, on: boolean): void {
  parts.value = on ? [...parts.value, part] : parts.value.filter((taken) => taken !== part)
}

function reason(code: string): string {
  return te(`panel.packages.reasons.${code}`)
    ? t(`panel.packages.reasons.${code}`)
    : t('panel.errors.unexpected')
}

function errorMessage(error: unknown): string {
  if (serverStopped(error)) return t('panel.errors.serverStopped')

  if (error instanceof ApiError && error.errors.password) {
    return t('panel.packages.passwordErrors.required')
  }

  return error instanceof ApiError && error.reason
    ? reason(error.reason)
    : t('panel.errors.unexpected')
}

/** What a package holds, such as "Structure, content, and 12 media files". */
function contents(item: Package): string {
  const held: string[] = []

  if (item.contains.project) held.push(t('panel.packages.parts.project'))
  if (item.contains.content) {
    held.push(t('panel.packages.parts.records', item.counts.records ?? 0))
    if (item.contains.media) held.push(t('panel.packages.parts.media', item.counts.mediaFiles ?? 0))
  }
  if (item.contains.users) held.push(t('panel.packages.parts.people'))
  if (item.contains.secrets) held.push(t('panel.packages.parts.secrets'))

  return new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(held)
}

function typeLabel(type: PackageType): string {
  return t(`panel.packages.types.${type}`)
}

function stageText(job: PackageJob): string {
  const { processed, total } = job.progress

  if (job.kind === 'packages.create') return t('panel.packages.stages.export', { processed, total })

  return t(
    job.state === 'checking' ? 'panel.packages.stages.inspect' : 'panel.packages.stages.import',
    {
      processed,
      total,
    },
  )
}

/** The icon beside each part of an import's outcome. */
const resultIcons: Record<ResultRow['part'], Component> = {
  project: Layers,
  records: FileText,
  assets: ImageIcon,
  people: Users,
  secrets: KeyRound,
}

onMounted(load)
onBeforeUnmount(() => {
  generations.export++
  generations.import++
})
</script>

<template>
  <PageColumn class="packages" :aria-busy="loadState === 'loading'">
    <PageHeader ref="header" :title="t('panel.packages.title')" docs="packages">
      <template #meta>
        {{ t('panel.packages.intro') }}
        <template v-if="session.can('project.manage')">
          {{ t('panel.packages.otherHint') }}
          <RouterLink :to="{ name: 'backups' }">{{ t('panel.packages.otherLink') }}</RouterLink>
        </template>
      </template>
    </PageHeader>

    <div class="packages__body">
      <form class="packages__panel" novalidate @submit.prevent="create">
        <h2 class="packages__subtitle">{{ t('panel.packages.create') }}</h2>
        <FormField
          id="packages-type"
          group
          :label="t('panel.packages.type')"
          :hint="t(`panel.packages.typeHints.${choice.type}`)"
        >
          <SegmentedControl
            v-model="choice.type"
            name="packages-type"
            labelledby="packages-type-label"
            described-by="packages-type-hint"
            :options="typeOptions"
          />
        </FormField>
        <template v-if="choice.type !== 'project'">
          <label class="packages__check">
            <AppSwitch v-model="choice.media" :disabled="exporting" />
            <span>
              {{ t('panel.packages.withMedia') }}
              <small>{{ t('panel.packages.withMediaHint') }}</small>
            </span>
          </label>
          <label class="packages__check">
            <AppSwitch v-model="choice.personalData" :disabled="exporting" />
            <span>
              {{ t('panel.packages.withPersonalData') }}
              <small>{{ t('panel.packages.withPersonalDataHint') }}</small>
            </span>
          </label>
        </template>
        <template v-if="choice.type === 'complete'">
          <label class="packages__check">
            <AppSwitch v-model="choice.users" :disabled="exporting || !encryption" />
            <span>
              {{ t('panel.packages.withPeople') }}
              <small>{{ t('panel.packages.withPeopleHint') }}</small>
            </span>
          </label>
          <label class="packages__check">
            <AppSwitch v-model="choice.secrets" :disabled="exporting || !encryption" />
            <span>
              {{ t('panel.packages.withSecrets') }}
              <small>{{ t('panel.packages.withSecretsHint') }}</small>
            </span>
          </label>
          <label class="packages__check">
            <AppSwitch v-model="choice.release" :disabled="exporting" />
            <span>
              {{ t('panel.packages.withRelease') }}
              <small>{{ t('panel.packages.withReleaseHint') }}</small>
            </span>
          </label>
          <p v-if="!encryption" class="packages__hint">{{ t('panel.packages.noEncryption') }}</p>
          <template v-if="protecting && encryption">
            <FormField
              id="packages-password"
              v-slot="{ describedBy }"
              :label="t('panel.packages.password')"
              :hint="t('panel.packages.passwordHint')"
            >
              <input
                id="packages-password"
                v-model="choice.password"
                type="password"
                autocomplete="new-password"
                :aria-describedby="describedBy"
              />
            </FormField>
            <FormField
              id="packages-repeat"
              v-slot="{ describedBy }"
              :label="t('panel.packages.repeat')"
              :error="passwordError || undefined"
            >
              <input
                id="packages-repeat"
                v-model="choice.repeat"
                type="password"
                autocomplete="new-password"
                :aria-describedby="describedBy"
                :aria-invalid="passwordError !== ''"
              />
            </FormField>
          </template>
        </template>
        <p v-if="freeBytes !== null" class="packages__hint">
          {{ t('panel.packages.freeSpace', { size: formatBytes(freeBytes, locale) }) }}
        </p>
        <div>
          <AppButton
            type="submit"
            :busy="starting"
            :disabled="
              exporting || (protecting && (!encryption || passwordProblem(choice) !== null))
            "
          >
            {{ t('panel.packages.submit') }}
          </AppButton>
        </div>
      </form>

      <section
        v-if="exportJob"
        class="packages__panel"
        :aria-label="t('panel.packages.exportProgress')"
      >
        <p class="packages__job-label" role="status" aria-live="polite">
          {{ stageText(exportJob) }}
        </p>
        <progress
          class="packages__bar"
          :value="progressPercent(exportJob) ?? undefined"
          max="100"
          :aria-label="t('panel.packages.exportProgress')"
        />
        <p class="packages__hint">
          {{ t(exportRunning ? 'panel.packages.keepOpen' : 'panel.packages.paused') }}
        </p>
        <div class="packages__actions">
          <AppButton v-if="!exportRunning" variant="secondary" @click="retry('export')">
            {{ t(exportJob.error ? 'panel.packages.retry' : 'panel.packages.resume') }}
          </AppButton>
          <AppButton variant="secondary" @click="cancel('export')">
            {{ t('panel.packages.cancel') }}
          </AppButton>
        </div>
      </section>
      <p v-if="exportMessage" class="packages__error" role="alert">{{ exportMessage }}</p>

      <section class="packages__panel" :aria-labelledby="'packages-import-title'">
        <h2 id="packages-import-title" class="packages__subtitle">
          {{ t('panel.packages.import') }}
        </h2>
        <p class="packages__hint">{{ t('panel.packages.importIntro') }}</p>

        <form v-if="!importJob" class="packages__upload" novalidate @submit.prevent="upload">
          <FormField id="packages-archive" :label="t('panel.packages.uploadArchive')">
            <FileInput
              id="packages-archive"
              v-model="archive"
              accept=".zip,application/zip"
              :disabled="uploading"
            />
          </FormField>
          <p v-if="uploaded !== null && archive" class="packages__hint" role="status">
            {{
              t('panel.packages.uploading', {
                received: formatBytes(uploaded, locale),
                size: formatBytes(archive.size, locale),
              })
            }}
          </p>
          <div>
            <AppButton type="submit" variant="secondary" :busy="uploading" :disabled="!archive">
              {{ t('panel.packages.uploadSubmit') }}
            </AppButton>
          </div>
        </form>

        <template v-else-if="isRunning(importJob)">
          <p class="packages__job-label" role="status" aria-live="polite">
            {{ stageText(importJob) }}
          </p>
          <progress
            class="packages__bar"
            :value="progressPercent(importJob) ?? undefined"
            max="100"
            :aria-label="t('panel.packages.importProgress')"
          />
          <p class="packages__hint">
            {{ t(importRunning ? 'panel.packages.keepOpen' : 'panel.packages.paused') }}
          </p>
          <div class="packages__actions">
            <AppButton v-if="!importRunning" variant="secondary" @click="retry('import')">
              {{ t(importJob.error ? 'panel.packages.retry' : 'panel.packages.resume') }}
            </AppButton>
            <AppButton variant="secondary" @click="cancel('import')">
              {{ t('panel.packages.cancel') }}
            </AppButton>
          </div>
        </template>

        <form
          v-else-if="preview"
          class="packages__preview"
          novalidate
          @submit.prevent="confirmImport"
        >
          <p class="packages__origin">
            {{
              t(
                importedOrigin === null
                  ? 'panel.packages.preview.originUnnamed'
                  : 'panel.packages.preview.origin',
                {
                  name: importedOrigin ?? '',
                  environment: importJob.report.package?.origin.environment ?? '',
                  version: importJob.report.package?.croonVersion ?? '',
                },
              )
            }}
            <small class="packages__file">{{ importedFile }}</small>
          </p>

          <fieldset class="packages__parts">
            <legend>{{ t('panel.packages.preview.parts') }}</legend>

            <div v-if="preview.project" class="packages__part">
              <label class="packages__check">
                <input
                  type="checkbox"
                  :checked="parts.includes('project')"
                  :disabled="preview.project.pending"
                  @change="togglePart('project', ($event.target as HTMLInputElement).checked)"
                />
                <span>{{ t('panel.packages.parts.project') }}</span>
              </label>
              <PackageStructure :project="preview.project" />
              <AppNotice v-if="preview.project.pending" tone="warning">
                {{ t('panel.packages.reasons.changes_pending') }}
              </AppNotice>
              <AppNotice v-else-if="!preview.project.valid" tone="warning">
                {{ t('panel.packages.preview.filesInvalid') }}
              </AppNotice>
              <p v-if="preview.project.settingsUnavailable" class="packages__hint">
                {{ reason(preview.project.settingsUnavailable) }}
              </p>
            </div>

            <div v-if="preview.content" class="packages__part">
              <label class="packages__check">
                <input
                  type="checkbox"
                  :checked="parts.includes('content')"
                  :disabled="mismatch.length > 0"
                  @change="togglePart('content', ($event.target as HTMLInputElement).checked)"
                />
                <span>{{ t('panel.packages.parts.content') }}</span>
              </label>
              <table class="packages__table packages__table--compact">
                <thead>
                  <tr>
                    <th scope="col">{{ t('panel.packages.preview.model') }}</th>
                    <th scope="col">{{ t('panel.packages.preview.new') }}</th>
                    <th scope="col">{{ t('panel.packages.preview.updated') }}</th>
                    <th scope="col">{{ t('panel.packages.preview.unchanged') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="model in preview.content.models" :key="model.id">
                    <td>{{ model.label ?? model.apiKey }}</td>
                    <td>{{ model.new }}</td>
                    <td>{{ model.updated }}</td>
                    <td>{{ model.unchanged }}</td>
                  </tr>
                  <tr>
                    <td>{{ t('panel.packages.preview.assets') }}</td>
                    <td>{{ preview.content.assets.new }}</td>
                    <td>{{ preview.content.assets.updated }}</td>
                    <td>{{ preview.content.assets.unchanged }}</td>
                  </tr>
                </tbody>
              </table>
              <p
                v-for="model in preview.content.models.filter((entry) => entry.replacesSingleton)"
                :key="`singleton-${model.id}`"
                class="packages__hint"
              >
                {{ t('panel.packages.preview.singleton', { model: model.label ?? model.apiKey }) }}
              </p>
              <p v-if="preview.content.excluded.length > 0" class="packages__hint">
                {{
                  t('panel.packages.preview.excluded', {
                    models: preview.content.excluded.map((model) => model.apiKey).join(', '),
                  })
                }}
              </p>
              <p v-if="preview.content.assets.missingFiles > 0" class="packages__hint">
                {{ t('panel.packages.preview.missingFiles', preview.content.assets.missingFiles) }}
              </p>
              <AppNotice v-if="mismatch.length > 0" tone="warning">
                {{
                  t('panel.packages.preview.mismatch', {
                    models: mismatch.map((model) => model.label ?? model.apiKey).join(', '),
                  })
                }}
              </AppNotice>
            </div>

            <div v-if="preview.people" class="packages__part">
              <label class="packages__check">
                <input
                  type="checkbox"
                  :checked="parts.includes('people')"
                  @change="togglePart('people', ($event.target as HTMLInputElement).checked)"
                />
                <span>{{ t('panel.packages.parts.people') }}</span>
              </label>
              <p class="packages__hint">
                {{
                  t('panel.packages.preview.people', {
                    users: preview.people.users,
                    roles: preview.people.roles,
                  })
                }}
              </p>
            </div>

            <div v-if="preview.secrets" class="packages__part">
              <label class="packages__check">
                <input
                  type="checkbox"
                  :checked="parts.includes('secrets')"
                  @change="togglePart('secrets', ($event.target as HTMLInputElement).checked)"
                />
                <span>{{ t('panel.packages.parts.secrets') }}</span>
              </label>
              <p class="packages__hint">
                {{
                  t('panel.packages.preview.secrets', {
                    webhooks: preview.secrets.webhooks,
                    tokens: preview.secrets.tokens,
                  })
                }}
              </p>
            </div>
          </fieldset>

          <template v-if="takesImported">
            <AppNotice tone="warning">
              {{
                t('panel.packages.preview.importedBefore', {
                  date: dates.dateTime(
                    preview.imports[preview.imports.length - 1]?.importedAt ?? '',
                  ),
                })
              }}
            </AppNotice>
            <label class="packages__check">
              <AppSwitch v-model="reimport" />
              <span>{{ t('panel.packages.preview.reimport') }}</span>
            </label>
          </template>

          <FormField
            v-if="asksPassword"
            id="packages-import-password"
            v-slot="{ describedBy }"
            :label="t('panel.packages.password')"
            :hint="t('panel.packages.importPasswordHint')"
          >
            <input
              id="packages-import-password"
              v-model="password"
              type="password"
              autocomplete="off"
              :aria-describedby="describedBy"
            />
          </FormField>

          <FormField
            v-if="asksConfirmation"
            id="packages-confirmation"
            v-slot="{ describedBy }"
            :label="t('panel.packages.confirmation', { name: preview.confirmation ?? '' })"
            :hint="t('panel.packages.confirmationHint')"
          >
            <input
              id="packages-confirmation"
              v-model="confirmation"
              autocomplete="off"
              spellcheck="false"
              :aria-describedby="describedBy"
            />
          </FormField>

          <div class="packages__actions">
            <AppButton type="submit" :busy="confirming" :disabled="!canImport">
              {{ t('panel.packages.importSubmit') }}
            </AppButton>
            <AppButton variant="secondary" @click="cancel('import')">
              {{ t('panel.packages.cancel') }}
            </AppButton>
          </div>
        </form>

        <template v-else>
          <div v-if="importJob.state === 'done'" class="packages__outcome">
            <div class="packages__outcome-head" role="status">
              <span class="packages__outcome-badge">
                <AppIcon :icon="CircleCheck" :size="20" />
              </span>
              <div>
                <p class="packages__outcome-title">{{ t('panel.packages.importedMessage') }}</p>
                <p class="packages__hint">
                  {{ t('panel.packages.results.from', { file: importedFile }) }}
                </p>
              </div>
            </div>
            <ul class="packages__outcome-rows">
              <li
                v-for="row in resultRows(importJob.report.result ?? {})"
                :key="row.part"
                class="packages__outcome-row"
              >
                <AppIcon class="packages__outcome-icon" :icon="resultIcons[row.part]" :size="16" />
                <span class="packages__outcome-part">{{
                  t(`panel.packages.results.${row.part}.title`)
                }}</span>
                <span class="packages__outcome-figures">
                  <span
                    v-for="figure in row.figures"
                    :key="figure.key"
                    class="packages__outcome-figure"
                    :class="{ 'packages__outcome-figure--none': figure.count === 0 }"
                  >
                    <template v-if="figure.count === null">{{
                      t(`panel.packages.results.${row.part}.${figure.key}`)
                    }}</template>
                    <template v-else>
                      <strong>{{ n(figure.count) }}</strong>
                      {{ t(`panel.packages.results.${row.part}.${figure.key}`, figure.count) }}
                    </template>
                  </span>
                </span>
                <SchemaFileList
                  v-if="row.part === 'project' && importedFiles"
                  class="packages__outcome-files"
                  :files="importedFiles"
                />
              </li>
            </ul>
            <AppNotice v-if="importLeavesChanges" tone="accent" :icon="Layers">
              {{ t('panel.packages.results.pending') }}
              <template v-if="importJob.report.result?.project?.settingsSkipped">
                {{ t('panel.packages.results.settingsSkipped') }}
              </template>
              <template #actions>
                <RouterLink :to="{ name: 'schema-changes' }">{{
                  t('panel.packages.results.changesLink')
                }}</RouterLink>
              </template>
            </AppNotice>
            <p v-else-if="importJob.report.result?.project?.settingsSkipped" class="packages__hint">
              {{ t('panel.packages.results.settingsSkipped') }}
            </p>
          </div>
          <template v-else-if="importJob.state === 'failed'">
            <p class="packages__error" role="alert">{{ reason(importJob.error ?? '') }}</p>
            <ul v-if="importJob.report.problems?.length" class="packages__results">
              <li v-for="problem in importJob.report.problems" :key="problem.path">
                <code>{{ problem.path }}</code> ·
                {{ t(`panel.packages.problems.${problem.problem}`) }}
              </li>
            </ul>
          </template>
          <div>
            <AppButton variant="secondary" @click="closeImport">{{
              t('panel.packages.done')
            }}</AppButton>
          </div>
        </template>

        <p v-if="importMessage" class="packages__error" role="alert">{{ importMessage }}</p>
      </section>

      <p v-if="loadState === 'failed'" class="packages__error" role="alert">
        {{ t('panel.errors.unexpected') }}
      </p>
      <EmptyState
        v-else-if="loadState === 'ready' && packages.length === 0"
        :icon="PackageIcon"
        :title="t('panel.packages.empty')"
      />
      <div v-else-if="packages.length > 0 || showSkeleton" class="packages__table-wrapper">
        <table class="packages__table">
          <thead>
            <tr>
              <th scope="col">{{ t('panel.packages.date') }}</th>
              <th scope="col">{{ t('panel.packages.type') }}</th>
              <th scope="col">{{ t('panel.packages.origin') }}</th>
              <th scope="col">{{ t('panel.packages.size') }}</th>
              <th scope="col">{{ t('panel.packages.contents') }}</th>
              <th scope="col">
                <span class="visually-hidden">{{ t('panel.packages.actions') }}</span>
              </th>
            </tr>
          </thead>
          <tbody v-if="loadState === 'loading'">
            <tr v-for="row in 2" :key="row">
              <td><AppSkeleton width="8rem" /></td>
              <td><AppSkeleton width="5rem" /></td>
              <td><AppSkeleton width="8rem" /></td>
              <td><AppSkeleton width="4rem" /></td>
              <td><AppSkeleton width="12rem" /></td>
              <td><AppSkeleton width="10rem" /></td>
            </tr>
          </tbody>
          <tbody v-else>
            <tr v-for="item in packages" :key="item.file">
              <td class="packages__date">{{ dates.dateTime(item.addedAt) }}</td>
              <td>{{ typeLabel(item.type) }}</td>
              <td>
                {{
                  t(
                    item.source === 'export'
                      ? 'panel.packages.madeHere'
                      : originName(item.origin) === null
                        ? 'panel.packages.uploadedFromUnnamed'
                        : 'panel.packages.uploadedFrom',
                    {
                      name: item.origin.name,
                      environment: item.origin.environment,
                    },
                  )
                }}
              </td>
              <td>{{ formatBytes(item.bytes, locale) }}</td>
              <td>{{ contents(item) }}</td>
              <td>
                <div class="packages__row-actions">
                  <a
                    class="packages__download"
                    :href="downloadUrl(item.file)"
                    :download="item.file"
                    :aria-label="
                      t('panel.packages.downloadLabel', { date: dates.dateTime(item.addedAt) })
                    "
                    :aria-haspopup="carriesCroon(item) ? 'dialog' : undefined"
                    @click="download($event, item)"
                  >
                    {{ t('panel.packages.download') }}
                  </a>
                  <AppButton
                    variant="secondary"
                    :disabled="importJob !== null"
                    @click="inspect(item)"
                  >
                    {{ t('panel.packages.importAction') }}
                  </AppButton>
                  <AppButton variant="secondary" @click="confirmingDelete = item">
                    {{ t('panel.packages.delete') }}
                  </AppButton>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <p v-if="packages.length > 0" class="packages__hint">
        {{ t('panel.packages.keep', { count: keep }) }}
      </p>
      <AppNotice>{{ t('panel.packages.sensitive') }}</AppNotice>
    </div>

    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="
        t('panel.packages.deleteTitle', {
          date: confirmingDelete ? dates.dateTime(confirmingDelete.addedAt) : '',
        })
      "
      :action="t('panel.packages.deleteAction')"
      :busy="deleting"
      @confirm="remove"
    >
      <p>{{ t('panel.packages.deleteText') }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>

    <InstallPackageDialog
      v-if="installing && installer !== null"
      v-model:open="installOpen"
      :item="installing"
      :installer="installer"
    />
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.packages {
  &__body {
    display: grid;
    gap: var(--space-l);
    padding: 0 0 var(--space-xl);
  }

  // As wide as the column, like the table under it; its controls keep the
  // measure of a settings form.
  &__panel {
    display: grid;
    grid-template-columns: minmax(0, var(--form-width));
    gap: var(--space-s);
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

    small {
      display: block;
      font-size: var(--text-hint);
      color: var(--color-muted);
    }
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__origin {
    margin: 0;
    font-size: var(--text-s);
  }

  &__file {
    display: block;
    overflow-wrap: anywhere;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__upload,
  &__preview {
    display: grid;
    gap: var(--space-s);
  }

  &__parts {
    display: grid;
    gap: var(--space-s);
    padding: 0;
    margin: 0;
    border: 0;

    legend {
      padding: 0;
      margin-bottom: var(--space-xs);
      font-weight: 600;
    }
  }

  &__part {
    display: grid;
    gap: var(--space-s);
    padding: var(--space-m);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
  }

  &__part > &__check {
    font-weight: 600;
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

  &__actions,
  &__row-actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }

  &__row-actions {
    justify-content: flex-end;
  }

  &__outcome {
    display: flex;
    flex-direction: column;
    gap: var(--space-m);
  }

  &__outcome-head {
    display: flex;
    gap: var(--space-s);
    align-items: center;
  }

  &__outcome-badge {
    display: grid;
    flex: none;
    place-items: center;
    width: 2.5rem;
    height: 2.5rem;
    color: var(--color-success);
    background: var(--color-success-soft);
    border-radius: 50%;
  }

  &__outcome-title {
    margin: 0;
    font-size: var(--text-l);
    font-weight: 600;
  }

  &__outcome-rows {
    padding: 0;
    margin: 0;
    list-style: none;
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
  }

  &__outcome-row {
    display: grid;
    grid-template-columns: auto 9rem 1fr;
    gap: var(--space-s);
    align-items: center;
    padding: var(--space-s) var(--space-m);
    font-size: var(--text-s);

    & + & {
      border-top: 1px solid var(--color-border);
    }

    @media (width < 40rem) {
      grid-template-columns: auto 1fr;

      .packages__outcome-figures {
        grid-column: 2;
      }
    }
  }

  &__outcome-files {
    grid-column: 2 / -1;
  }

  &__outcome-icon {
    color: var(--color-muted);
  }

  &__outcome-part {
    font-weight: 500;
  }

  &__outcome-figures {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }

  &__outcome-figure {
    padding: 0.125rem var(--space-xs);
    background: var(--color-surface);
    border-radius: var(--radius-s);

    &--none {
      color: var(--color-muted);
    }
  }

  &__results {
    padding-left: 1.25rem;
    margin: 0;
    font-size: var(--text-s);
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

    &--compact {
      font-size: var(--text-s);
    }
  }

  &__table &__date {
    font-weight: 500;
    color: var(--color-text);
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
}
</style>
