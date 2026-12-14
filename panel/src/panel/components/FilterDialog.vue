<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'

/**
 * The dialog that adds one filter to a list: the controls that describe
 * it go in its slot, and Add filter stays off until the screen says the
 * filter is `complete`. Adding closes it. When the list already filters
 * what is being chosen, `replaces` names it, and the dialog says
 * beforehand that adding replaces that filter.
 */
withDefaults(
  defineProps<{
    /** Whether the controls describe a whole filter, which turns Add filter on. */
    complete: boolean
    /** What the list already filters by among what is chosen, which adding replaces. */
    replaces?: string
    /** The dialog's title; "Add a filter" by default. */
    title?: string
  }>(),
  { replaces: '', title: undefined },
)

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ add: [] }>()

defineSlots<{
  /** The controls of the filter, in a grid of fields. */
  default(): unknown
  /** What must stay outside the form, such as a picker dialog the controls open. */
  outside?(): unknown
}>()

const { t } = useI18n()

function submit(complete: boolean): void {
  if (!complete) return

  emit('add')
  open.value = false
}
</script>

<template>
  <AppDialog v-model:open="open" width="s" :title="title ?? t('panel.filters.title')">
    <form class="filter-dialog" novalidate @submit.prevent="submit(complete)">
      <slot />

      <p v-if="replaces" class="filter-dialog__note">
        {{ t('panel.filters.replaces', { name: replaces }) }}
      </p>

      <footer class="filter-dialog__actions">
        <AppButton variant="secondary" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton type="submit" :disabled="!complete">
          {{ t('panel.filters.add') }}
        </AppButton>
      </footer>
    </form>
    <slot name="outside" />
  </AppDialog>
</template>

<style lang="scss" scoped>
.filter-dialog {
  display: grid;
  gap: var(--space-m);

  &__note {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
