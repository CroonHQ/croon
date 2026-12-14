import { inject } from 'vue'
import { useI18n } from 'vue-i18n'
import { installerKey, type Installer } from './useInstaller'

export function useInstallerContext(): Installer {
  const installer = inject(installerKey)

  if (!installer) {
    throw new Error('Installer steps must be rendered inside InstallerApp.')
  }

  return installer
}

/**
 * Translated error message of a field, or undefined when it is valid. A
 * field-specific message wins over the generic one for the same code.
 */
export function useFieldError(installer: Installer): (field: string) => string | undefined {
  const { t, te } = useI18n()

  return (field) => {
    const code = installer.errors.value[field]

    if (code === undefined) return undefined

    const specific = `install.fieldErrors.${field}.${code}`

    return te(specific)
      ? t(specific)
      : t(`install.errors.${code}`, { min: installer.status.value?.passwordMinLength ?? 0 })
  }
}
