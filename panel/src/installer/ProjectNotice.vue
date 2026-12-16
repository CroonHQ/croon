<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppNotice from '../shared/components/AppNotice.vue'
import { useInstallerContext } from './context'

/**
 * Says that `schema/` already holds a project's structure, counted from
 * its files, and that installing applies none of it: whoever signs in
 * applies it in Schema › Changes. Shown on the last step and when the
 * installation is done; nothing for an empty folder.
 */
const installer = useInstallerContext()
const { t } = useI18n()
const project = computed(() => installer.status.value?.project ?? null)
</script>

<template>
  <AppNotice v-if="project" tone="accent">
    {{ t('install.project.notice', { models: project.models, records: project.records }) }}
  </AppNotice>
</template>
