import { api } from '../shared/api'

export interface Health {
  status: 'ok'
  version: string
  /** Whether an update holds sites back (maintenance mode). */
  maintenance: boolean
}

export function fetchHealth(signal?: AbortSignal): Promise<Health> {
  return api<Health>('/health', { signal })
}
