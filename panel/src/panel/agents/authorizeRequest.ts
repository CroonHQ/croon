import type { LocationQuery } from 'vue-router'

/** What an application asks for at the authorization page, as its address carried it. */
export interface AuthorizeRequest {
  clientId: string
  redirectUri: string
  responseType: string
  codeChallenge: string
  codeChallengeMethod: string
  state?: string
  resource?: string
}

/** Why the server did not accept a request, in the words the page uses. */
export type InvalidReason = 'client' | 'redirect' | 'resource' | 'incomplete'

function first(query: LocationQuery, name: string): string {
  const value = query[name]
  const single = Array.isArray(value) ? value[0] : value

  return typeof single === 'string' ? single : ''
}

/**
 * Reads the request out of the page's query, leaving every value as it came
 * for the server to judge. `state` and `resource` are left out when absent.
 */
export function readAuthorizeRequest(query: LocationQuery): AuthorizeRequest {
  const state = first(query, 'state')
  const resource = first(query, 'resource')

  return {
    clientId: first(query, 'client_id'),
    redirectUri: first(query, 'redirect_uri'),
    responseType: first(query, 'response_type'),
    codeChallenge: first(query, 'code_challenge'),
    codeChallengeMethod: first(query, 'code_challenge_method'),
    ...(state === '' ? {} : { state }),
    ...(resource === '' ? {} : { resource }),
  }
}

/** The sentence to show for the fields the server refused. */
export function invalidReason(errors: Record<string, string>): InvalidReason {
  if ('clientId' in errors) return 'client'
  if ('redirectUri' in errors) return 'redirect'
  if ('resource' in errors) return 'resource'

  return 'incomplete'
}
