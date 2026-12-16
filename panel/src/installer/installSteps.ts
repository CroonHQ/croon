import type { InstallStatus } from './types'

/** The steps a person goes through, in order; the restore and the end come after. */
export type FormStep = 'requirements' | 'database' | 'package' | 'account'

/** Every step of the form, in order. */
const FORM_STEPS: readonly FormStep[] = ['requirements', 'database', 'package', 'account']

/**
 * The steps of the form for this server. The starting point (`package`) is
 * left out when `schema/` already holds a project and no package waits:
 * the files decide what the installation starts with, so there is nothing
 * to choose. With both, the step stays to say that one must go.
 */
export function installSteps(
  status: Pick<InstallStatus, 'project' | 'packageCount'> | null,
): FormStep[] {
  const decided = status?.project != null && status.packageCount === 0

  return FORM_STEPS.filter((step) => step !== 'package' || !decided)
}

/**
 * The step after `from` (or before it) among `steps`, counted in the
 * form's full order, so a step that has just left the list (a package
 * removed while its step is open) still has a next one; undefined at the
 * ends.
 */
export function nextStep(
  steps: readonly FormStep[],
  from: FormStep,
  direction: 1 | -1,
): FormStep | undefined {
  const place = FORM_STEPS.indexOf(from)
  const ahead = direction === 1 ? FORM_STEPS.slice(place + 1) : FORM_STEPS.slice(0, place).reverse()

  return ahead.find((step) => steps.includes(step))
}

/** Whether `schema/` holds a project and a package waits: the install cannot go on until one of them goes. */
export function projectAndPackage(
  status: Pick<InstallStatus, 'project' | 'packageCount'> | null,
): boolean {
  return status?.project != null && status.packageCount > 0
}
