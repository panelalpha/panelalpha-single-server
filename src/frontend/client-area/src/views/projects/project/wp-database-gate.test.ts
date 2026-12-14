import type { InstanceResource } from '@/entities/project/instance-resource'
import { describe, expect, it } from 'vitest'
import { canTransferDatabase } from './wp-database-gate'

const OFFERED = ['file-manager', 'databases']

function instance (overrides: Record<string, unknown> = {}): InstanceResource {
  return {
    type: 'wordpress',
    isContainer: false,
    domain: 'shop.example',
    hasManageConfigPrivilege: () => true,
    hasManageFileManagerPrivilege: () => true,
    ...overrides,
  } as unknown as InstanceResource
}

describe('canTransferDatabase', () => {
  it('allows a WordPress project on PHP hosting with both privileges, the file manager offered and a main domain', () => {
    expect(canTransferDatabase(instance(), OFFERED)).toBe(true)
  })

  it('reads a project without a type as WordPress, like the other WordPress tools', () => {
    expect(canTransferDatabase(instance({ type: undefined }), OFFERED)).toBe(true)
  })

  it('refuses a project that is not WordPress', () => {
    expect(canTransferDatabase(instance({ type: 'custom' }), OFFERED)).toBe(false)
  })

  it('refuses a container project', () => {
    expect(canTransferDatabase(instance({ isContainer: true }), OFFERED)).toBe(false)
  })

  it('refuses a user without the config privilege', () => {
    expect(canTransferDatabase(instance({ hasManageConfigPrivilege: () => false }), OFFERED)).toBe(false)
  })

  it('refuses a user without the file manager privilege', () => {
    expect(canTransferDatabase(instance({ hasManageFileManagerPrivilege: () => false }), OFFERED)).toBe(false)
  })

  it.each([
    ['no main domain', undefined],
    ['an empty main domain', ''],
  ])('refuses a project with %s: there is no folder for the temporary file', (_name, domain) => {
    expect(canTransferDatabase(instance({ domain }), OFFERED)).toBe(false)
  })

  it('refuses when the panel does not offer the file manager section', () => {
    expect(canTransferDatabase(instance(), ['databases'])).toBe(false)
  })
})
