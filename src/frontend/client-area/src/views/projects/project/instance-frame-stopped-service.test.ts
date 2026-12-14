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
})
