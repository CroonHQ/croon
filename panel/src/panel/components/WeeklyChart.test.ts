import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createApp, h, nextTick, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import type { ChartSeries, WeekCounts } from '../content/weeklyChart'
import WeeklyChart from './WeeklyChart.vue'

const orders: ChartSeries = {
  label: 'Orders',
  count: (value) => (value === 1 ? '1 order' : `${value} orders`),
}
const refunds: ChartSeries = {
  label: 'Refunds',
  count: (value) => (value === 1 ? '1 refund' : `${value} refunds`),
}
const weeks: WeekCounts[] = [
  { start: '2026-11-16', counts: [3, 1] },
  { start: '2026-11-23', counts: [0, 0] },
  { start: '2026-11-30', counts: [4, 0] },
]

let app: App | undefined
let root: HTMLElement

interface Props {
  series: ChartSeries[]
  weeks: WeekCounts[]
  summary?: (totals: readonly string[]) => string
  caption?: string
  emptyText?: string
}

async function mount(props: Props): Promise<void> {
  root = document.createElement('div')
  app = createApp({ render: () => h(WeeklyChart, props) })
  app.use(i18n)
  app.mount(root)
  await nextTick()
}

function texts(selector: string): string[] {
  return [...root.querySelectorAll(selector)].map((element) =>
    (element.textContent ?? '').replace(/\s+/g, ' ').trim(),
  )
}

describe('WeeklyChart', () => {
  beforeEach(() => {
    vi.stubGlobal(
      'ResizeObserver',
      class {
        observe(): void {}
        disconnect(): void {}
      },
    )
  })

  afterEach(() => {
    app?.unmount()
    app = undefined
    vi.unstubAllGlobals()
  })

  it('shows each series in the legend with its total, and a pair of bars a week', async () => {
    await mount({ series: [orders, refunds], weeks })

    expect(texts('.weekly-chart__legend .weekly-chart__key')).toEqual(['Orders 7', 'Refunds 1'])
    expect(root.querySelectorAll('.weekly-chart__bar--first')).toHaveLength(2)
    expect(root.querySelectorAll('.weekly-chart__bar--second')).toHaveLength(1)
    expect(root.querySelector('.weekly-chart__empty')).toBeNull()
  })

  it('names the picture, the weeks, and the table from the series', async () => {
    await mount({ series: [orders, refunds], weeks })

    expect(root.querySelector('svg')?.getAttribute('aria-label')).toBe(
      'Bar chart by week: 7 orders and 1 refund.',
    )
    expect(root.querySelector('[role="group"]')?.getAttribute('aria-label')).toBe(
      'Weeks of the chart',
    )
    const labels = [...root.querySelectorAll('.weekly-chart__week')].map((button) =>
      button.getAttribute('aria-label'),
    )
    expect(labels).toHaveLength(3)
    expect(labels[0]).toMatch(/^Week of .+: 3 orders, 1 refund$/)
    expect(texts('caption')).toEqual(['Numbers per week'])
    expect(texts('thead th')).toEqual(['Week of', 'Orders', 'Refunds'])
    expect(texts('tbody tr:first-child td')).toEqual(['3', '1'])
  })

  it('takes its own summary and caption', async () => {
    await mount({
      series: [orders, refunds],
      weeks,
      summary: ([sold, returned]) => `Sales: ${sold}; ${returned} back.`,
      caption: 'Orders per week',
    })

    expect(root.querySelector('svg')?.getAttribute('aria-label')).toBe(
      'Sales: 7 orders; 1 refund back.',
    )
    expect(texts('caption')).toEqual(['Orders per week'])
  })

  it('draws a single series with one bar a week', async () => {
    await mount({
      series: [orders],
      weeks: weeks.map((week) => ({ ...week, counts: week.counts.slice(0, 1) })),
    })

    expect(texts('.weekly-chart__legend .weekly-chart__key')).toEqual(['Orders 7'])
    expect(root.querySelectorAll('.weekly-chart__bar')).toHaveLength(2)
    expect(root.querySelectorAll('.weekly-chart__bar--second')).toHaveLength(0)
    expect(texts('thead th')).toEqual(['Week of', 'Orders'])
    expect(root.querySelector('.weekly-chart__week')?.getAttribute('aria-label')).toMatch(
      /: 3 orders$/,
    )
  })

  it('says when nothing happened, in its own words or the default ones', async () => {
    const quiet = weeks.map((week) => ({ ...week, counts: [0, 0] }))

    await mount({ series: [orders, refunds], weeks: quiet })
    expect(texts('.weekly-chart__empty')).toEqual(['Nothing in these weeks.'])
    expect(root.querySelectorAll('.weekly-chart__bar')).toHaveLength(0)
    app?.unmount()

    await mount({ series: [orders, refunds], weeks: quiet, emptyText: 'No orders yet.' })
    expect(texts('.weekly-chart__empty')).toEqual(['No orders yet.'])
  })
})
