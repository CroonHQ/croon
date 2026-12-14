<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import { areaOf, modelKinds } from '../schema/modelKinds'
import type { ModelKind } from '../schema/types'

/**
 * The kind of a new model, as cards with their icon and what they hold,
 * one for each registered kind the models area creates (collections and
 * singletons; forms are created from their own page): a group of radio
 * buttons, so arrow keys move between them. With `readonly`, only the chosen kind shows, since
 * it never changes.
 */
defineProps<{
  name: string
  /** Id of the element that names the group, such as a field's label. */
  labelledby: string
  /** Id of the hint or error about the kind, such as that it is fixed. */
  describedBy?: string
  readonly?: boolean
}>()

const model = defineModel<ModelKind>({ required: true })

const { t } = useI18n()
const kinds = modelKinds()
const offered = kinds.filter((entry) => areaOf(entry.kind) === 'models')
const chosen = computed(() => kinds.find((entry) => entry.kind === model.value))
</script>

<template>
  <div
    v-if="readonly"
    class="model-kind"
    role="group"
    :aria-labelledby="labelledby"
    :aria-describedby="describedBy"
  >
    <div v-if="chosen" class="model-kind__card model-kind__card--fixed">
      <span class="model-kind__icon"><AppIcon :icon="chosen.icon" /></span>
      <span class="model-kind__text">
        <span class="model-kind__name">{{ t(chosen.label) }}</span>
        <span class="model-kind__hint">{{ t(chosen.hint) }}</span>
      </span>
    </div>
  </div>
  <div
    v-else
    class="model-kind"
    role="radiogroup"
    :aria-labelledby="labelledby"
    :aria-describedby="describedBy"
  >
    <label v-for="entry in offered" :key="entry.kind" class="model-kind__card">
      <input
        v-model="model"
        class="model-kind__input"
        type="radio"
        :name="name"
        :value="entry.kind"
        :aria-labelledby="`${name}-${entry.kind}-name`"
        :aria-describedby="`${name}-${entry.kind}-hint`"
      />
      <span class="model-kind__icon"><AppIcon :icon="entry.icon" /></span>
      <span class="model-kind__text">
        <span :id="`${name}-${entry.kind}-name`" class="model-kind__name">{{
          t(entry.label)
        }}</span>
        <span :id="`${name}-${entry.kind}-hint`" class="model-kind__hint">{{ t(entry.hint) }}</span>
      </span>
    </label>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.model-kind {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr));
  gap: var(--space-xs);

  &__card {
    position: relative;
    display: flex;
    gap: var(--space-s);
    align-items: flex-start;
    padding: var(--space-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-l);
    cursor: pointer;
    transition:
      border-color 0.12s,
      box-shadow 0.12s;

    &:hover {
      border-color: var(--color-faint);
    }

    &:has(:checked) {
      border-color: var(--color-accent);
      box-shadow: inset 0 0 0 1px var(--color-accent);
    }

    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }

    &--fixed {
      background: var(--color-surface);
      border-color: var(--color-border);
      cursor: default;

      &:hover {
        border-color: var(--color-border);
      }
    }
  }

  &__input {
    position: absolute;
    inset: 0;
    margin: 0;
    opacity: 0;
    cursor: pointer;
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.75rem;
    height: 1.75rem;
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: var(--radius);
  }

  &__text {
    min-width: 0;
  }

  &__name {
    display: block;
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__hint {
    @include option-description;
  }
}
</style>
