<script setup lang="ts" generic="T extends string">
defineProps<{
  legend: string
  name: string
  options: { value: T; label: string; help: string }[]
  hint?: string
}>()

const model = defineModel<T>({ required: true })
</script>

<template>
  <fieldset class="choice-list">
    <legend class="choice-list__legend">{{ legend }}</legend>
    <label v-for="option in options" :key="option.value" class="choice-list__option">
      <input
        v-model="model"
        class="choice-list__input"
        type="radio"
        :name="name"
        :value="option.value"
      />
      <span class="choice-list__text">
        <span class="choice-list__label">{{ option.label }}</span>
        <span class="choice-list__help">{{ option.help }}</span>
      </span>
    </label>
    <p v-if="hint" class="choice-list__hint">{{ hint }}</p>
  </fieldset>
</template>

<style lang="scss" scoped>
.choice-list {
  display: grid;
  gap: var(--space-xs);
  margin: 0;
  padding: 0;
  border: 0;

  &__legend {
    margin-bottom: var(--space-xs);
    padding: 0;
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__option {
    display: flex;
    gap: var(--space-s);
    align-items: flex-start;
    padding: var(--space-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
    cursor: pointer;

    &:hover {
      border-color: var(--color-border-strong);
    }

    &:has(:checked) {
      background: var(--color-accent-soft);
      border-color: var(--color-accent);
    }

    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }
  }

  &__input {
    margin: 0.3rem 0 0;
    accent-color: var(--color-accent);
  }

  &__text {
    display: grid;
  }

  &__label {
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__help,
  &__hint {
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__hint {
    margin: 0;
  }
}
</style>
