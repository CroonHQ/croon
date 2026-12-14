<script setup lang="ts" generic="T extends string">
import { rovingIndex } from '../rovingFocus'
import AppTooltip from './AppTooltip.vue'

/**
 * Underlined tabs that switch what one panel shows, such as the language of
 * a form, in the larger size of `styles/_tabs.scss`. Unlike `AppTabs`, every
 * tab controls the same panel (`controls`), which takes `role="tabpanel"`
 * and is labelled by the active tab, whose ID is `idPrefix-value`. Arrow
 * keys, Home, and End move between the tabs and select them. The `tab` slot
 * replaces the text of each tab. The row's hairline is drawn by its parent,
 * which may hold more than the tabs. It sticks to the top of its scroll
 * container.
 */
const props = defineProps<{
  tabs: { value: T; label: string; title?: string }[]
  /** Names the tab list for screen readers. */
  label: string
  /** ID of the panel the tabs control. */
  controls: string
  /** Prefix of the tabs' IDs. */
  idPrefix: string
}>()

defineSlots<{
  tab?: (props: { tab: { value: T; label: string; title?: string } }) => unknown
}>()

const active = defineModel<T>({ required: true })

function tabId(value: string): string {
  return `${props.idPrefix}-${value}`
}

function onKeydown(event: KeyboardEvent): void {
  const current = props.tabs.findIndex((tab) => tab.value === active.value)
  const next = rovingIndex(event.key, current, props.tabs.length, 'horizontal')
  const tab = next === undefined ? undefined : props.tabs[next]

  if (!tab) return

  event.preventDefault()
  active.value = tab.value
  document.getElementById(tabId(tab.value))?.focus()
}
</script>

<template>
  <div class="panel-tabs" role="tablist" :aria-label="label" @keydown="onKeydown">
    <template v-for="tab in tabs" :key="tab.value">
      <AppTooltip v-if="tab.title" v-slot="{ id }" :text="tab.title">
        <button
          :id="tabId(tab.value)"
          type="button"
          role="tab"
          class="panel-tabs__tab"
          :aria-selected="tab.value === active"
          :aria-controls="controls"
          :aria-describedby="id"
          :tabindex="tab.value === active ? 0 : -1"
          @click="active = tab.value"
        >
          <slot name="tab" :tab="tab">{{ tab.label }}</slot>
        </button>
      </AppTooltip>
      <button
        v-else
        :id="tabId(tab.value)"
        type="button"
        role="tab"
        class="panel-tabs__tab"
        :aria-selected="tab.value === active"
        :aria-controls="controls"
        :tabindex="tab.value === active ? 0 : -1"
        @click="active = tab.value"
      >
        <slot name="tab" :tab="tab">{{ tab.label }}</slot>
      </button>
    </template>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.panel-tabs {
  @include tabs.tab-list($border: false);

  &__tab {
    @include tabs.tab(m);
  }
}
</style>
