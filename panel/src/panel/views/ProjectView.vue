<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import AppTabs from '../../shared/components/AppTabs.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { isDocsTopic } from '../docs'
import { useScreenTabs } from '../useScreenTabs'

/**
 * Settings › General, for admins: the project's name, logo, and limits.
 * It holds the tabs registered for it (`screens.ts` › `CORE_TABS`, and
 * those a package adds), kept in the address (`?tab=`); the tab bar shows
 * only with more than one. A tab holds a form of its own: it loads the
 * first time it shows and then stays mounted, so it keeps its unsaved
 * changes while another shows, and a tab holding them is marked. The
 * header links to the documentation of the tab shown, when it has a page
 * (`docs.ts`).
 */
const { t } = useI18n()
const { tab, shown, tabs, opened, markChanged } = useScreenTabs('project')
</script>

<template>
  <PageColumn>
    <PageHeader
      :title="t('panel.general.title')"
      :description="t('panel.general.intro')"
      :docs="isDocsTopic(tab) ? tab : undefined"
    />
    <AppTabs
      v-model="tab"
      :tabs="tabs"
      :label="t('panel.general.tabs.label')"
      hide-single-tab
      sticky-on-narrow
      keep-mounted
    >
      <template v-for="item in shown" :key="item.value" #[item.value]>
        <component
          :is="item.component"
          v-if="opened(item.value)"
          @changed="markChanged(item.value, $event)"
        />
      </template>
    </AppTabs>
  </PageColumn>
</template>
