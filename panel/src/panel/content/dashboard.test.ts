import { describe, expect, it } from 'vitest'
import { firstName, partOfDay, quickCreate, statusShares, type ModelSummary } from './dashboard'

describe('statusShares', () => {
  it('splits records by status in percent', () => {
    expect(statusShares({ total: 4, draft: 1, published: 2, changed: 1 })).toEqual({
      published: 50,
      changed: 25,
      draft: 25,
    })
    expect(statusShares({ total: 0, draft: 0, published: 0, changed: 0 })).toEqual({
      published: 0,
      changed: 0,
      draft: 0,
    })
  })
})

describe('partOfDay', () => {
  it.each([
    ['2026-11-16T04:59:00Z', 'evening'],
    ['2026-11-16T05:00:00Z', 'morning'],
    ['2026-11-16T11:59:00Z', 'morning'],
    ['2026-11-16T12:00:00Z', 'afternoon'],
    ['2026-11-16T17:59:00Z', 'afternoon'],
    ['2026-11-16T18:00:00Z', 'evening'],
  ])('greets at %s UTC with good %s', (moment, expected) => {
    expect(partOfDay(new Date(moment), 'UTC')).toBe(expected)
  })

  it("reads the hour in the person's time zone", () => {
    const moment = new Date('2026-11-16T10:00:00Z')

    expect(partOfDay(moment, 'Europe/Madrid')).toBe('morning')
    expect(partOfDay(moment, 'Asia/Tokyo')).toBe('evening')
    expect(partOfDay(moment, 'America/New_York')).toBe('morning')
    expect(partOfDay(moment, 'Pacific/Honolulu')).toBe('evening')
  })
})

describe('firstName', () => {
  it('takes the first word of a name', () => {
    expect(firstName('  Ada   Lovelace ')).toBe('Ada')
    expect(firstName('Grace')).toBe('Grace')
  })
})

describe('quickCreate', () => {
  const model = (apiKey: string, total: number, kind: ModelSummary['kind'] = 'collection') => ({
    id: apiKey,
    apiKey,
    label: apiKey,
    kind,
    records: { total, draft: total, published: 0, changed: 0 },
    record: null,
  })

  it('offers the collections with most records, in schema order on a tie', () => {
    const models = [
      model('pages', 2),
      model('home', 1, 'singleton'),
      model('news', 9),
      model('events', 2),
      model('notes', 0),
    ]

    expect(quickCreate(models).map((item) => item.apiKey)).toEqual(['news', 'pages', 'events'])
  })

  it('offers empty collections and no singletons', () => {
    expect(
      quickCreate([model('home', 1, 'singleton'), model('notes', 0)]).map((item) => item.apiKey),
    ).toEqual(['notes'])
  })
})
