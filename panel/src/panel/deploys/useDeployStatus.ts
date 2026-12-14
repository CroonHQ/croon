import { readonly, shallowRef } from 'vue'
import { operation } from '../../shared/api'
import type { DeployStatus } from './deploys'

const deploys = shallowRef<DeployStatus[]>([])

/**
 * Where the site's deploys stand (`deploys.status`), shared by the top
 * bar's "Deploy site" button and the Deploys tab, which refreshes it
 * after every change so the button appears and disappears with them. Only
 * for people who may run deploys: the server refuses anyone else.
 */
export function useDeployStatus() {
  /** Loads the deploys again; on failure keeps what it showed. */
  async function refresh(): Promise<void> {
    try {
      deploys.value = (await operation<{ deploys: DeployStatus[] }>('deploys.status')).deploys
    } catch {
      // The button keeps its last state until the next refresh.
    }
  }

  /** Forgets them, when nobody who may run deploys is signed in. */
  function clear(): void {
    deploys.value = []
  }

  return { deploys: readonly(deploys), refresh, clear }
}
