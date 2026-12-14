/** The numbers of one week: its first day, and a count for each of the chart's series, in their order. */
export interface WeekCounts {
  /** The week's first day, as a date or date-time string. */
  start: string
  counts: readonly number[]
}

/** One series of the chart, drawn in the panel's first or second chart colour. */
export interface ChartSeries {
  /** Its name in the legend, the tooltip, and the table's header. */
  label: string
  /** A count of it in words, for screen readers, e.g. "3 orders" (pluralised by the caller). */
  count: (value: number) => string
}

/** The chart's fixed sizes, in pixels: its height, the margins for the axes, and the bars. */
export const CHART = {
  height: 200,
  top: 12,
  bottom: 28,
  left: 32,
  /** Widest bar, so a wide card leaves air between weeks. */
  barMax: 12,
  /** Between the bars of one week. */
  pairGap: 2,
  radius: 4,
  /** Least room for a week's date on the x-axis; narrower weeks label every second or third. */
  labelSpacing: 52,
}

/**
 * The values of the y-axis gridlines, from 0: three or four of them, a
 * whole step of 1, 2, or 5 times a power of ten apart, the last at or
 * above `max`. An empty chart still shows 0 to 3.
 */
export function chartTicks(max: number): number[] {
  const raw = Math.max(max, 3) / 3
  const power = 10 ** Math.floor(Math.log10(raw))
  const step = Math.max(1, ([1, 2, 5, 10].find((factor) => factor * power >= raw) ?? 10) * power)
  const count = Math.ceil(Math.max(max, 3) / step)

  return Array.from({ length: count + 1 }, (_, index) => index * step)
}

/** A bar of the weekly chart, as an SVG path rounded at its top. */
export interface ChartBar {
  /** The position of its series, from 0. */
  series: number
  value: number
  y: number
  path: string
}

/** A week of the chart: its slot, its bars (none for zero), and whether its date is labelled. */
export interface ChartWeek extends WeekCounts {
  x: number
  width: number
  center: number
  labelled: boolean
  /** Where its date is written: centred below it, or ending at the chart's edge for the last week when weeks are narrow. */
  label: { x: number; anchor: 'middle' | 'end' }
  bars: ChartBar[]
}

export interface ChartLayout {
  ticks: { value: number; y: number }[]
  weeks: ChartWeek[]
  baseline: number
}

const round = (value: number): number => Math.round(value * 100) / 100

/** A bar from the baseline up to `y`, its top corners rounded. */
function barPath(x: number, y: number, width: number, baseline: number): string {
  const r = round(Math.min(CHART.radius, width / 2, baseline - y))
  const [left, right, top] = [round(x), round(x + width), round(y)]

  return `M${left},${baseline}V${round(top + r)}A${r},${r} 0 0 1 ${round(left + r)},${top}H${round(right - r)}A${r},${r} 0 0 1 ${right},${round(top + r)}V${baseline}Z`
}

/**
 * The weekly chart of `series` series laid out for a width in pixels:
 * gridlines, then each week's slot with its bars side by side, centred and
 * scaled to the last gridline. A count above zero is at least 2 px tall,
 * so it never disappears. Week dates are labelled as often as they fit,
 * counting back from the current week, which is always labelled.
 */
export function weeklyChart(
  weeks: readonly WeekCounts[],
  series: number,
  width: number,
): ChartLayout {
  const baseline = CHART.height - CHART.bottom
  const plot = baseline - CHART.top
  const ticks = chartTicks(Math.max(0, ...weeks.flatMap((week) => week.counts)))
  const top = ticks.at(-1) ?? 1
  const slot = weeks.length === 0 ? 0 : Math.max(0, width - CHART.left) / weeks.length
  const gaps = (series - 1) * CHART.pairGap
  const barWidth = Math.min(CHART.barMax, Math.max(2, (slot * 0.56 - gaps) / series))
  const every = slot === 0 ? 1 : Math.ceil(CHART.labelSpacing / slot)
  const heightOf = (value: number): number => (value === 0 ? 0 : Math.max(2, (value / top) * plot))

  return {
    baseline,
    ticks: ticks.map((value) => ({ value, y: round(baseline - (value / top) * plot) })),
    weeks: weeks.map((week, index) => {
      const x = CHART.left + index * slot
      const center = x + slot / 2
      const start = center - (series * barWidth + gaps) / 2

      return {
        ...week,
        x: round(x),
        width: round(slot),
        center: round(center),
        labelled: (weeks.length - 1 - index) % every === 0,
        label:
          index === weeks.length - 1 && slot < CHART.labelSpacing
            ? { x: round(x + slot), anchor: 'end' }
            : { x: round(center), anchor: 'middle' },
        bars: Array.from({ length: series }, (_, position) => {
          const value = week.counts[position] ?? 0
          const y = baseline - heightOf(value)

          return {
            series: position,
            value,
            y: round(y),
            path: barPath(start + position * (barWidth + CHART.pairGap), y, barWidth, baseline),
          }
        }).filter((bar) => bar.value > 0),
      }
    }),
  }
}
