import { describe, expect, it } from 'vitest'
import { installSteps, nextStep, projectAndPackage } from './installSteps'

const project = { models: 3, records: 2 }

describe('installSteps', () => {
  it('keeps the starting point for an empty schema folder', () => {
    expect(installSteps({ project: null, packageCount: 0 })).toEqual([
      'requirements',
      'database',
      'package',
      'account',
    ])
    expect(installSteps(null)).toHaveLength(4)
  })

  it('skips the starting point when the schema folder already holds the project', () => {
    expect(installSteps({ project, packageCount: 0 })).toEqual([
      'requirements',
      'database',
      'account',
    ])
  })

  it('keeps the step to explain a project and a package together', () => {
    expect(installSteps({ project, packageCount: 1 })).toContain('package')
    expect(projectAndPackage({ project, packageCount: 1 })).toBe(true)
    expect(projectAndPackage({ project, packageCount: 0 })).toBe(false)
    expect(projectAndPackage({ project: null, packageCount: 2 })).toBe(false)
  })
})

describe('nextStep', () => {
  const skipped = ['requirements', 'database', 'account'] as const

  it('goes forward and back among the steps of this server', () => {
    expect(nextStep(skipped, 'database', 1)).toBe('account')
    expect(nextStep(skipped, 'account', -1)).toBe('database')
    expect(nextStep(skipped, 'account', 1)).toBeUndefined()
    expect(nextStep(skipped, 'requirements', -1)).toBeUndefined()
  })

  it('goes on from a step that has just left the list', () => {
    // The package was removed while its step was open: on to the account, not back to the start.
    expect(nextStep(skipped, 'package', 1)).toBe('account')
    expect(nextStep(skipped, 'package', -1)).toBe('database')
  })
})
