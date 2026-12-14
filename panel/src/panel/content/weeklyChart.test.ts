import { describe, expect, it } from 'vitest'
import { CHART, chartTicks, weeklyChart } from './weeklyChart'

describe('chartTicks', () => {
  it.each([
    [0, [0, 1, 2, 3]],
    [3, [0, 1, 2, 3]],
    [4, [0, 2, 4]],
    [7, [0, 5, 10]],
    [12, [0, 5, 10, 15]],
    [25, [0, 10, 20, 30]],
    [31, [0, 20, 40]],
    [480, [0, 200, 400, 600]],
  ])('gives round gridlines up to %i', (max, expected) => {
    expect(chartTicks(max)).toEqual(expected)
  })
})

describe('weeklyChart', () => {
  const weeks = [
    { start: '2026-11-02', counts: [4, 0] },
    { start: '2026-11-09', counts: [0, 0] },
    { start: '2026-11-16', counts: [2, 1] },
  ]
  const baseline = CHART.height - CHART.bottom

  it('scales bars to the last gridline and leaves zero counts out', () => {
    const chart = weeklyChart(weeks, 2, 632)

    expect(chart.baseline).toBe(baseline)
    expect(chart.ticks.map((tick) => tick.value)).toEqual([0, 2, 4])
    expect(chart.ticks[0]?.y).toBe(baseline)
    expect(chart.ticks[2]?.y).toBe(CHART.top)
    expect(chart.weeks[0]?.bars).toMatchObject([{ series: 0, value: 4, y: CHART.top }])
    expect(chart.weeks[1]?.bars).toEqual([])
    expect(chart.weeks[2]?.bars.map((bar) => bar.series)).toEqual([0, 1])
    expect(chart.weeks[2]?.bars[0]?.y).toBe((baseline + CHART.top) / 2)
  })

  it('splits the width after the axis into one slot per week, bars centred', () => {
    const chart = weeklyChart(weeks, 2, 632)

    expect(chart.weeks.map((week) => week.x)).toEqual([CHART.left, 232, 432])
    expect(chart.weeks[0]?.width).toBe(200)
    expect(chart.weeks[0]?.center).toBe(132)
    expect(chart.weeks[0]?.bars[0]?.path).toBe(
      `M119,${baseline}V16A4,4 0 0 1 123,12H127A4,4 0 0 1 131,16V${baseline}Z`,
    )
  })

  it('keeps small counts visible and labels as many weeks as fit, the current one always', () => {
    const many = Array.from({ length: 12 }, (_, index) => ({
      start: `2026-09-${String(index + 1).padStart(2, '0')}`,
      counts: [index === 0 ? 1 : 1000, 0],
    }))
    const narrow = weeklyChart(many, 2, 332)

    expect(baseline - (narrow.weeks[0]?.bars[0]?.y ?? 0)).toBe(2)
    expect(narrow.weeks.filter((week) => week.labelled)).toHaveLength(4)
    expect(narrow.weeks.at(-1)?.labelled).toBe(true)
    expect(narrow.weeks.at(-1)?.label).toEqual({ x: 332, anchor: 'end' })
    expect(narrow.weeks[8]?.label).toEqual({ x: 244.5, anchor: 'middle' })
    expect(weeklyChart(many, 2, 1000).weeks.every((week) => week.labelled)).toBe(true)
  })

  it('centres the one bar of a single series in its slot', () => {
    const chart = weeklyChart([{ start: '2026-11-02', counts: [4] }], 1, 232)

    expect(chart.weeks[0]?.center).toBe(132)
    expect(chart.weeks[0]?.bars).toMatchObject([{ series: 0, value: 4, y: CHART.top }])
    expect(chart.weeks[0]?.bars[0]?.path).toBe(
      `M126,${baseline}V16A4,4 0 0 1 130,12H134A4,4 0 0 1 138,16V${baseline}Z`,
    )
  })
})
