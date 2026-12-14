<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import type { RecordConflict } from '../content/recordConflict'
import { useDateFormat } from '../preferences/usePreferences'

/**
 * Says that a change was refused because someone saved the record after
 * the form read it, and offers the two ways out: Reload, which shows what
 * they saved and drops the form's changes, or Overwrite, which saves the
 * form over it. Shown by the record editor, the record drawer, and the
 * history when a revision is restored (where Overwrite restores it over
 * theirs).
 */
const props = defineProps<{
  conflict: RecordConflict
  disabled: boolean
}>()

defineEmits<{
  reload: []
  overwrite: []
}>()

const { t } = useI18n()
const { dateTime } = useDateFormat()

const text = computed(() => {
  const time = dateTime(props.conflict.updatedAt)
  const name = props.conflict.updatedBy?.name ?? null

  return name === null
    ? t('panel.records.conflict.someone', { time })
    : t('panel.records.conflict.named', { name, time })
})
</script>

<template>
  <AppNotice tone="warning">
    {{ text }} {{ t('panel.records.conflict.choice') }}
    <template #actions>
      <AppButton variant="secondary" :disabled="disabled" @click="$emit('reload')">
        {{ t('panel.records.conflict.reload') }}
      </AppButton>
      <AppButton variant="secondary" :disabled="disabled" @click="$emit('overwrite')">
        {{ t('panel.records.conflict.overwrite') }}
      </AppButton>
    </template>
  </AppNotice>
</template>
