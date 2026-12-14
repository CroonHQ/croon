<script setup lang="ts">
import type { Component } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { MENU_ICONS } from './icons'

/**
 * The icon of a menu entry, as radio buttons drawn as tiles: the first one
 * keeps the entry's default (no icon for a folder, its kind's for a link,
 * a model, or the media library, shown in `defaultIcon`), the others are
 * the icons the server accepts (`MENU_ICONS`). The model is an icon's
 * name, or an empty string for the default.
 */
defineProps<{
  /** The radio group's name, unique on the page. */
  name: string
  /** The default tile's text, such as "None" or "Default". */
  defaultLabel: string
  defaultIcon?: Component
}>()

const icon = defineModel<string>({ required: true })
const { t } = useI18n()

/** An icon's name as people read it: `file-text` as "file text". */
function iconName(name: string): string {
  return name.replaceAll('-', ' ')
}
</script>

<template>
  <fieldset class="menu-icon-picker">
    <legend class="menu-icon-picker__legend">{{ t('panel.menu.icon') }}</legend>
    <label class="menu-icon-picker__icon menu-icon-picker__icon--default">
      <input v-model="icon" type="radio" :name="name" value="" />
      <AppIcon v-if="defaultIcon" :icon="defaultIcon" />
      <span>{{ defaultLabel }}</span>
    </label>
    <AppTooltip v-for="(component, key) in MENU_ICONS" :key="key" :text="iconName(key)">
      <label class="menu-icon-picker__icon">
        <input v-model="icon" type="radio" :name="name" :value="key" />
        <AppIcon :icon="component" />
        <span class="visually-hidden">{{ iconName(key) }}</span>
      </label>
    </AppTooltip>
  </fieldset>
</template>

<style lang="scss" scoped>
.menu-icon-picker {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-2xs);
  margin: 0;
  padding: 0;
  border: 0;

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__icon {
    position: relative;
    display: grid;
    place-items: center;
    width: var(--control-height);
    height: var(--control-height);
    color: var(--color-muted);
    border: 1px solid var(--color-border);
    border-radius: var(--radius);
    cursor: pointer;

    // The radio covers the tile, so a click anywhere on it picks the icon.
    input {
      position: absolute;
      inset: 0;
      z-index: 1;
      margin: 0;
      opacity: 0;
      cursor: pointer;
    }

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:has(input:checked) {
      color: var(--color-accent);
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }

    &:has(input:focus-visible) {
      box-shadow: var(--focus-ring);
    }

    &--default {
      display: flex;
      gap: var(--space-2xs);
      width: auto;
      padding: 0 var(--space-s);
      font-size: var(--text-s);
    }
  }
}
</style>
