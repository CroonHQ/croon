<script setup lang="ts">
import { CalendarClock } from '@lucide/vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'

/**
 * Where a record of the list stands, with a calendar beside it when its
 * publication or unpublication is planned (`scheduleNote` says when, or
 * that a planned change failed). The list shows it in its own column, and
 * on a phone under the title.
 */
withDefaults(
  defineProps<{
    status: 'draft' | 'unpublished' | 'published' | 'changed'
    publishOnSave?: boolean
    scheduleNote?: string | null
    scheduleFailed?: boolean
  }>(),
  { publishOnSave: false, scheduleNote: null, scheduleFailed: false },
)
</script>

<template>
  <span class="record-list-status">
    <StatusBadge :status="status" :publish-on-save="publishOnSave" short />
    <AppTooltip v-if="scheduleNote !== null" :text="scheduleNote">
      <span
        tabindex="0"
        class="record-list-status__scheduled"
        :class="{ 'record-list-status__scheduled--failed': scheduleFailed }"
        data-testid="record-scheduled"
      >
        <AppIcon :icon="CalendarClock" :size="14" />
        <span class="visually-hidden">{{ scheduleNote }}</span>
      </span>
    </AppTooltip>
  </span>
</template>

<style lang="scss" scoped>
.record-list-status {
  display: inline-flex;
  gap: var(--space-2xs);
  align-items: center;

  &__scheduled {
    display: inline-flex;
    color: var(--color-accent);

    &--failed {
      color: var(--color-danger);
    }
  }
}
</style>
