import { Monitor, Moon, Sun } from '@lucide/vue'
import { computed, ref, watch, type Component, type ComputedRef } from 'vue'
import { useMediaQuery } from '../shared/useMediaQuery'

export type Theme = 'system' | 'light' | 'dark'

export const THEMES: Theme[] = ['system', 'light', 'dark']

/** The icon of each theme, the same in the preferences and the sidebar's quick switch. */
export const THEME_ICONS: Record<Theme, Component> = { system: Monitor, light: Sun, dark: Moon }

const STORAGE_KEY = 'croon.theme'

function cached(): Theme {
  try {
    const value = localStorage.getItem(STORAGE_KEY)
    return THEMES.includes(value as Theme) ? (value as Theme) : 'system'
  } catch {
    return 'system'
  }
}

const theme = ref<Theme>(cached())

watch(
  theme,
  (value) => {
    if (value === 'system') {
      delete document.documentElement.dataset.theme
    } else {
      document.documentElement.dataset.theme = value
    }

    try {
      localStorage.setItem(STORAGE_KEY, value)
    } catch {
      // Private browsing: the next visit starts from the system's theme until preferences load.
    }
  },
  { immediate: true },
)

/**
 * The colour theme the panel shows: the system's, or light or dark. It is a
 * preference of the person, stored on the server (`usePreferences`); this
 * browser keeps a copy only to paint the right theme before it loads.
 */
export function useTheme() {
  return { theme }
}

/** Whether the panel shows the dark theme now: chosen, or followed from the system. */
export function useDarkTheme(): ComputedRef<boolean> {
  const systemDark = useMediaQuery('(prefers-color-scheme: dark)')

  return computed(() => theme.value === 'dark' || (theme.value === 'system' && systemDark.value))
}

/** The theme after `current` in the sidebar's quick switch. */
export function nextTheme(current: Theme): Theme {
  return THEMES[(THEMES.indexOf(current) + 1) % THEMES.length] ?? 'system'
}
