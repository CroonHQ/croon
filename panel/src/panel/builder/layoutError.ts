import { ApiError } from '../../shared/api'
import { i18n } from '../../shared/i18n'

/**
 * Why the server refused a layout, in words: the first error code it gave,
 * such as `tab_position`, or a general message when there is none to show.
 */
export function layoutError(error: unknown): string {
  const { t, te } = i18n.global
  const code = error instanceof ApiError ? Object.values(error.errors)[0] : undefined

  return code && te(`panel.errors.${code}`)
    ? t(`panel.errors.${code}`)
    : t('panel.toasts.layoutFailed')
}
