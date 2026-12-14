<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import MailSettings from '../mail/MailSettings.vue'

/**
 * Settings › Email, for admins: how the panel sends email (`MailSettings`,
 * which asks before leaving with unsaved changes). General's old address
 * for it, `/project?tab=email`, opens it too.
 */
const { t } = useI18n()
</script>

<template>
  <PageColumn>
    <PageHeader :title="t('panel.mail.title')" :description="t('panel.mail.description')" />
    <MailSettings />
  </PageColumn>
</template>
