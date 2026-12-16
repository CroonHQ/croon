import {
  computed,
  reactive,
  readonly,
  ref,
  shallowReadonly,
  shallowRef,
  watch,
  type InjectionKey,
} from 'vue'
import { ApiError, api } from '../shared/api'
import { config } from '../shared/config'
import { findExposedPaths } from './exposure'
import { installSteps, nextStep, projectAndPackage, type FormStep } from './installSteps'
import type { InstallForm, InstallPackage, InstallStatus, RestoreJob } from './types'
import { useRestore } from './useRestore'

export type InstallerStep = 'requirements' | 'database' | 'package' | 'account' | 'restore' | 'done'

type LoadState = 'loading' | 'ready' | 'installed' | 'failed'

/**
 * State and actions of the installer: server checks, the form's steps
 * (three when `schema/` already holds the project, otherwise four),
 * and the installation request. Field errors come back from the server keyed
 * by field path (`admin.email`), and the installer returns to the step that
 * holds the first invalid field. Installing from a package goes on with
 * its restore (`useRestore`), which a reload of the page resumes.
 */
export function useInstaller() {
  const loadState = ref<LoadState>('loading')
  const status = shallowRef<InstallStatus | null>(null)
  const exposedPaths = ref<string[] | null>(null)
  const step = ref<InstallerStep>('requirements')
  const errors = ref<Record<string, string>>({})
  const submitting = ref(false)
  const adminUrl = ref('')
  const restore = useRestore()
  /** The packages, once their password showed them; null before. */
  const packages = shallowRef<InstallPackage[] | null>(null)

  const form = reactive<InstallForm>({
    environment: 'production',
    schemaEditing: 'open',
    database: {
      driver: 'sqlite',
      host: 'localhost',
      port: 3306,
      name: '',
      user: '',
      password: '',
      prefix: 'croon_',
    },
    admin: { name: '', email: '', password: '' },
    example: false,
    package: null,
    packagePassword: '',
  })

  watch(
    () => restore.state.value,
    (state) => {
      if (state?.installed) {
        adminUrl.value = state.adminUrl
        step.value = 'done'
      }
    },
  )

  /** The form's steps for this server (`installSteps`). */
  const steps = computed(() => installSteps(status.value))
  /** `schema/` holds a project and a package waits: neither can go on with the other. */
  const conflict = computed(() => projectAndPackage(status.value))

  const requirementsMet = computed(
    () =>
      status.value !== null &&
      status.value.requirements.every(
        (requirement) => requirement.passed || !requirement.required,
      ) &&
      exposedPaths.value?.length === 0,
  )

  async function load(): Promise<void> {
    loadState.value = 'loading'
    exposedPaths.value = null

    try {
      const result = await api<InstallStatus>('/install', { cache: 'no-store' })

      // Defaults apply on the first load only, so checking again keeps choices.
      if (status.value === null) {
        form.database.prefix = result.defaults.prefix
        form.database.driver = result.drivers[0] ?? 'sqlite'
      }

      status.value = result
      loadState.value = 'ready'

      // The page was reloaded, or opened elsewhere, while a package is restored.
      if (result.restoring) {
        step.value = 'restore'
        await restore.load()

        return
      }

      exposedPaths.value = await findExposedPaths(config.baseUrl, result.privatePaths)
    } catch (error) {
      loadState.value = error instanceof ApiError && error.status === 409 ? 'installed' : 'failed'
    }
  }

  /**
   * Lists the packages with the password typed, and chooses the one it
   * opens when it opens only one, as after uploading it beside install.php.
   */
  async function loadPackages(): Promise<void> {
    errors.value = {}

    try {
      const result = await api<{ packages: InstallPackage[] }>('/install/packages', {
        method: 'POST',
        body: JSON.stringify({ password: form.packagePassword }),
      })
      const usable = result.packages.filter((item) => item.refusal === null)
      packages.value = result.packages

      if (!usable.some((item) => item.file === form.package)) {
        form.package = usable.length === 1 ? (usable[0]?.file ?? null) : null
      }

      if (form.package !== null) form.example = false
    } catch (error) {
      packages.value = null
      form.package = null
      errors.value = { packagePassword: passwordError(error) }
    }
  }

  /** Goes to the form's next step, or the previous one. */
  function move(direction: 1 | -1): void {
    if (step.value === 'restore' || step.value === 'done') return

    const target = nextStep(steps.value, step.value as FormStep, direction)

    if (target !== undefined) step.value = target
  }

  async function install(): Promise<void> {
    submitting.value = true
    errors.value = {}

    try {
      const { package: file, packagePassword, ...settings } = form
      const result = await api<{ adminUrl: string; restoring?: boolean; job?: RestoreJob | null }>(
        '/install',
        {
          method: 'POST',
          body: JSON.stringify(file === null ? settings : { ...form }),
        },
      )
      adminUrl.value = result.adminUrl

      if (result.restoring) {
        step.value = 'restore'
        restore.hold(packagePassword)
        await (result.job
          ? restore.begin({ job: result.job, installed: false, adminUrl: result.adminUrl })
          : restore.load())
      } else {
        step.value = 'done'
      }
    } catch (error) {
      if (error instanceof ApiError && error.status === 429) {
        errors.value = { packagePassword: 'throttled' }
        step.value = 'package'
      } else if (error instanceof ApiError && error.reason === 'restore_pending') {
        step.value = 'restore'
        await restore.load()
      } else if (error instanceof ApiError && error.status === 409) {
        loadState.value = 'installed'
      } else {
        errors.value =
          error instanceof ApiError && Object.keys(error.errors).length > 0
            ? error.errors
            : { form: 'unexpected' }
        step.value = stepOf(Object.keys(errors.value)[0] ?? '')

        // A package that came after the page loaded: its step now says what to do.
        if (errors.value.schema === 'project_and_package') await load()
      }
    } finally {
      submitting.value = false
    }
  }

  return {
    loadState: readonly(loadState),
    status: shallowReadonly(status),
    exposedPaths: readonly(exposedPaths),
    step: readonly(step),
    errors: readonly(errors),
    submitting: readonly(submitting),
    adminUrl: readonly(adminUrl),
    restore,
    packages: shallowReadonly(packages),
    requirementsMet,
    steps,
    conflict,
    form,
    load,
    move,
    loadPackages,
    install,
  }
}

export type Installer = ReturnType<typeof useInstaller>

export const installerKey: InjectionKey<Installer> = Symbol('installer')

function passwordError(error: unknown): string {
  if (error instanceof ApiError && error.status === 429) return 'throttled'

  return error instanceof ApiError && error.status === 422
    ? (error.errors.packagePassword ?? 'invalid')
    : 'unexpected'
}

function stepOf(field: string): InstallerStep {
  if (field === 'requirements') return 'requirements'
  if (field === 'example' || field === 'schema' || field.startsWith('package')) return 'package'
  return field.startsWith('database') ? 'database' : 'account'
}
