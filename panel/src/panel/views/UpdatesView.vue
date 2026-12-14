<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTabs from '../../shared/components/AppTabs.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { useUpdateBadge } from '../navBadges'
import { useScreenTabs } from '../useScreenTabs'

/**
 * Settings › Updates, for admins: updating Croon, and the Croon Pro key that
 * installs and updates Pro, in tabs kept in the address (`?tab=pro`). A
 * tab loads the first time it shows, so the Pro key is read only when
 * asked for, and then stays mounted, so an update running batch by batch
 * goes on while the Pro tab shows. The tabs are the registered ones
 * (`screens.ts` › `CORE_TABS`), and a package's tab here may mark its
 * unsaved changes as General's tabs do (`useScreenTabs`). A dot on the Pro
 * tab says there is a Pro release to install, also while a newer Croon has
 * the sidebar's pill.
 */
const { t } = useI18n()
const { tab, shown, tabs, opened, markChanged } = useScreenTabs('updates')
const { status } = useUpdateBadge()

const marked = computed(() =>
  tabs.value.map((item) =>
    item.value === 'pro' && status.value?.proUpdate
      ? {
          ...item,
          notice: t('panel.nav.badges.proUpdateAvailable', { version: status.value.proUpdate }),
        }
      : item,
  ),
)
</script>

<template>
  <PageColumn>
    <PageHeader
      :title="t('panel.updates.title')"
      :description="t('panel.updates.intro')"
      docs="updates"
    />
    <AppTabs
      v-model="tab"
      :tabs="marked"
      :label="t('panel.updates.tabs.label')"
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
