<script setup lang="ts">
/**
 * An on or off control: a checkbox with the `switch` role, drawn as a switch.
 * Attributes such as `id` and `aria-describedby` go to the checkbox.
 */
defineOptions({ inheritAttrs: false })

const checked = defineModel<boolean>({ required: true })
</script>

<template>
  <input v-model="checked" class="app-switch" type="checkbox" role="switch" v-bind="$attrs" />
</template>

<style lang="scss" scoped>
.app-switch {
  position: relative;
  flex: none;
  width: 1.875rem;
  height: 1.125rem;
  margin: 0;
  background: var(--color-border-strong);
  border-radius: 999px;
  cursor: pointer;
  transition: background-color 0.15s;
  appearance: none;

  &::after {
    position: absolute;
    top: 2px;
    left: 2px;
    width: 0.875rem;
    height: 0.875rem;
    background: #fff;
    border-radius: 50%;
    box-shadow: 0 1px 2px rgb(0 0 0 / 20%);
    transition: transform 0.15s;
    content: '';
  }

  &:checked {
    background: var(--color-accent);

    &::after {
      transform: translateX(0.75rem);
    }
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.55;
  }

  &:focus-visible {
    outline: 2px solid var(--color-accent);
    outline-offset: 2px;
  }
}
</style>
