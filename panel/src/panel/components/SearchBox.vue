<script setup lang="ts">
import { Search } from '@lucide/vue'
import { useAttrs } from 'vue'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * The panel's search field: a native search input with the magnifier
 * inside it, as every list and picker searches. It searches nothing
 * itself: the screen reads `v-model` and decides when to search (such as
 * after a pause in typing). Other attributes and listeners (such as
 * `aria-controls` or `@keydown`) go to the input; `class` and `style` to
 * the wrapper, which sizes it.
 */
defineOptions({ inheritAttrs: false })

withDefaults(
  defineProps<{
    /** The field's accessible name, also its placeholder unless `placeholder` is given. */
    label: string
    /** The hint shown while the field is empty, when it differs from `label`. */
    placeholder?: string
    maxlength?: number
    disabled?: boolean
  }>(),
  { placeholder: undefined, maxlength: undefined, disabled: false },
)

const query = defineModel<string>({ required: true })
const attrs = useAttrs()
/** Everything but `class` and `style`, for the input; read on each render, as attributes are. */
function inputAttrs(): Record<string, unknown> {
  return Object.fromEntries(
    Object.entries(attrs).filter(([key]) => key !== 'class' && key !== 'style'),
  )
}
</script>

<template>
  <div class="search-box" :class="attrs.class" :style="attrs.style">
    <AppIcon class="search-box__icon" :icon="Search" :size="15" />
    <input
      v-model="query"
      class="search-box__input"
      type="search"
      :maxlength="maxlength"
      :disabled="disabled"
      :aria-label="label"
      :placeholder="placeholder ?? label"
      autocomplete="off"
      v-bind="inputAttrs()"
    />
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.search-box {
  position: relative;
  min-width: 0;

  &__icon {
    position: absolute;
    top: 50%;
    left: var(--space-s);
    color: var(--color-faint);
    pointer-events: none;
    transform: translateY(-50%);
  }

  &__input {
    @include text-control;

    padding-left: 2.125rem;
  }
}
</style>
