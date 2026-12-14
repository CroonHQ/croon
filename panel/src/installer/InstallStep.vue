<script setup lang="ts">
import { nextTick, onMounted, useTemplateRef, watch } from 'vue'
import { useInstallerContext } from './context'

defineProps<{
  title: string
  intro?: string
}>()

const emit = defineEmits<{
  submit: []
}>()

const installer = useInstallerContext()
const form = useTemplateRef('form')
const heading = useTemplateRef('heading')

/**
 * Keyboard and screen reader users follow the form through focus: a new step
 * focuses its heading, and server errors focus the first invalid field.
 */
function moveFocus(): void {
  const invalid = form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  ;(invalid ?? heading.value)?.focus()
}

onMounted(moveFocus)

watch(installer.errors, async () => {
  await nextTick()
  form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
})
</script>

<template>
  <form ref="form" class="install-step" novalidate @submit.prevent="emit('submit')">
    <h2 ref="heading" class="install-step__title" tabindex="-1">{{ title }}</h2>
    <p v-if="intro" class="install-step__intro">{{ intro }}</p>
    <div class="install-step__body">
      <slot />
    </div>
    <div class="install-step__actions">
      <slot name="actions" />
    </div>
  </form>
</template>

<style lang="scss" scoped>
.install-step {
  display: grid;
  gap: var(--space-l);

  &__title {
    margin: 0;
    font-size: var(--text-l);

    &:focus {
      outline: none;
    }
  }

  &__intro {
    margin: calc(var(--space-m) * -1) 0 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__body {
    display: grid;
    gap: var(--space-m);
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    justify-content: flex-end;
  }
}
</style>
