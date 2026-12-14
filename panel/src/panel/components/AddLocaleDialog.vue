<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import FormField from '../../shared/components/FormField.vue'
import SegmentedControl from '../../shared/components/SegmentedControl.vue'
import type { Locale } from '../schema/types'

/**
 * Adds a language to a record: one of the project's languages the record is
 * not written in, starting with a copy of the content of one of its
 * languages (the one shown, at first) or empty. With `unsaved`, it says
 * that the form's changes are saved first; `error` explains why the last
 * attempt was refused, and the dialog stays open to choose again.
 */
const props = defineProps<{
  /** The project's languages the record can add. */
  available: Locale[]
  /** The record's languages, to copy from. */
  sources: Locale[]
  /** The language shown in the form, copied from by default. */
  current: string
  unsaved: boolean
  busy: boolean
  error?: string
}>()

const emit = defineEmits<{
  add: [locale: string, copyFrom: string | null]
}>()

const open = defineModel<boolean>('open', { required: true })

const { t } = useI18n()
const locale = ref('')
const start = ref<'copy' | 'empty'>('copy')
const copyFrom = ref('')
const startOptions = computed(() => [
  { value: 'copy' as const, label: t('panel.records.addLocale.copy') },
  { value: 'empty' as const, label: t('panel.records.addLocale.empty') },
])

watch(open, (isOpen) => {
  if (!isOpen) return

  locale.value = props.available[0]?.code ?? ''
  start.value = 'copy'
  copyFrom.value = props.sources.some((item) => item.code === props.current)
    ? props.current
    : (props.sources[0]?.code ?? '')
})

function submit(): void {
  if (locale.value === '') return

  emit('add', locale.value, start.value === 'copy' ? copyFrom.value : null)
}
</script>

<template>
  <AppDialog
    v-model:open="open"
    width="s"
    :title="t('panel.records.addLocale.title')"
    :description="unsaved ? t('panel.records.unsavedFirst') : undefined"
  >
    <form class="add-locale" novalidate @submit.prevent="submit">
      <p v-if="error" class="add-locale__error" role="alert">{{ error }}</p>
      <FormField id="add-locale-language" :label="t('panel.records.addLocale.language')">
        <select id="add-locale-language" v-model="locale">
          <option v-for="item in available" :key="item.code" :value="item.code">
            {{ item.name }} ({{ item.code }})
          </option>
        </select>
      </FormField>
      <FormField id="add-locale-start" :label="t('panel.records.addLocale.start')">
        <SegmentedControl
          id="add-locale-start"
          v-model="start"
          name="add-locale-start"
          labelledby="add-locale-start-label"
          :options="startOptions"
        />
      </FormField>
      <FormField
        v-if="start === 'copy'"
        id="add-locale-source"
        :label="t('panel.records.addLocale.source')"
      >
        <select id="add-locale-source" v-model="copyFrom">
          <option v-for="item in sources" :key="item.code" :value="item.code">
            {{ item.name }} ({{ item.code }})
          </option>
        </select>
      </FormField>

      <footer class="add-locale__actions">
        <AppButton variant="secondary" @click="open = false">
          {{ t('panel.common.cancel') }}
        </AppButton>
        <AppButton type="submit" :busy="busy" :disabled="locale === ''">
          {{ t('panel.records.addLocale.confirm') }}
        </AppButton>
      </footer>
    </form>
  </AppDialog>
</template>

<style lang="scss" scoped>
.add-locale {
  display: grid;
  gap: var(--space-m);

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
