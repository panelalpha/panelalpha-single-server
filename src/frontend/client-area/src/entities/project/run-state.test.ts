import { describe, expect, it } from 'vitest'
import { toInstanceResource } from './instance-resource'
import { RUNNING_WITH_ERRORS, runsWithErrors, statusWarnings } from './run-state'

describe('run state', () => {
  it('reads running with errors from display_status, never from status', () => {
    expect(runsWithErrors({ display_status: RUNNING_WITH_ERRORS })).toBe(true)
    expect(runsWithErrors({ display_status: 'active' })).toBe(false)
    expect(runsWithErrors({ display_status: 'suspended' })).toBe(false)
    expect(runsWithErrors({})).toBe(false)
    expect(runsWithErrors(null)).toBe(false)
  })

  it('keeps the warnings of a project that runs with errors, trimmed, and drops the rest', () => {
    expect(statusWarnings({
      display_status: RUNNING_WITH_ERRORS,
      status_warnings: [' The application started but did not answer on any port it publishes. ', '', ' '.repeat(3), 7, null],
    })).toEqual(['The application started but did not answer on any port it publishes.'])
    expect(statusWarnings({ display_status: RUNNING_WITH_ERRORS })).toEqual([])
    expect(statusWarnings({ display_status: 'active', status_warnings: ['stale'] })).toEqual([])
  })

  it('maps onto the instance resource and leaves status as the API sent it', () => {
    const base = { id: 1, url: 'https://a.example.com', status: 'active' }
    const broken = toInstanceResource({ ...base, display_status: RUNNING_WITH_ERRORS, status_warnings: ['Nothing answers.'] })
    expect(broken.runningWithErrors).toBe(true)
    expect(broken.statusWarnings).toEqual(['Nothing answers.'])
    expect(broken.status).toEqual(toInstanceResource(base).status)

    const healthy = toInstanceResource({ ...base, display_status: 'active', status_warnings: [] })
    expect(healthy.runningWithErrors).toBe(false)
    expect(healthy.statusWarnings).toEqual([])

    // A payload without the fields (an older panel) shows the project as before.
    expect(toInstanceResource(base).runningWithErrors).toBe(false)
  })
})
