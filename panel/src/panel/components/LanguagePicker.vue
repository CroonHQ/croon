<script setup lang="ts">
import { ChevronDown, Plus } from '@lucide/vue'
import {
  ComboboxAnchor,
  ComboboxContent,
  ComboboxEmpty,
  ComboboxInput,
  ComboboxItem,
  ComboboxPortal,
  ComboboxRoot,
  ComboboxTrigger,
  ComboboxViewport,
} from 'reka-ui'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import { customLanguageCode, languageOptions, searchLanguages } from '../schema/languageCatalog'

/**
 * A searchable list of languages to add to the project, leaving out those
 * it has: each named in the panel's language and in itself, with its code
 * ("Catalan — Català · ca"). Typing finds either name or the code; a valid
 * code that no language starts with is offered as typed ("Use “tlh”"), last
 * and never highlighted until the arrow keys reach it, so Enter never adds
 * it by accident. Choosing one emits it and empties the search for the next.
 */
const props = defineProps<{
  id: string
  /** Codes already in the project. */
  exclude: string[]
}>()

const emit = defineEmits<{
  pick: [code: string]
}>()

const { t, locale } = useI18n()
const open = ref(false)
/** What the person typed since the list opened; empty shows every language. */
const query = ref('')
const options = computed(() => languageOptions(props.exclude, locale.value))
const filtered = computed(() => searchLanguages(options.value, query.value))
const custom = computed(() => customLanguageCode(query.value, props.exclude, locale.value))

/** Whether the highlight last moved with the arrow keys, rather than by typing. */
let navigated = false
const NAVIGATION_KEYS = new Set(['ArrowDown', 'ArrowUp', 'Home', 'End', 'PageDown', 'PageUp'])

function search(event: Event): void {
  navigated = false
  query.value = (event.target as HTMLInputElement).value
}

/** Listens in the capture phase, before Reka UI moves the highlight. */
function onKeydown(event: KeyboardEvent): void {
  if (NAVIGATION_KEYS.has(event.key)) navigated = true
}

/**
 * Reka UI highlights the first option on every search; when that is the
 * typed code, the highlight is dropped as if the pointer left the list (the
 * root listens for that).
 */
function onHighlight(item: { value: unknown } | undefined): void {
  if (navigated || custom.value === null || item?.value !== custom.value) return

  document
    .getElementById(props.id)
    ?.closest('.language-picker')
    ?.dispatchEvent(new PointerEvent('pointerleave'))
}

function pick(code: unknown): void {
  if (typeof code !== 'string' || code === '') return

  query.value = ''
  emit('pick', code)
}

watch(open, (value) => {
  if (!value) query.value = ''
})
</script>

<template>
  <ComboboxRoot
    v-model:open="open"
    :model-value="''"
    class="language-picker"
    ignore-filter
    open-on-click
    @update:model-value="pick"
    @highlight="onHighlight"
  >
    <ComboboxAnchor class="language-picker__anchor">
      <ComboboxInput
        :id="id"
        class="language-picker__input"
        :display-value="() => ''"
        :placeholder="t('panel.languages.pickPlaceholder')"
        autocomplete="off"
        spellcheck="false"
        @input="search"
        @keydown.capture="onKeydown"
      />
      <ComboboxTrigger
        class="language-picker__trigger"
        :aria-label="t('panel.languages.list')"
        tabindex="-1"
      >
        <AppIcon :icon="ChevronDown" />
      </ComboboxTrigger>
    </ComboboxAnchor>
    <ComboboxPortal>
      <ComboboxContent class="language-picker__content" position="popper" :side-offset="4">
        <ComboboxViewport class="language-picker__viewport">
          <ComboboxEmpty class="language-picker__empty">
            {{ t('panel.languages.none') }}
          </ComboboxEmpty>
          <ComboboxItem
            v-for="option in filtered"
            :key="option.code"
            class="language-picker__item"
            :value="option.code"
            :text-value="option.label"
            :aria-label="option.label"
          >
            <span class="language-picker__name">{{ option.name }}</span>
            <span v-if="option.endonym" class="language-picker__endonym"
              ><bdi>{{ option.endonym }}</bdi></span
            >
            <code class="language-picker__code">{{ option.code }}</code>
          </ComboboxItem>
          <ComboboxItem
            v-if="custom"
            class="language-picker__item"
            :value="custom"
            :text-value="custom"
          >
            <AppIcon class="language-picker__plus" :icon="Plus" :size="14" />
            <span class="language-picker__name">{{
              t('panel.languages.useCode', { code: custom })
            }}</span>
          </ComboboxItem>
        </ComboboxViewport>
      </ComboboxContent>
    </ComboboxPortal>
  </ComboboxRoot>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.language-picker {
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
.language-picker {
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
  }

  &__plus {
    flex: none;
    align-self: center;
    color: var(--color-accent);
  }

  &__name {
    flex: none;
  }

  &__endonym {
    min-width: 0;
    overflow: hidden;
    color: var(--color-muted);
    text-overflow: ellipsis;
    white-space: nowrap;

    // Outside the isolated name, so it stays before a right-to-left one.
    &::before {
      content: '— ';
    }
  }

  &__code {
    flex: none;
    margin-left: auto;
    font-size: var(--text-xs);
    color: var(--color-faint);
  }
}
</style>
