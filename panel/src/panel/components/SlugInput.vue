<script setup lang="ts">
import { RefreshCw } from '@lucide/vue'
import { computed, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { SLUG_MAXIMUM_LENGTH, slugify, type SlugSource } from '../editors/slugify'

/**
 * The input of a slug. With a source field, it follows the source as the
 * editor types there, until the slug is changed by hand (it no longer
 * matches the source) or the record is published, since a published
 * address should change only on purpose; "Make again" makes it from the
 * source at any time. A `prefix` (the field's presentation, such as
 * `products/`) shows before the input and is never part of the value.
 */
const props = defineProps<{
  id: string
  source?: SlugSource
  prefix?: string
  placeholder?: string
  describedBy?: string
  invalid?: boolean
  maxlength?: number
}>()

const model = defineModel<unknown>({ required: true })
const { t } = useI18n()

const slug = computed(() => (typeof model.value === 'string' ? model.value : ''))

watch(
  () => props.source,
  (next, previous) => {
    if (
      !next?.follows ||
      !previous ||
      next.locale !== previous.locale ||
      next.value === previous.value
    )
      return

    if (slug.value === '' || slug.value === slugify(previous.value ?? '')) regenerate()
  },
)

function regenerate(): void {
  model.value = slugify(props.source?.value ?? '') || null
}

function setText(event: Event): void {
  const value = (event.target as HTMLInputElement).value
  model.value = value === '' ? null : value
}
</script>

<template>
  <div class="slug-input">
    <span class="slug-input__control" :class="{ 'slug-input__control--prefixed': prefix }">
      <span v-if="prefix" :id="`${id}-prefix`" class="slug-input__prefix">{{ prefix }}</span>
      <input
        :id="id"
        class="slug-input__value"
        :value="slug"
        :placeholder="placeholder"
        :aria-describedby="
          [prefix ? `${id}-prefix` : '', describedBy ?? ''].join(' ').trim() || undefined
        "
        :aria-invalid="invalid"
        :maxlength="maxlength ?? SLUG_MAXIMUM_LENGTH"
        autocomplete="off"
        autocapitalize="off"
        spellcheck="false"
        @input="setText"
      />
    </span>
    <AppTooltip v-if="source" :text="t('panel.slug.regenerate', { source: source.label })">
      <AppButton
        class="slug-input__regenerate"
        variant="secondary"
        size="icon"
        :aria-label="t('panel.slug.regenerate', { source: source.label })"
        :disabled="!source.value"
        @click="regenerate"
      >
        <AppIcon :icon="RefreshCw" />
      </AppButton>
    </AppTooltip>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.slug-input {
  display: flex;
  gap: var(--space-xs);

  &__control {
    display: flex;
    flex: 1;
    min-width: 0;
  }

  &__value {
    @include text-control;
  }

  // A fixed part of the address before the slug, joined to the input.
  &__prefix {
    display: flex;
    flex: none;
    align-items: center;
    max-width: 40%;
    padding: 0 var(--space-s);
    overflow: hidden;
    font-size: var(--text-s);
    color: var(--color-muted);
    text-overflow: ellipsis;
    white-space: nowrap;
    background: var(--color-surface);
    border: 1px solid var(--color-border-strong);
    border-right: 0;
    border-radius: var(--radius-m) 0 0 var(--radius-m);
  }

  &__control--prefixed &__value {
    min-width: 0;
    border-radius: 0 var(--radius-m) var(--radius-m) 0;
  }

  // As tall as the input beside it.
  & &__regenerate {
    width: var(--control-height);
    height: var(--control-height);
  }
}
</style>
