<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/** The editor of the test module's `acme.greeting` type: a greeting in the panel's language. */
const props = defineProps<{ field: { label: string } }>()
const { t } = useI18n()
const text = computed(() => `${t('acme.hello')}, ${props.field.label}`)
</script>

<template>
  <p class="greeting">{{ text }}</p>
</template>

<style lang="scss" scoped>
@use '@croon/styles/controls' as *;

.greeting {
  @include text-control;

  color: var(--color-accent);
}
</style>
