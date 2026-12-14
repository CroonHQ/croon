<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { confirmationMatches } from '../confirm'
import AppButton from './AppButton.vue'
import AppDialog from './AppDialog.vue'

/**
 * Asks before an action that removes or hides something. The title names
 * the thing, the default slot explains what happens, and the action button
 * says exactly what it does: red for what deletes or cannot be put back
 * (`danger`), neutral for what takes nothing away (`neutral`, such as
 * unpublishing, or keeping a sample). It is an alert
 * dialog. Cancel comes first, so it has focus when the dialog opens, and
 * Escape cancels; neither works while the action runs (`busy`). For
 * the gravest actions, `typeToConfirm` asks to type a name before the
 * button works; that field then has focus. `error` explains a refusal and
 * keeps the dialog open.
 */
const props = withDefaults(
  defineProps<{
    title: string
    /** The action button's label, such as "Delete record". */
    action: string
    tone?: 'danger' | 'neutral'
    /** A name to type before the action can run. */
    typeToConfirm?: string
    busy?: boolean
    error?: string
  }>(),
  { tone: 'danger', typeToConfirm: undefined, busy: false, error: undefined },
)

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{ confirm: [] }>()
const { t } = useI18n()

const typed = ref('')
const confirmed = computed(
  () => props.typeToConfirm === undefined || confirmationMatches(typed.value, props.typeToConfirm),
)

watch(open, (isOpen) => {
  if (isOpen) typed.value = ''
})

function confirm(): void {
  if (confirmed.value && !props.busy) emit('confirm')
}
</script>

<template>
  <AppDialog v-model:open="open" :title="title" width="s" role="alertdialog" :locked="busy">
    <form class="confirm-dialog" novalidate @submit.prevent="confirm">
      <div class="confirm-dialog__body">
        <slot />
      </div>
      <div v-if="typeToConfirm !== undefined" class="confirm-dialog__type">
        <label class="confirm-dialog__label" for="confirm-dialog-name">
          {{ t('panel.confirm.typeName', { name: typeToConfirm }) }}
        </label>
        <input
          id="confirm-dialog-name"
          v-model="typed"
          autocomplete="off"
          autocapitalize="off"
          spellcheck="false"
        />
      </div>
      <p v-if="error" class="confirm-dialog__error" role="alert">{{ error }}</p>
      <footer class="confirm-dialog__actions">
        <AppButton variant="secondary" :disabled="busy" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton
          type="submit"
          :variant="tone === 'danger' ? 'destructive' : 'primary'"
          :busy="busy"
          :disabled="!confirmed"
        >
          {{ action }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.confirm-dialog {
  display: grid;
  gap: var(--space-m);

  &__body {
    display: grid;
    gap: var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-muted);

    :deep(p) {
      margin: 0;
    }
  }

  &__type {
    display: grid;
    gap: 0.375rem;

    input {
      @include text-control;
    }
  }

  &__label {
    font-size: var(--text-s);
    font-weight: 600;
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }

  &__actions {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
