import { ref } from 'vue'
import { ApiError, serverStopped } from '../shared/api'
import { i18n } from '../shared/i18n'

/** The error keys a form shows next to a field: a list, or a test for dynamic keys. */
export type PlacedKeys = readonly string[] | ((key: string) => boolean)

/**
 * Errors of a form backed by the admin API: field errors by key (`apiKey`,
 * `settings.options`, `title.ca`) and one message for the form as a whole.
 * A field error the form shows next to its field needs no message; one it
 * cannot place (see `placed`) is still announced, so a refused save is never
 * silent.
 */
export function useFormErrors(placed: PlacedKeys = []) {
  const { t, te } = i18n.global
  const errors = ref<Record<string, string>>({})
  const message = ref('')

  function isPlaced(key: string): boolean {
    return typeof placed === 'function' ? placed(key) : placed.includes(key)
  }

  /** The message for field errors: none when every one sits next to its field. */
  function announce(found: Record<string, string>): string {
    return Object.keys(found).every(isPlaced) ? '' : t('panel.errors.checkFields')
  }

  function clear(): void {
    errors.value = {}
    message.value = ''
  }

  function capture(error: unknown): void {
    clear()

    if (error instanceof ApiError && Object.keys(error.errors).length > 0) {
      errors.value = error.errors
      message.value = announce(error.errors)
    } else if (error instanceof ApiError && error.status === 429) {
      message.value = t('panel.errors.throttled')
    } else if (error instanceof ApiError && error.reason && te(`panel.reasons.${error.reason}`)) {
      message.value = t(`panel.reasons.${error.reason}`)
    } else if (serverStopped(error)) {
      message.value = t('panel.errors.serverStopped')
    } else {
      message.value = t('panel.errors.unexpected')
    }
  }

  /** Shows errors found before asking the server, by key and code. */
  function report(found: Record<string, string>): void {
    errors.value = found
    message.value = announce(found)
  }

  /**
   * Translated error of a field, or undefined. `own` words some codes for
   * this field, such as `taken` for an email rather than a name.
   */
  function fieldError(
    key: string,
    own: Readonly<Partial<Record<string, string>>> = {},
  ): string | undefined {
    const code = errors.value[key]

    if (code === undefined) return undefined

    return (
      own[code] ??
      (te(`panel.errors.${code}`) ? t(`panel.errors.${code}`) : t('panel.errors.invalid'))
    )
  }

  return { errors, message, clear, capture, report, fieldError }
}
