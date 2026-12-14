<script setup lang="ts">
import {
  AppButton,
  ConfirmDialog,
  FormField,
  NumberInput,
  operation,
  useFormErrors,
  useLeaveGuard,
  useToasts,
} from '@croon/panel'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import IconPreview from './IconPreview.vue'
import { useIcons, type IconSettings } from './icons'

/**
 * The set's settings: how large the panel shows icons. Leaving with a
 * change not saved asks first, as every form of the panel does.
 */
const { t } = useI18n()
const { show } = useToasts()
const { icons, settings, reload } = useIcons()
const { message, capture, clear, fieldError } = useFormErrors(['previewSize'])
const previewSize = ref<number | null>(null)
const saving = ref(false)

// The form starts from the settings as read, and again whenever they are read anew.
watch(settings, (current) => (previewSize.value = current.previewSize), { immediate: true })

const dirty = computed(() => previewSize.value !== settings.value.previewSize)
const sample = computed(() => icons.value?.[0]?.svg)
const { asking, leave } = useLeaveGuard(() => dirty.value && !saving.value)

async function save(): Promise<void> {
  saving.value = true
  clear()

  try {
    const saved = await operation<IconSettings>('icons.settings.update', {
      previewSize: previewSize.value,
    })
    await reload()
    previewSize.value = saved.previewSize
    show(t('icons.settings.saved'))
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <form class="icon-settings" novalidate @submit.prevent="save">
    <p v-if="message" class="icon-settings__error" role="alert">{{ message }}</p>

    <FormField
      id="icons-preview-size"
      :label="t('icons.settings.previewSize')"
      :hint="t('icons.settings.previewSizeHint')"
      :error="fieldError('previewSize')"
    >
      <template #default="{ describedBy }">
        <div class="icon-settings__size">
          <NumberInput
            id="icons-preview-size"
            v-model="previewSize"
            :described-by="describedBy"
            :invalid="fieldError('previewSize') !== undefined"
            :min="16"
            :max="96"
            :step="1"
          />
          <IconPreview v-if="sample" :svg="sample" :size="previewSize ?? settings.previewSize" />
        </div>
      </template>
    </FormField>

    <footer class="icon-settings__actions">
      <AppButton type="submit" :busy="saving" :disabled="!dirty">{{ t('icons.save') }}</AppButton>
    </footer>

    <ConfirmDialog
      v-model:open="asking"
      :title="t('icons.leave.title')"
      :action="t('icons.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('icons.leave.text') }}</p>
    </ConfirmDialog>
  </form>
</template>

<style lang="scss" scoped>
.icon-settings {
  display: grid;
  gap: var(--space-m);
  max-width: var(--form-width);

  &__error {
    color: var(--color-danger);
  }

  &__size {
    display: flex;
    gap: var(--space-m);
    align-items: center;
  }
}
</style>
