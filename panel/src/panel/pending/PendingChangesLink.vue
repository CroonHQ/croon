<script setup lang="ts">
import { FilePen } from '@lucide/vue'
import { computed, onBeforeUnmount, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { onOperation } from '../../shared/api'
import { useMediaQuery } from '../../shared/useMediaQuery'
import AppIcon from '../../shared/components/AppIcon.vue'
import { useSession } from '../auth/session'
import { isContentWrite } from '../content/contentWrites'
import { useSchema } from '../schema/useSchema'
import { usePendingCount } from './usePendingCount'

/**
 * The top bar's "3 pending", before Deploy site: how many records the
 * person may publish have changes the site does not show yet, linking to
 * the Pending changes page to review and publish them. Hidden at zero and
 * for people who publish in no model. The count is read again after every
 * operation that changes content, wherever it ran, on every change of page
 * (not of its query), and each minute while the page is visible. On a
 * phone it shows the icon and the number, so the breadcrumbs keep their
 * room; its label still names it in full.
 */
const { t } = useI18n()
const route = useRoute()
const session = useSession()
const schema = useSchema()
const pending = usePendingCount()

const allowed = computed(() =>
  schema.contentModels.value.some((model) => session.canContent(model.id, 'publish')),
)
const count = computed(() => pending.count.value)
/** On a phone the link shows the icon and the number alone. */
const compact = useMediaQuery('(width < 40rem)')
let refreshTimer: ReturnType<typeof setInterval> | undefined
const stopFollowing = onOperation((name) => {
  if (isContentWrite(name)) refresh()
})

function refresh(): void {
  if (allowed.value) void pending.refresh()
}

watch(
  allowed,
  (can) => {
    if (can) void pending.refresh()
    else pending.clear()
  },
  { immediate: true },
)
watch(() => route.path, refresh)

onMounted(() => {
  refreshTimer = setInterval(() => {
    if (document.visibilityState === 'visible') refresh()
  }, 60_000)
})
onBeforeUnmount(() => {
  clearInterval(refreshTimer)
  stopFollowing()
})
</script>

<template>
  <RouterLink
    v-if="allowed && count > 0"
    class="pending-link"
    :to="{ name: 'pending' }"
    :aria-label="t('panel.pending.linkLabel', { n: count }, count)"
  >
    <AppIcon :icon="FilePen" :size="14" />
    {{ compact ? count : t('panel.pending.link', { n: count }, count) }}
  </RouterLink>
</template>

<style lang="scss" scoped>
.pending-link {
  display: inline-flex;
  flex: none;
  gap: 0.375rem;
  align-items: center;
  height: 1.75rem;
  padding: 0 var(--space-xs);
  font-size: var(--text-xs);
  font-weight: 500;
  color: var(--color-warning);
  white-space: nowrap;
  text-decoration: none;
  background: var(--color-warning-soft);
  border-radius: 999px;

  &:hover {
    text-decoration: underline;
  }

  &.router-link-active {
    color: var(--color-text);
    background: var(--color-neutral-soft);
  }
}
</style>
