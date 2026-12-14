<script setup lang="ts">
import { CalendarClock } from '@lucide/vue'
import { onMounted, ref, shallowRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import AppIcon from '../../shared/components/AppIcon.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import type { ScheduleEntry } from '../content/schedule'
import { useDateFormat } from '../preferences/usePreferences'
import { useSchema } from '../schema/useSchema'

/** A planned change as `records.scheduled` lists it. */
interface ScheduledChange extends ScheduleEntry {
  recordId: string
  model: string
  modelId: string
  title: string
}

/**
 * Pending changes › Scheduled: the publications and unpublications planned
 * in the models the person publishes (`records.scheduled`), failed ones
 * first, then the soonest, each linking to its record, where it is changed
 * or cancelled.
 */
const LIMIT = 100

const { t } = useI18n()
const dates = useDateFormat()
const schema = useSchema()

const changes = shallowRef<ScheduledChange[]>([])
const total = ref(0)
const loadState = ref<'loading' | 'ready' | 'failed'>('loading')

async function load(): Promise<void> {
  try {
    const result = await operation<{ schedules: ScheduledChange[]; total: number }>(
      'records.scheduled',
      { limit: LIMIT },
    )
    changes.value = result.schedules
    total.value = result.total
    loadState.value = 'ready'
  } catch {
    loadState.value = 'failed'
  }
}

onMounted(load)
</script>

<template>
  <section
    class="scheduled-changes"
    aria-labelledby="scheduled-changes-title"
    :aria-busy="loadState === 'loading'"
  >
    <h2 id="scheduled-changes-title" class="scheduled-changes__title">
      <AppIcon :icon="CalendarClock" :size="16" />
      {{ t('panel.pending.scheduled.title') }}
    </h2>
    <p class="scheduled-changes__description">{{ t('panel.pending.scheduled.description') }}</p>
    <p v-if="loadState === 'failed'" class="scheduled-changes__error" role="alert">
      {{ t('panel.pending.scheduled.loadFailed') }}
    </p>
    <EmptyState
      v-else-if="loadState === 'ready' && changes.length === 0"
      compact
      :icon="CalendarClock"
      :title="t('panel.pending.scheduled.empty')"
      :text="t('panel.pending.scheduled.emptyText')"
    />
    <div v-else-if="changes.length > 0" class="scheduled-changes__table-wrapper">
      <table class="scheduled-changes__table">
        <thead>
          <tr>
            <th scope="col">{{ t('panel.records.title') }}</th>
            <th scope="col">{{ t('panel.pending.model') }}</th>
            <th scope="col">{{ t('panel.pending.scheduled.action') }}</th>
            <th scope="col">{{ t('panel.pending.scheduled.when') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="change in changes" :key="`${change.recordId}-${change.action}`">
            <td>
              <RouterLink
                :to="{ name: 'record', params: { model: change.model, id: change.recordId } }"
              >
                {{ change.title || t('panel.records.untitled') }}
              </RouterLink>
            </td>
            <td>{{ schema.modelById(change.modelId)?.label ?? change.model }}</td>
            <td>
              {{ t(`panel.pending.scheduled.${change.action}`) }}
              <span v-if="change.failedAt" class="scheduled-changes__failed">{{
                t('panel.pending.scheduled.failed')
              }}</span>
            </td>
            <td>
              <time :datetime="change.at">{{ dates.dateTime(change.at) }}</time>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>

<style lang="scss" scoped>
@use '../../styles/tables';

.scheduled-changes {
  display: grid;
  gap: var(--space-xs);
  margin-top: var(--space-xl);

  &__title {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-l);
    font-weight: 600;
  }

  &__description {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__table-wrapper {
    @include tables.wrapper;
  }

  &__table {
    @include tables.table;
  }

  &__failed {
    margin-inline-start: var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-danger);
  }
}
</style>
