<script setup lang="ts">
import { CalendarClock, TriangleAlert, X } from '@lucide/vue'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { zonedInputToUtc } from '../../shared/dates'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import FormField from '../../shared/components/FormField.vue'
import { fieldNames } from '../content/history'
import {
  failedEntries,
  scheduleForm,
  scheduleInput,
  type RecordSchedule,
  type ScheduleEntry,
} from '../content/schedule'
import type { RecordEditor } from '../content/types'
import { useDateFormat } from '../preferences/usePreferences'
import type { Model } from '../schema/types'
import { useToasts } from '../toasts'
import { useFormErrors } from '../useFormErrors'
import { actorName } from '../users/users'

/**
 * The record's schedule in its side panel: when it is planned to be
 * published and taken off the site, by whom, and why a planned change
 * failed. People who may publish plan, change, and cancel it in a dialog
 * whose times are in their time zone; the server keeps them in UTC and
 * publishes the draft as it is when the time comes.
 */
const props = defineProps<{
  recordId: string
  model: Model
  canPublish: boolean
  disabled: boolean
}>()

const schedule = defineModel<RecordSchedule>('schedule', { required: true })
const { t } = useI18n()
const dates = useDateFormat()
const toasts = useToasts()
const { message, capture, clear, report, fieldError } = useFormErrors(['publishAt', 'unpublishAt'])

const open = ref(false)
const busy = ref<'save' | 'cancel' | null>(null)
const form = reactive({ publishAt: '', unpublishAt: '' })
const planned = computed(() => schedule.value.publish !== null || schedule.value.unpublish !== null)
const failures = computed(() => failedEntries(schedule.value))
const timeZone = computed(() => dates.display.value.timeZone)
/** The errors `records.schedule` answers, in words for this form. */
const errorWords = computed(() => ({
  past: t('panel.records.schedule.errors.past'),
  before_publish: t('panel.records.schedule.errors.before_publish'),
  after_unpublish: t('panel.records.schedule.errors.after_unpublish'),
  not_published: t('panel.records.schedule.errors.not_published'),
  invalid: t('panel.records.schedule.invalidTime'),
}))

function plannerName(by: RecordEditor | null): string {
  if (!by) return t('panel.records.history.someone')

  return actorName(by, t)
}

/** Why a planned change failed, in words. */
function failureText(entry: ScheduleEntry): string {
  const reason = entry.failure?.reason ?? 'failed'

  if (reason === 'invalid') {
    return t('panel.records.schedule.reasons.invalid', {
      names: fieldNames(props.model, Object.keys(entry.failure?.errors ?? {})).join(', '),
    })
  }

  return t(
    ['forbidden', 'planner_inactive'].includes(reason)
      ? `panel.records.schedule.reasons.${reason}`
      : 'panel.records.schedule.reasons.failed',
  )
}

function edit(): void {
  Object.assign(form, scheduleForm(schedule.value, timeZone.value))
  clear()
  open.value = true
}

async function save(): Promise<void> {
  const input = scheduleInput(form, schedule.value, timeZone.value)

  if (input === null) {
    report(
      Object.fromEntries(
        (['publishAt', 'unpublishAt'] as const)
          .filter(
            (key) => form[key].trim() !== '' && zonedInputToUtc(form[key], timeZone.value) === null,
          )
          .map((key) => [key, 'invalid']),
      ),
    )

    return
  }

  if (Object.keys(input).length === 0) {
    open.value = false

    return
  }

  busy.value = 'save'
  clear()

  try {
    const result = await operation<{ schedule: RecordSchedule }>('records.schedule', {
      id: props.recordId,
      ...input,
    })
    schedule.value = result.schedule
    open.value = false
    toasts.show(t('panel.records.schedule.saved'))
  } catch (error) {
    capture(error)
  } finally {
    busy.value = null
  }
}

async function cancel(): Promise<void> {
  busy.value = 'cancel'

  try {
    const result = await operation<{ schedule: RecordSchedule }>('records.unschedule', {
      id: props.recordId,
    })
    schedule.value = result.schedule
    toasts.show(t('panel.records.schedule.cancelled'))
  } catch {
    toasts.show(t('panel.errors.unexpected'), 'error')
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <section
    v-if="canPublish || planned"
    class="record-schedule"
    aria-labelledby="record-schedule-title"
  >
    <h2 id="record-schedule-title" class="record-schedule__title">
      {{ t('panel.records.schedule.title') }}
    </h2>
    <ul v-if="planned" class="record-schedule__entries">
      <li v-if="schedule.publish" class="record-schedule__entry" data-testid="schedule-publish">
        <AppIcon class="record-schedule__icon" :icon="CalendarClock" :size="14" />
        <span>
          {{ t('panel.records.schedule.publishes', { date: dates.dateTime(schedule.publish.at) }) }}
          <span class="record-schedule__by">{{
            t('panel.records.schedule.by', { name: plannerName(schedule.publish.by) })
          }}</span>
        </span>
      </li>
      <li v-if="schedule.unpublish" class="record-schedule__entry" data-testid="schedule-unpublish">
        <AppIcon class="record-schedule__icon" :icon="CalendarClock" :size="14" />
        <span>
          {{
            t('panel.records.schedule.unpublishes', { date: dates.dateTime(schedule.unpublish.at) })
          }}
          <span class="record-schedule__by">{{
            t('panel.records.schedule.by', { name: plannerName(schedule.unpublish.by) })
          }}</span>
        </span>
      </li>
    </ul>
    <p v-else class="record-schedule__empty">{{ t('panel.records.schedule.none') }}</p>
    <AppNotice
      v-for="entry in failures"
      :key="entry.action"
      class="record-schedule__failure"
      tone="danger"
      :icon="TriangleAlert"
      role="alert"
    >
      {{
        t(
          'panel.records.schedule.failed',
          { date: dates.dateTime(entry.failedAt ?? entry.at) },
          entry.action === 'publish' ? 1 : 2,
        )
      }}
      {{ failureText(entry) }}
    </AppNotice>
    <div v-if="canPublish" class="record-schedule__actions">
      <AppButton variant="secondary" :disabled="disabled" @click="edit">
        <AppIcon :icon="CalendarClock" />
        {{ t(planned ? 'panel.records.schedule.change' : 'panel.records.schedule.plan') }}
      </AppButton>
      <AppButton
        v-if="planned"
        variant="ghost"
        :busy="busy === 'cancel'"
        :disabled="disabled"
        @click="cancel"
      >
        {{ t('panel.records.schedule.cancel') }}
      </AppButton>
    </div>

    <AppDialog
      v-model:open="open"
      width="s"
      :title="t('panel.records.schedule.dialogTitle')"
      :locked="busy === 'save'"
    >
      <form class="record-schedule__form" novalidate @submit.prevent="save">
        <p class="record-schedule__hint">
          {{ t('panel.records.schedule.dialogIntro', { zone: timeZone }) }}
        </p>
        <p v-if="message" class="record-schedule__error" role="alert">{{ message }}</p>
        <FormField
          v-for="key in ['publishAt', 'unpublishAt'] as const"
          :id="`schedule-${key}`"
          :key="key"
          :label="t(`panel.records.schedule.${key}`)"
          :error="fieldError(key, errorWords)"
        >
          <template #default="{ describedBy }">
            <span class="record-schedule__time">
              <input
                :id="`schedule-${key}`"
                v-model="form[key]"
                type="datetime-local"
                :aria-describedby="describedBy"
                :aria-invalid="fieldError(key) !== undefined"
              />
              <AppTooltip v-if="form[key]" :text="t('panel.records.schedule.clear')">
                <AppButton
                  variant="ghost"
                  size="icon"
                  :aria-label="`${t('panel.records.schedule.clear')}: ${t(`panel.records.schedule.${key}`)}`"
                  @click="form[key] = ''"
                >
                  <AppIcon :icon="X" />
                </AppButton>
              </AppTooltip>
            </span>
          </template>
        </FormField>
        <p class="record-schedule__hint">{{ t('panel.records.schedule.lateNote') }}</p>
        <footer class="record-schedule__footer">
          <AppButton variant="secondary" :disabled="busy === 'save'" @click="open = false">
            {{ t('panel.common.cancel') }}
          </AppButton>
          <AppButton type="submit" :busy="busy === 'save'">
            {{ t('panel.records.schedule.save') }}
          </AppButton>
        </footer>
      </form>
    </AppDialog>
  </section>
</template>

<style lang="scss" scoped>
.record-schedule {
  display: grid;
  gap: var(--space-xs);

  // As the side panel's other section titles.
  &__title {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    color: var(--color-faint);
  }

  &__entries {
    display: grid;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__entry {
    display: flex;
    gap: var(--space-xs);
    align-items: flex-start;
    font-size: var(--text-s);
  }

  &__icon {
    flex: none;
    margin-top: 0.15rem;
    color: var(--color-accent);
  }

  &__by {
    display: block;
    color: var(--color-muted);
  }

  &__empty,
  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }

  &__form {
    display: grid;
    gap: var(--space-s);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__time {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
  }

  &__footer {
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
  }
}
</style>
