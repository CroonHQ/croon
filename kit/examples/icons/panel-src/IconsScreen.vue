<script setup lang="ts">
import {
  AppButton,
  AppIcon,
  AppNotice,
  AppTabs,
  PageColumn,
  PageHeader,
  providePageTitle,
  useRouteTab,
} from '@croon/panel'
import { Plus } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import IconDialog from './IconDialog.vue'
import IconList from './IconList.vue'
import IconSettingsTab from './IconSettingsTab.vue'
import { useIcons, type Icon } from './icons'

/**
 * Settings › Icons: the site's icon set in one tab, a list that opens
 * each icon in a form, and the set's settings in another. The tab open
 * is kept in the address (`?tab=settings`).
 */
const TABS = ['icons', 'settings'] as const

const { t } = useI18n()
const { failed, reload } = useIcons()
const tab = useRouteTab(() => TABS)
const tabs = computed(() => TABS.map((value) => ({ value, label: t(`icons.tabs.${value}`) })))
const editing = ref<Icon | null>(null)
const dialogOpen = ref(false)

providePageTitle(() => t('icons.title'))

/** Opens the form on an icon, or on a new one. */
function edit(icon: Icon | null): void {
  editing.value = icon
  dialogOpen.value = true
}
</script>

<template>
  <PageColumn>
    <PageHeader :title="t('icons.title')" :description="t('icons.description')">
      <template v-if="tab === 'icons'" #actions>
        <AppButton @click="edit(null)">
          <AppIcon :icon="Plus" />
          {{ t('icons.new') }}
        </AppButton>
      </template>
    </PageHeader>

    <AppNotice v-if="failed" tone="danger" role="alert">
      {{ t('icons.loadFailed') }}
      <template #actions>
        <AppButton variant="secondary" @click="reload">{{ t('icons.retry') }}</AppButton>
      </template>
    </AppNotice>

    <AppTabs v-model="tab" :tabs="tabs" :label="t('icons.tabs.label')">
      <template #icons>
        <IconList @open="edit" />
      </template>
      <template #settings>
        <IconSettingsTab />
      </template>
    </AppTabs>

    <IconDialog v-model:open="dialogOpen" :icon="editing" />
  </PageColumn>
</template>
