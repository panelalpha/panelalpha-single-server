import { describe, expect, it } from 'vitest'
import { resolveFrameRedirect } from './instance-frame'

// A suspended or cancelled service suspends its projects too, so such a project is never active: the service's alert must
// still say why the project page is left.
describe('resolveFrameRedirect for a project of a stopped service', () => {
  it('leaves a project of a suspended service with the suspended alert', () => {
    expect(resolveFrameRedirect({ isActive: false, service_status: 'suspended', diagnostic_mode: null }, '/projects')).toEqual({
      path: '/projects',
      alertKey: 'message.serviceSuspended',
    })
  })

  it('leaves a project of a cancelled service with the cancelled alert', () => {
    expect(resolveFrameRedirect({ isActive: false, service_status: 'cancelled', diagnostic_mode: null }, '/instances')).toEqual({
      path: '/instances',
      alertKey: 'message.serviceCancelled',
    })
  })

  it('still leaves an inactive project of a running service without an alert', () => {
    expect(resolveFrameRedirect({ isActive: false, service_status: 'active', diagnostic_mode: null }, '/projects')).toEqual({ path: '/projects' })
  })

  // A staging copy that failed is not active either, but its page says why and offers its Try again.
  it('lets the page of a failed staging copy render', () => {
    expect(resolveFrameRedirect({ isActive: false, failed: true, staging: true, service_status: 'active', diagnostic_mode: null }, '/projects')).toBeNull()
  })

  it('still leaves a failed live project', () => {
    expect(resolveFrameRedirect({ isActive: false, failed: true, staging: false, service_status: 'active', diagnostic_mode: null }, '/projects')).toEqual({ path: '/projects' })
  })
})
