<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTabs from '../../shared/components/AppTabs.vue'
import { useSession } from '../auth/session'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { visibleTabs } from '../navigation'
import { screenTabs } from '../registries'
import { useRouteTab } from '../useRouteTab'

/**
 * Settings › Team, for admins: the people who sign in, and with Croon Pro
 * the roles they act with, in tabs kept in the address (`?tab=roles`).
 * The tabs are the registered ones (`screens.ts` › `CORE_TABS`, and a
 * package's).
 */
const { t } = useI18n()
const session = useSession()

const registered = screenTabs('team')
const values = computed(() => visibleTabs(registered, session.can))
const tab = useRouteTab(() => values.value)
const shown = computed(() => registered.filter((item) => values.value.includes(item.value)))
const tabs = computed(() =>
  shown.value.map((item) => ({ value: item.value, label: t(item.label) })),
)
</script>

<template>
  <PageColumn class="team">
    <PageHeader :title="t('panel.team.title')" :description="t('panel.team.intro')" docs="team" />
    <AppTabs
      v-model="tab"
      :tabs="tabs"
      :label="t('panel.team.tabs.label')"
      sticky-on-narrow
      hide-single-tab
    >
      <template v-for="item in shown" :key="item.value" #[item.value]>
        <component :is="item.component" />
      </template>
    </AppTabs>
  </PageColumn>
</template>
