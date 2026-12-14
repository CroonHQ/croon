import { computed, readonly, ref, shallowReadonly, shallowRef } from 'vue'
import { ApiError, api } from '../shared/api'
import { restoreSealed, restoreStep } from './restore'
import type { RestoreState } from './types'

/**
 * State and actions of an installation from a package
 * (`/api/install/restore`): it runs the restore batch by batch while the
 * page is open, confirms the verified package with the password the form
 * held (or asks for it again after a reload; empty leaves people and
 * secrets out), and, when the restore failed for good, offers another
 * package or finishing without one. Without the session of the
 * administrator who restores (another browser, cleared cookies), the
 * server answers 401 and the page asks them to sign in again.
 */
export function useRestore() {
  const state = shallowRef<RestoreState | null>(null)
  const needsSignIn = ref(false)
  const askPassword = ref(false)
  const busy = ref(false)
  /** The reason of the last request that failed, such as `package_password`. */
  const failure = ref<string | null>(null)
  const errors = ref<Record<string, string>>({})
  /** The password the form held for the package; null when it is not known (after a reload). */
  let held: string | null = null
  let driving = false

  const step = computed(() =>
    restoreStep(state.value?.job ?? null, state.value?.installed ?? false),
  )

  /** Keeps the password typed in the installation form for the confirmation. */
  function hold(password: string | null): void {
    held = password
  }

  async function request(action: string, body?: object): Promise<boolean> {
    failure.value = null
    errors.value = {}

    try {
      const answer =
        action === 'status'
          ? await api<RestoreState>('/install/restore', { cache: 'no-store' })
          : await api<RestoreState>(`/install/restore/${action}`, {
              method: 'POST',
              body: JSON.stringify(body ?? {}),
            })
      // The packages come only with some answers: keep the last list.
      state.value = { ...answer, packages: answer.packages ?? state.value?.packages }
      needsSignIn.value = false

      return true
    } catch (error) {
      if (error instanceof ApiError && error.status === 401 && action !== 'sign-in') {
        needsSignIn.value = true
      } else if (error instanceof ApiError && Object.keys(error.errors).length > 0) {
        errors.value = error.errors
      } else {
        failure.value =
          error instanceof ApiError
            ? (error.reason ?? (error.status === 401 ? 'sign_in' : 'unexpected'))
            : 'unexpected'
      }

      return false
    }
  }

  /**
   * Runs batches and confirms, as far as the restore goes without a
   * person: it stops at a failure, at a question, or when it is done.
   */
  async function drive(): Promise<void> {
    if (driving) return
    driving = true

    try {
      for (;;) {
        const job = state.value?.job ?? null

        if (step.value === 'run') {
          if (!(await request('run'))) return
        } else if (step.value === 'confirm' && job !== null) {
          const password = restoreSealed(job) ? held : ''

          if (password === null) {
            askPassword.value = true

            return
          }

          held = null

          if (!(await request('confirm', { password }))) {
            askPassword.value = failure.value === 'package_password'

            return
          }

          askPassword.value = false
        } else {
          // Choosing another package needs the list, which batches do not answer with.
          if (step.value === 'choose' && state.value?.packages === undefined) {
            await request('status')
          }

          return
        }
      }
    } finally {
      driving = false
    }
  }

  async function act(action: () => Promise<boolean>): Promise<void> {
    busy.value = true

    try {
      if (await action()) await drive()
    } finally {
      busy.value = false
    }
  }

  /** Reads the restore, then goes on with it. */
  function load(): Promise<void> {
    return act(() => request('status'))
  }

  /** Goes on with the restore after the installation form started it. */
  function begin(answer: RestoreState): Promise<void> {
    state.value = answer

    return act(async () => true)
  }

  function signIn(email: string, password: string): Promise<void> {
    return act(() => request('sign-in', { email, password }))
  }

  /** Runs the batch that could not go on again. */
  function retry(): Promise<void> {
    return act(() => request('run'))
  }

  function confirm(password: string): Promise<void> {
    held = password

    return act(async () => true)
  }

  /** Restores another package, after one failed for good. */
  function start(file: string, password: string): Promise<void> {
    held = password

    return act(() => request('start', { file, password }))
  }

  /** Cancels a restore waiting for its confirmation or stopped by an error. */
  function cancel(): Promise<void> {
    askPassword.value = false

    return act(() => request('cancel'))
  }

  /** Ends the installation without a package. */
  function finish(): Promise<void> {
    return act(() => request('finish'))
  }

  return {
    state: shallowReadonly(state),
    step,
    needsSignIn: readonly(needsSignIn),
    askPassword: readonly(askPassword),
    busy: readonly(busy),
    failure: readonly(failure),
    errors: readonly(errors),
    hold,
    load,
    begin,
    signIn,
    retry,
    confirm,
    cancel,
    start,
    finish,
  }
}

export type Restore = ReturnType<typeof useRestore>
