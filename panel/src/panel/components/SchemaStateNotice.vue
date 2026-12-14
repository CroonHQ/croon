<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppNotice from '../../shared/components/AppNotice.vue'
import { useSchema } from '../schema/useSchema'

/**
 * Why the structure cannot be edited here when the schema files are not
 * what this installation applied: their errors, or changes waiting to be
 * applied, which must be applied first (editing would write a structure
 * built from the applied schema over them). Each links to Schema ›
 * Changes. Shown by the screens that edit the structure: Models, Blocks,
 * the builder, Languages, and the menu.
 */
const { t } = useI18n()
const schema = useSchema()

const status = computed(() => schema.status.value)
/** Whether this installation runs on its files (no snapshot of what it applied). */
const onFiles = computed(() => status.value?.baseline === 'unknown')
</script>

<template>
  <AppNotice v-if="status?.valid === false" tone="danger">
    {{ t(onFiles ? 'panel.models.invalidFilesLive' : 'panel.models.invalidFiles') }}
    <template #actions>
      <RouterLink :to="{ name: 'schema-changes' }">{{ t('panel.models.seeErrors') }}</RouterLink>
    </template>
  </AppNotice>
  <AppNotice v-else-if="status && !status.inSync" tone="warning">
    {{ t('panel.models.pendingChanges') }}
    <template #actions>
      <RouterLink :to="{ name: 'schema-changes' }">{{ t('panel.models.seeChanges') }}</RouterLink>
    </template>
  </AppNotice>
</template>
