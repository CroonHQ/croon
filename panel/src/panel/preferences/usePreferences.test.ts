import { afterEach, describe, expect, it, vi } from 'vitest'
import { operation } from '../../shared/api'
import { i18n, setLocale } from '../../shared/i18n'
import {
  browserTimeZone,
  displayTimeZone,
  isTimeZone,
  usePreferences,
  type PreferenceChanges,
} from './usePreferences'

vi.mock('../../shared/api', () => ({ operation: vi.fn() }))

const stored = (language: string | null) => ({
  preferences: {
    theme: 'system',
    language,
    dateFormat: 'system',
    clock24: null,
    timeZone: 'Europe/Madrid',
    listColumns: {},
  },
})

describe('displayTimeZone', () => {
  it('uses the chosen time zone', () => {
    expect(displayTimeZone('Europe/Madrid')).toBe('Europe/Madrid')
  })

  it("falls back to the browser's when none is chosen or the browser does not know it", () => {
    expect(isTimeZone('Factory')).toBe(false)
    expect(displayTimeZone('Factory')).toBe(browserTimeZone())
    expect(displayTimeZone('Mars/Olympus_Mons')).toBe(browserTimeZone())
    expect(displayTimeZone(null)).toBe(browserTimeZone())
  })
})

describe('the panel language', () => {
  afterEach(() => {
    usePreferences().reset()
    setLocale('en')
    vi.mocked(operation).mockReset()
  })

  it("shows the person's language once their preferences load", async () => {
    vi.mocked(operation).mockResolvedValueOnce(stored('ca'))
    await usePreferences().load()

    expect(i18n.global.locale.value).toBe('ca')
  })

  it('keeps the language shown while the preference is unset', async () => {
    setLocale('es')
    vi.mocked(operation).mockResolvedValueOnce(stored(null))
    await usePreferences().load()

    expect(i18n.global.locale.value).toBe('es')
  })

  it('shows a new language at once, and the one before when the server refuses it', async () => {
    vi.mocked(operation).mockResolvedValueOnce(stored(null))
    await usePreferences().load()

    let refuse: (error: Error) => void = () => undefined
    vi.mocked(operation).mockReturnValueOnce(new Promise((_, reject) => (refuse = reject)))
    const saving = usePreferences().update({ language: 'ca' })

    expect(i18n.global.locale.value).toBe('ca')
    refuse(new Error('refused'))
    await expect(saving).rejects.toThrow('refused')
    expect(i18n.global.locale.value).toBe('en')
  })
})

describe('overlapping changes', () => {
  afterEach(() => {
    usePreferences().reset()
    setLocale('en')
    vi.mocked(operation).mockReset()
  })

  /**
   * A server that saves each change as it arrives and answers when the test
   * says, with what it held once that change was saved; it refuses (and
   * does not save) any date format.
   */
  async function server() {
    vi.mocked(operation).mockResolvedValueOnce(stored(null))
    await usePreferences().load()

    let state = stored(null).preferences
    const answers: { answer: () => void }[] = []

    vi.mocked(operation).mockImplementation((_name, input) => {
      const changes = input as PreferenceChanges

      const refused = changes.dateFormat !== undefined

      if (!refused) state = { ...state, ...changes } as typeof state
      const answered = state

      return new Promise((resolve, reject) => {
        answers.push({
          answer: () =>
            refused ? reject(new Error('refused')) : resolve({ preferences: answered }),
        })
      })
    })

    return answers
  }

  it('keeps the latest choice when the answers come back in reverse order', async () => {
    const answers = await server()
    const { preferences, update } = usePreferences()

    const first = update({ theme: 'dark' })
    const second = update({ theme: 'light' })

    // Answer the newest request first, then the older ones, as they arrive.
    while (answers.length > 0) {
      answers.pop()?.answer()
      await new Promise((resolve) => setTimeout(resolve))
      expect(preferences.value.theme).toBe('light')
    }

    await Promise.all([first, second])
    expect(preferences.value.theme).toBe('light')
  })

  it('undoes only a refused change, keeping one made meanwhile', async () => {
    const answers = await server()
    const { preferences, update } = usePreferences()

    const first = update({ dateFormat: 'ymd' })
    const second = update({ theme: 'dark' })

    answers.shift()?.answer()
    await expect(first).rejects.toThrow('refused')

    expect(preferences.value.dateFormat).toBe('system')
    expect(preferences.value.theme).toBe('dark')

    await vi.waitFor(() => expect(answers).toHaveLength(1))
    answers.shift()?.answer()
    await second
    expect(preferences.value.theme).toBe('dark')
    expect(preferences.value.dateFormat).toBe('system')
  })
})
