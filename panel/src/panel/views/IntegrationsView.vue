<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTabs from '../../shared/components/AppTabs.vue'
import { useSession } from '../auth/session'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { isDocsTopic } from '../docs'
import { visibleTabs } from '../navigation'
import { screenTabs } from '../registries'
import { useRouteTab } from '../useRouteTab'

/**
 * Settings › Integrations: what sites and other systems connect to, in
 * tabs kept in the address (`?tab=tokens`): Deploys (the site's rebuilds),
 * Previews (where editors see drafts on the site), Webhooks (with their
 * latest deliveries), the Sync API, and the Scheduler for admins, and API tokens, Agents (connecting one through MCP), and the site guide (connecting a site step by step, used
 * once, so it comes last; `?tab=connect`) for those who manage tokens.
 * Each person sees the tabs their permissions open, and the screen opens
 * on the first of them. The tabs are the registered ones (`screens.ts` ›
 * `CORE_TABS`).
 */
const { t } = useI18n()
const session = useSession()

const registered = screenTabs('integrations')
const values = computed(() => visibleTabs(registered, session.can))
const tab = useRouteTab(() => values.value)
const shown = computed(() => registered.filter((item) => values.value.includes(item.value)))
const tabs = computed(() =>
  shown.value.map((item) => ({ value: item.value, label: t(item.label) })),
)
</script>

<template>
  <PageColumn class="integrations">
    <PageHeader
      :title="t('panel.integrations.title')"
      :description="t('panel.integrations.intro')"
      :docs="isDocsTopic(tab) ? tab : undefined"
    />
    <AppTabs
      v-model="tab"
      :tabs="tabs"
      :label="t('panel.integrations.tabs.label')"
      sticky-on-narrow
    >
      <template v-for="item in shown" :key="item.value" #[item.value]>
        <component :is="item.component" />
      </template>
    </AppTabs>
  </PageColumn>
</template>
