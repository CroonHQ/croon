<script setup lang="ts">
import { Check, ChevronDown } from '@lucide/vue'
import {
  ComboboxAnchor,
  ComboboxContent,
  ComboboxEmpty,
  ComboboxInput,
  ComboboxItem,
  ComboboxItemIndicator,
  ComboboxPortal,
  ComboboxRoot,
  ComboboxTrigger,
  ComboboxViewport,
} from 'reka-ui'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import {
  matchesTimeZone,
  supportedTimeZones,
  timeZoneOption,
  timeZoneOptions,
} from '../../shared/timeZones'
import { isTimeZone } from '../preferences/usePreferences'

/**
 * A searchable list of time zones, each named with its offset from UTC
 * today ("(UTC+01:00) Madrid — Europe/Madrid"), west to east. Typing finds
 * a city, region, IANA name, or offset ("+1", "UTC+01:00"); arrow keys,
 * Enter, and Escape work as in any combobox (Reka UI).
 */
defineProps<{
  id: string
  describedBy?: string
  invalid?: boolean
}>()

const model = defineModel<string>({ required: true })

const { t } = useI18n()
const open = ref(false)
/** What the person typed since the list opened; empty shows every zone. */
const query = ref('')
const now = new Date()
const options = timeZoneOptions(supportedTimeZones(), now)
const filtered = computed(() => options.filter((option) => matchesTimeZone(option, query.value)))

/** The chosen zone's label, also for a zone the list leaves out, such as a browser's alias. */
function label(zone: string): string {
  if (!zone) return ''

  return (
    options.find((option) => option.id === zone)?.label ??
    (isTimeZone(zone) ? timeZoneOption(zone, now).label : zone)
  )
}

function search(event: Event): void {
  query.value = (event.target as HTMLInputElement).value
}

/** Selects the chosen zone's label, so typing starts a new search. */
function selectText(event: FocusEvent): void {
  const input = event.target as HTMLInputElement
  input.select()
}

watch(open, (value) => {
  if (!value) query.value = ''
})
</script>

<template>
  <ComboboxRoot
    v-model="model"
    v-model:open="open"
    class="time-zone-picker"
    ignore-filter
    open-on-click
  >
    <ComboboxAnchor class="time-zone-picker__anchor">
      <ComboboxInput
        :id="id"
        class="time-zone-picker__input"
        :display-value="label"
        :aria-describedby="describedBy"
        :aria-invalid="invalid || undefined"
        autocomplete="off"
        spellcheck="false"
        @input="search"
        @focus="selectText"
      />
      <ComboboxTrigger
        class="time-zone-picker__trigger"
        :aria-label="t('panel.preferences.timeZoneList')"
        tabindex="-1"
      >
        <AppIcon :icon="ChevronDown" />
      </ComboboxTrigger>
    </ComboboxAnchor>
    <ComboboxPortal>
      <ComboboxContent class="time-zone-picker__content" position="popper" :side-offset="4">
        <ComboboxViewport class="time-zone-picker__viewport">
          <ComboboxEmpty class="time-zone-picker__empty">
            {{ t('panel.preferences.timeZoneNone') }}
          </ComboboxEmpty>
          <ComboboxItem
            v-for="option in filtered"
            :key="option.id"
            class="time-zone-picker__item"
            :value="option.id"
            :text-value="option.label"
            :aria-label="option.label"
          >
            <span class="time-zone-picker__offset">{{ `(UTC${option.offset})` }}</span>
            <span class="time-zone-picker__name">{{ option.name }}</span>
            <span v-if="option.name !== option.id" class="time-zone-picker__id">{{
              option.id
            }}</span>
            <ComboboxItemIndicator class="time-zone-picker__check">
              <AppIcon :icon="Check" :size="14" />
            </ComboboxItemIndicator>
          </ComboboxItem>
        </ComboboxViewport>
      </ComboboxContent>
    </ComboboxPortal>
  </ComboboxRoot>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.time-zone-picker {
  &__anchor {
    position: relative;
  }

  &__input {
    @include text-control;

    padding-right: var(--control-height);
    text-overflow: ellipsis;
  }

  &__trigger {
    position: absolute;
    inset: 0 0 0 auto;
    display: grid;
    place-items: center;
    width: var(--control-height);
    padding: 0;
    color: var(--color-faint);
    background: none;
    border: 0;
    cursor: pointer;
  }
}
</style>

<!-- Not scoped: the list renders in a portal at the end of <body>. -->
<style lang="scss">
.time-zone-picker {
  &__content {
    z-index: 60;
    width: var(--reka-combobox-trigger-width);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);
    box-shadow: var(--shadow-overlay);
  }

  &__viewport {
    max-height: min(20rem, var(--reka-combobox-content-available-height));
    padding: var(--space-2xs);
  }

  &__empty {
    margin: 0;
    padding: var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__item {
    display: flex;
    gap: var(--space-xs);
    align-items: baseline;
    min-height: var(--control-height);
    padding: 0.4375rem var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-text);
    border-radius: var(--radius-s);
    outline: none;
    cursor: pointer;
    user-select: none;

    &[data-highlighted] {
      background: var(--color-hover);
    }

    &[data-state='checked'] {
      font-weight: 500;
    }
  }

  &__offset {
    flex: none;
    font-family: var(--font-mono);
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__name {
    flex: none;
  }

  &__id {
    min-width: 0;
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__check {
    align-self: center;
    margin-left: auto;
    color: var(--color-accent);
  }
}
</style>
