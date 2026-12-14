import { shallowRef } from 'vue'
import type { ModuleFailure } from './loadModules'

/**
 * The panel modules that did not load when the panel started, for Settings ›
 * Updates to show next to the state of Pro.
 */
export const moduleFailures = shallowRef<readonly ModuleFailure[]>([])
