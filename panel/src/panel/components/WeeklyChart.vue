<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRovingFocus } from '../../shared/rovingFocus'
import { CHART, weeklyChart, type ChartSeries, type WeekCounts } from '../content/weeklyChart'
import { useDateFormat } from '../preferences/usePreferences'

/**
 * A bar chart of one or two numbers per week (records created and
 * published on the dashboard, or an extension's orders and refunds), drawn
 * in plain SVG at the width of its card: round gridlines with their
 * values, week dates as often as they fit, and a week's bars side by side,
 * or a short tick on the baseline when nothing happened. The picture is
 * one image for screen readers, named with the totals; the weeks over it
 * are one Tab stop (arrow keys move between them) and show their numbers
 * in a tooltip on hover, focus, or tap; and a table repeats every number.
 */
const props = defineProps<{
  /** One or two series; each week's `counts` are in this order. */
  series: readonly ChartSeries[]
  /** The weeks from oldest to the current one, which takes the first Tab. */
  weeks: readonly WeekCounts[]
  /** The picture's accessible name from each series' total said in words; "Bar chart by week: …" by default. */
  summary?: (totals: readonly string[]) => string
  /** The hidden table's caption; "Numbers per week" by default. */
  caption?: string
  /** Shown over the plot when every count is zero. */
  emptyText?: string
}>()

const { t, locale } = useI18n()
const dates = useDateFormat()
const roving = useRovingFocus('horizontal')
const frame = useTemplateRef('frame')
/** The card's inner width in pixels; 600 until it is measured. */
const width = ref(600)
const active = ref<number | null>(null)
let observer: ResizeObserver | undefined

const chart = computed(() => weeklyChart(props.weeks, props.series.length, width.value))
const numbers = computed(() => new Intl.NumberFormat(locale.value))
const totals = computed(() =>
  props.series.map((_, index) =>
    props.weeks.reduce((sum, week) => sum + (week.counts[index] ?? 0), 0),
  ),
)
const summary = computed(() => {
  const words = props.series.map((series, index) => series.count(totals.value[index] ?? 0))

  return props.summary
    ? props.summary(words)
    : t('panel.chart.summary', {
        counts: new Intl.ListFormat(locale.value, { type: 'conjunction' }).format(words),
      })
})
/** The empty chart's message, centred over the plot. */
const emptyStyle = { top: 0, left: `${CHART.left}px`, height: `${CHART.height - CHART.bottom}px` }
const empty = computed(() => totals.value.every((total) => total === 0))
const tip = computed(() => {
  const week = active.value === null ? undefined : chart.value.weeks[active.value]

  if (!week) return null

  const top = Math.min(chart.value.baseline, ...week.bars.map((bar) => bar.y))
  // Kept inside the card: a tooltip is about 10 rem wide.
  const left = Math.min(Math.max(week.center, 84), width.value - 84)

  return { week, style: { left: `${left}px`, top: `${top - 10}px` } }
})

/** The modifier that gives a series its colour. */
function tone(index: number): string {
  return index === 0 ? 'first' : 'second'
}

function weekSummary(week: WeekCounts): string {
  return t('panel.chart.weekSummary', {
    date: dates.shortDate(week.start),
    counts: props.series.map((series, index) => series.count(week.counts[index] ?? 0)).join(', '),
  })
}

function focusWeek(index: number): void {
  roving.focused(index)
  active.value = index
}

// The current week is where Tab lands first.
watch(
  () => props.weeks.length,
  (count) => roving.focused(Math.max(0, count - 1)),
  { immediate: true },
)

onMounted(() => {
  observer = new ResizeObserver(([entry]) => {
    if (entry) width.value = Math.round(entry.contentRect.width)
  })

  if (frame.value) observer.observe(frame.value)
})

onBeforeUnmount(() => observer?.disconnect())
</script>

<template>
  <figure class="weekly-chart">
    <figcaption class="weekly-chart__legend">
      <span
        v-for="(item, index) in series"
        :key="index"
        class="weekly-chart__key"
        :class="`weekly-chart__key--${tone(index)}`"
      >
        {{ item.label }}
        <strong class="weekly-chart__total">{{ numbers.format(totals[index] ?? 0) }}</strong>
      </span>
    </figcaption>

    <div ref="frame" class="weekly-chart__frame" @mouseleave="active = null">
      <svg
        class="weekly-chart__svg"
        :width="width"
        :height="CHART.height"
        :viewBox="`0 0 ${width} ${CHART.height}`"
        role="img"
        :aria-label="summary"
      >
        <g class="weekly-chart__grid">
          <template v-for="tick in chart.ticks" :key="tick.value">
            <line
              :class="{ 'weekly-chart__baseline': tick.value === 0 }"
              :x1="CHART.left"
              :x2="width"
              :y1="tick.y"
              :y2="tick.y"
            />
            <text class="weekly-chart__value" :x="CHART.left - 8" :y="tick.y" dy="0.32em">
              {{ numbers.format(tick.value) }}
            </text>
          </template>
        </g>
        <g v-for="(week, index) in chart.weeks" :key="week.start">
          <rect
            v-if="active === index"
            class="weekly-chart__highlight"
            :x="week.x + 2"
            :y="CHART.top - 4"
            :width="Math.max(0, week.width - 4)"
            :height="chart.baseline - CHART.top + 4"
            rx="4"
          />
          <line
            v-if="week.bars.length === 0"
            class="weekly-chart__tick"
            :x1="week.center - 6"
            :x2="week.center + 6"
            :y1="chart.baseline - 1"
            :y2="chart.baseline - 1"
          />
          <path
            v-for="bar in week.bars"
            :key="bar.series"
            class="weekly-chart__bar"
            :class="`weekly-chart__bar--${tone(bar.series)}`"
            :d="bar.path"
          />
          <text
            v-if="week.labelled"
            class="weekly-chart__date"
            :class="{ 'weekly-chart__date--current': index === chart.weeks.length - 1 }"
            :x="week.label.x"
            :y="CHART.height - 8"
            :text-anchor="week.label.anchor"
          >
            {{ dates.shortDate(week.start) }}
          </text>
        </g>
      </svg>

      <p v-if="empty" class="weekly-chart__empty" :style="emptyStyle">
        {{ emptyText ?? t('panel.chart.empty') }}
      </p>

      <div
        class="weekly-chart__weeks"
        role="group"
        :aria-label="t('panel.chart.weeks')"
        @keydown="roving.onKeydown"
      >
        <button
          v-for="(week, index) in chart.weeks"
          :key="week.start"
          class="weekly-chart__week"
          type="button"
          data-roving
          :tabindex="roving.tabindex(index)"
          :aria-label="weekSummary(week)"
          :style="{ left: `${week.x}px`, width: `${week.width}px` }"
          @focus="focusWeek(index)"
          @blur="active = null"
          @mouseenter="active = index"
          @click="focusWeek(index)"
        />
      </div>

      <div v-if="tip" class="weekly-chart__tip" :style="tip.style" aria-hidden="true">
        <span class="weekly-chart__tip-title">{{
          t('panel.chart.weekOf', { date: dates.shortDate(tip.week.start) })
        }}</span>
        <span
          v-for="(item, index) in series"
          :key="index"
          class="weekly-chart__key weekly-chart__tip-row"
          :class="`weekly-chart__key--${tone(index)}`"
        >
          {{ item.label }}
          <strong>{{ numbers.format(tip.week.counts[index] ?? 0) }}</strong>
        </span>
      </div>
    </div>

    <table class="visually-hidden">
      <caption>
        {{
          caption ?? t('panel.chart.caption')
        }}
      </caption>
      <thead>
        <tr>
          <th scope="col">{{ t('panel.chart.weekColumn') }}</th>
          <th v-for="(item, index) in series" :key="index" scope="col">{{ item.label }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="week in weeks" :key="week.start">
          <th scope="row">{{ dates.calendarDate(week.start) }}</th>
          <td v-for="(_, index) in series" :key="index">{{ week.counts[index] ?? 0 }}</td>
        </tr>
      </tbody>
    </table>
  </figure>
</template>

<style lang="scss" scoped>
.weekly-chart {
  display: grid;
  gap: var(--space-s);
  min-width: 0;
  margin: 0;

  &__legend {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-m);
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__key {
    display: inline-flex;
    gap: 0.375rem;
    align-items: center;

    &::before {
      flex: none;
      width: 0.5rem;
      height: 0.5rem;
      border-radius: 2px;
      content: '';
    }

    &--first::before {
      background: var(--color-chart-created);
    }

    &--second::before {
      background: var(--color-chart-published);
    }
  }

  &__total {
    font-weight: 600;
    color: var(--color-text);
    font-variant-numeric: tabular-nums;
  }

  &__frame {
    position: relative;
    min-width: 0;
  }

  &__svg {
    display: block;
    overflow: visible;
  }

  &__grid line {
    stroke: var(--color-border);
    stroke-width: 1;
    shape-rendering: crispedges;
  }

  &__grid &__baseline {
    stroke: var(--color-border-strong);
  }

  &__value,
  &__date {
    font-size: var(--text-2xs);
    fill: var(--color-faint);
    font-variant-numeric: tabular-nums;
  }

  &__value {
    text-anchor: end;
  }

  &__date {
    &--current {
      font-weight: 500;
      fill: var(--color-muted);
    }
  }

  &__highlight {
    fill: var(--color-hover);
  }

  &__tick {
    stroke: var(--color-border-strong);
    stroke-width: 2;
    stroke-linecap: round;
  }

  &__bar {
    &--first {
      fill: var(--color-chart-created);
    }

    &--second {
      fill: var(--color-chart-published);
    }
  }

  &__empty {
    position: absolute;
    right: 0;
    display: grid;
    place-items: center;
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
    text-align: center;
    pointer-events: none;
  }

  &__weeks {
    position: absolute;
    inset: 0;
  }

  &__week {
    position: absolute;
    top: 0;
    height: 100%;
    padding: 0;
    background: none;
    border: 0;
    border-radius: var(--radius);
    cursor: default;

    &:focus-visible {
      outline-offset: -2px;
    }
  }

  &__tip {
    position: absolute;
    z-index: 1;
    display: grid;
    gap: 0.125rem;
    min-width: 9rem;
    padding: var(--space-xs) var(--space-s);
    font-size: var(--text-xs);
    color: var(--color-muted);
    white-space: nowrap;
    pointer-events: none;
    background: var(--color-surface-raised);
    border-radius: var(--radius-m);
    box-shadow: var(--shadow-overlay);
    transform: translate(-50%, -100%);

    strong {
      margin-left: auto;
      padding-left: var(--space-m);
      font-weight: 600;
      color: var(--color-text);
      font-variant-numeric: tabular-nums;
    }
  }

  &__tip-title {
    margin-bottom: 0.125rem;
    font-weight: 600;
    color: var(--color-text);
  }

  &__tip-row {
    display: flex;
  }
}
</style>
