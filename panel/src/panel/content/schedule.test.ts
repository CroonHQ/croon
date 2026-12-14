import { describe, expect, it } from 'vitest'
import {
  failedEntries,
  NO_SCHEDULE,
  scheduleForm,
  scheduleInput,
  type RecordSchedule,
  type ScheduleEntry,
} from './schedule'

const publish: ScheduleEntry = {
  action: 'publish',
  at: '2026-12-01T09:00:00Z',
  by: null,
  failedAt: null,
  failure: null,
}
const planned: RecordSchedule = { publish, unpublish: null }

describe('schedule', () => {
  it('shows planned times in the person’s time zone', () => {
    expect(scheduleForm(planned, 'Europe/Madrid')).toEqual({
      publishAt: '2026-12-01T10:00',
      unpublishAt: '',
    })
  })

  it('sends only the times that changed, in UTC, and null for those cleared', () => {
    expect(
      scheduleInput({ publishAt: '2026-12-01T10:00', unpublishAt: '' }, planned, 'Europe/Madrid'),
    ).toEqual({})
    expect(
      scheduleInput({ publishAt: '', unpublishAt: '2026-12-05T18:30' }, planned, 'Europe/Madrid'),
    ).toEqual({ publishAt: null, unpublishAt: '2026-12-05T17:30:00Z' })
    expect(scheduleInput({ publishAt: 'soon', unpublishAt: '' }, NO_SCHEDULE, 'UTC')).toBeNull()
  })

  it('plans a failed schedule again at the same time', () => {
    const failed: RecordSchedule = {
      publish: { ...publish, failedAt: '2026-12-01T09:00:10Z', failure: { reason: 'invalid' } },
      unpublish: null,
    }

    expect(
      scheduleInput({ publishAt: '2026-12-01T09:00', unpublishAt: '' }, failed, 'UTC'),
    ).toEqual({ publishAt: '2026-12-01T09:00:00Z' })
    expect(failedEntries(failed)).toHaveLength(1)
    expect(failedEntries(planned)).toEqual([])
  })
})
