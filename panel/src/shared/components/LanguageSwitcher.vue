<script setup lang="ts">
import { Languages } from '@lucide/vue'
import { computed } from 'vue'
import { i18n, isLocale, localeName, LOCALES, setLocale } from '../i18n'
import AppIcon from './AppIcon.vue'

/**
 * A small language menu for the screens shown before anyone signs in (the
 * sign-in screen, account links, the installer), which start in the
 * browser's language. Once signed in, the person's preference decides.
 */
defineProps<{
  /** The menu's accessible name, such as "Language", in the language shown. */
  label: string
}>()

const languages = LOCALES.map((code) => ({ code, name: localeName(code) }))
const locale = computed<string>({
  get: () => i18n.global.locale.value,
  set: (value) => {
    if (isLocale(value)) setLocale(value)
  },
})
</script>

<template>
  <label class="language-switcher">
    <AppIcon :icon="Languages" :size="14" />
    <span class="visually-hidden">{{ label }}</span>
    <select v-model="locale" class="language-switcher__select">
      <option
        v-for="language in languages"
        :key="language.code"
        :value="language.code"
        :lang="language.code"
      >
        {{ language.name }}
      </option>
    </select>
  </label>
</template>

<style lang="scss" scoped>
.language-switcher {
  display: inline-flex;
  gap: var(--space-2xs);
  align-items: center;
  padding: 0 var(--space-xs);
  font-size: var(--text-s);
  color: var(--color-muted);
  border-radius: var(--radius-m);

  &:hover {
    color: var(--color-text);
    background: var(--color-hover);
  }

  &:focus-within {
    box-shadow: var(--focus-ring);
  }

  &__select {
    height: var(--control-height-compact);
    padding: 0 var(--space-2xs);
    font: inherit;
    color: inherit;
    background: none;
    border: 0;
    outline: none;
    cursor: pointer;
  }
}
</style>
