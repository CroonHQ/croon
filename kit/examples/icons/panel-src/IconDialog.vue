<script setup lang="ts">
import {
  AppButton,
  AppDialog,
  ConfirmDialog,
  FileInput,
  FormField,
  FormGrid,
  FormGridItem,
  TextInput,
  operation,
  useFormErrors,
  useToasts,
} from '@croon/panel'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import IconPreview from './IconPreview.vue'
import { useIcons, type Icon } from './icons'

/**
 * The form of one icon, new or saved: its name (fixed once saved, as
 * fields refer to it), its label, and its SVG file, with a preview. A saved
 * icon can be deleted from here.
 */
const props = defineProps<{ icon: Icon | null }>()
const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const { show } = useToasts()
const { settings, reload } = useIcons()
const { message, clear, capture, report, fieldError } = useFormErrors(['name', 'label', 'svg'])

const name = ref<string | null>(null)
const label = ref<string | null>(null)
const svg = ref('')
const file = ref<File | null>(null)
const saving = ref(false)
const confirming = ref(false)
const deleting = ref(false)
const isNew = computed(() => props.icon === null)

watch(open, (isOpen) => {
  if (!isOpen) return

  clear()
  name.value = props.icon?.name ?? null
  label.value = props.icon?.label ?? null
  svg.value = props.icon?.svg ?? ''
  file.value = null
})

watch(file, async (chosen) => {
  if (chosen !== null) svg.value = await chosen.text()
})

const svgErrors = computed(() => ({
  not_svg: t('icons.errors.notSvg'),
  unsafe: t('icons.errors.unsafe'),
}))

async function save(): Promise<void> {
  if (svg.value === '') {
    report({ svg: 'required' })
    return
  }

  saving.value = true

  try {
    await operation('icons.save', { name: name.value, label: label.value, svg: svg.value })
    await reload()
    show(t('icons.saved'))
    open.value = false
  } catch (error) {
    capture(error)
  } finally {
    saving.value = false
  }
}

async function remove(): Promise<void> {
  if (props.icon === null) return

  deleting.value = true

  try {
    await operation('icons.delete', { name: props.icon.name })
    await reload()
    show(t('icons.deleted'))
    confirming.value = false
    open.value = false
  } catch (error) {
    confirming.value = false
    capture(error)
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    :title="isNew ? t('icons.new') : t('icons.edit')"
    :locked="saving || deleting"
  >
    <form class="icon-form" novalidate @submit.prevent="save">
      <p v-if="message" class="icon-form__error" role="alert">{{ message }}</p>

      <FormGrid>
        <FormGridItem :width="50">
          <FormField
            id="icon-label"
            :label="t('icons.fields.label')"
            :error="fieldError('label')"
            required
          >
            <template #default="{ describedBy }">
              <TextInput
                id="icon-label"
                v-model="label"
                :described-by="describedBy"
                :invalid="fieldError('label') !== undefined"
                :maxlength="80"
              />
            </template>
          </FormField>
        </FormGridItem>
        <FormGridItem :width="50">
          <FormField
            id="icon-name"
            :label="t('icons.fields.name')"
            :hint="isNew ? t('icons.nameHint') : t('icons.nameFixed')"
            :error="fieldError('name')"
            required
          >
            <template #default="{ describedBy }">
              <TextInput
                id="icon-name"
                v-model="name"
                :described-by="describedBy"
                :invalid="fieldError('name') !== undefined"
                :maxlength="40"
                :readonly="!isNew"
              />
            </template>
          </FormField>
        </FormGridItem>
        <FormGridItem>
          <FormField
            id="icon-file"
            :label="t('icons.fields.svg')"
            :hint="t('icons.svgHint')"
            :error="fieldError('svg', svgErrors)"
            required
          >
            <template #default="{ describedBy }">
              <div class="icon-form__file">
                <IconPreview v-if="svg !== ''" :svg="svg" :size="settings.previewSize" />
                <FileInput
                  id="icon-file"
                  v-model="file"
                  accept=".svg,image/svg+xml"
                  :described-by="describedBy"
                />
              </div>
            </template>
          </FormField>
        </FormGridItem>
      </FormGrid>

      <footer class="icon-form__actions">
        <AppButton v-if="!isNew" variant="danger" :disabled="saving" @click="confirming = true">
          {{ t('icons.delete') }}
        </AppButton>
        <AppButton variant="secondary" :disabled="saving" @click="open = false">
          {{ t('icons.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="saving">{{ t('icons.save') }}</AppButton>
      </footer>
    </form>
  </AppDialog>

  <ConfirmDialog
    v-model:open="confirming"
    :title="t('icons.confirmDelete.title', { label: icon?.label ?? '' })"
    :action="t('icons.delete')"
    :busy="deleting"
    @confirm="remove"
  >
    <p>{{ t('icons.confirmDelete.text') }}</p>
  </ConfirmDialog>
</template>

<style lang="scss" scoped>
.icon-form {
  display: grid;
  gap: var(--space-m);

  &__error {
    color: var(--color-danger);
  }

  &__file {
    display: flex;
    gap: var(--space-m);
    align-items: center;
  }

  &__actions {
    display: flex;
    gap: var(--space-s);
    justify-content: flex-end;
  }
}
</style>
