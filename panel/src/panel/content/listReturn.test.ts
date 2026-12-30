import { beforeEach, describe, expect, it } from 'vitest'
import { followList, listRoute, menuListRoute } from './listReturn'

const filtered = { 'filter[status][is]': 'published', sort: '-price' }
const list = (model: string, query = {}) => ({ name: 'records', params: { model }, query })
const record = (model: string) => ({ name: 'record', params: { model, id: '1' }, query: {} })
const elsewhere = { name: 'dashboard', params: {}, query: {} }

describe('going back to a record list', () => {
  beforeEach(() => followList(elsewhere))

  it('returns to the list as it was left, through any records opened since', () => {
    followList(list('works', filtered))
    followList(record('works'))
    followList(record('clients'))
    followList({ name: 'record-new', params: { model: 'works' }, query: {} })

    expect(listRoute('works')).toEqual(list('works', filtered))
    expect(listRoute('clients')).toEqual(list('clients'))
  })

  it('remembers the latest state of the list, cleared filters included', () => {
    followList(list('works', filtered))
    followList(list('works'))

    expect(listRoute('works')).toEqual(list('works'))
  })

  it('forgets the lists on any other screen', () => {
    followList(list('works', filtered))
    followList(elsewhere)

    expect(listRoute('works')).toEqual(list('works'))
  })

  it('leads from the sidebar to the list as left only from the model’s own records', () => {
    const whole = { name: 'records', params: { model: 'works' } }

    followList(list('works', filtered))

    expect(menuListRoute('works', record('works'))).toEqual(list('works', filtered))
    expect(menuListRoute('works', record('clients'))).toEqual(whole)
    expect(menuListRoute('works', list('works', filtered))).toEqual(whole)
  })
})
