import { describe, expect, it } from 'vitest'
import { invalidReason, readAuthorizeRequest } from './authorizeRequest'

const request = {
  clientId: 'abc',
  redirectUri: 'http://127.0.0.1:8100/admin/',
  responseType: 'code',
  codeChallenge: 'xyz',
  codeChallengeMethod: 'S256',
}

describe('readAuthorizeRequest', () => {
  it('reads the parameters, leaving out state and resource when absent', () => {
    expect(
      readAuthorizeRequest({
        client_id: 'abc',
        redirect_uri: 'http://127.0.0.1:8100/admin/',
        response_type: 'code',
        code_challenge: 'xyz',
        code_challenge_method: 'S256',
      }),
    ).toEqual(request)
  })

  it('keeps state and resource, and the first of a repeated parameter', () => {
    expect(
      readAuthorizeRequest({ client_id: ['a', 'b'], state: 'abc', resource: 'https://x/mcp' }),
    ).toMatchObject({ clientId: 'a', state: 'abc', resource: 'https://x/mcp' })
  })

  it('turns missing or empty parameters into empty strings', () => {
    expect(readAuthorizeRequest({ client_id: null })).toMatchObject({
      clientId: '',
      redirectUri: '',
    })
  })
})

describe('invalidReason', () => {
  it('names the field the server refused', () => {
    expect(invalidReason({ clientId: 'unknown' })).toBe('client')
    expect(invalidReason({ redirectUri: 'mismatch' })).toBe('redirect')
    expect(invalidReason({ resource: 'mismatch' })).toBe('resource')
    expect(invalidReason({ codeChallenge: 'required' })).toBe('incomplete')
    expect(invalidReason({})).toBe('incomplete')
  })
})
