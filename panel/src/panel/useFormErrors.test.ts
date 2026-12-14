import { describe, expect, it } from 'vitest'
import { ApiError } from '../shared/api'
import { useFormErrors } from './useFormErrors'

describe('useFormErrors', () => {
  it('places field errors and announces that fields the form does not show need attention', () => {
    const form = useFormErrors()

    form.capture(new ApiError(422, { apiKey: 'taken', 'settings.foo': 'whatever' }))

    expect(form.fieldError('apiKey')).toBe('This name is already used.')
    expect(form.fieldError('settings.foo')).toBe('This value is not valid.')
    expect(form.fieldError('label')).toBeUndefined()
    expect(form.fieldError('apiKey', { taken: 'This email is already used.' })).toBe(
      'This email is already used.',
    )
    expect(form.message.value).toBe('Some fields need attention.')
  })

  it('needs no message when every error sits next to its field', () => {
    const listed = useFormErrors(['apiKey', 'label'])
    listed.capture(new ApiError(422, { apiKey: 'taken', label: 'required' }))
    expect(listed.message.value).toBe('')

    const tested = useFormErrors((key) => key.startsWith('settings.'))
    tested.capture(new ApiError(422, { 'settings.min': 'invalid' }))
    expect(tested.message.value).toBe('')
  })

  it('announces an error the form cannot place among placed ones', () => {
    const form = useFormErrors(['label'])

    form.capture(new ApiError(422, { label: 'required', 'settings.foo': 'invalid' }))

    expect(form.message.value).toBe('Some fields need attention.')
  })

  it('asks to wait after too many failed attempts', () => {
    const form = useFormErrors()

    form.capture(new ApiError(429))

    expect(form.message.value).toBe('Too many failed attempts. Try again in a few minutes.')
  })

  it('says that nothing can be saved during an update or a restore', () => {
    const form = useFormErrors()

    form.capture(new ApiError(503, {}, 'maintenance'))

    expect(form.message.value).toContain('Nothing can be saved right now')
  })

  it('shows errors found before asking the server', () => {
    const form = useFormErrors(['data.ca'])

    form.report({ 'data.ca': 'invalid_json' })

    expect(form.fieldError('data.ca')).toBe('This is not valid JSON. Fix it to save the record.')
    expect(form.message.value).toBe('')
  })

  it('explains a denied operation by its reason', () => {
    const form = useFormErrors()

    form.capture(new ApiError(403, {}, 'schema_locked'))

    expect(form.message.value).toContain('structure of this installation is locked')
  })

  it('says when the server stopped before answering', () => {
    const form = useFormErrors()

    form.capture(new ApiError(500, {}, null, {}, false))
    expect(form.message.value).toContain('PHP stopped before answering')

    form.capture(new ApiError(500))
    expect(form.message.value).toBe('Something went wrong. Try again.')
  })

  it('falls back to a generic message', () => {
    const form = useFormErrors()

    form.capture(new TypeError('offline'))
    expect(form.message.value).toBe('Something went wrong. Try again.')

    form.clear()
    expect(form.message.value).toBe('')
  })
})
