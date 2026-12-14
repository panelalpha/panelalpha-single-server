import { describe, expect, it } from 'vitest'
import { createInstancePrivilegeMethods } from './instance-privilege-methods'
import { checkPrivilege, PRIVILEGES } from './privileges'

describe('checkPrivilege', () => {
  it('treats a missing list as no privileges', () => {
    expect(checkPrivilege(undefined, PRIVILEGES.MANAGE_LABELS)).toBe(false)
    expect(checkPrivilege(null, PRIVILEGES.MANAGE_LABELS)).toBe(false)
    expect(checkPrivilege([PRIVILEGES.MANAGE_LABELS], PRIVILEGES.MANAGE_LABELS)).toBe(true)
  })
})

describe('createInstancePrivilegeMethods', () => {
  const resource = (type: string, privileges: string[], extra: Record<string, unknown> = {}) => ({
    type,
    privileges,
    ...extra,
    ...createInstancePrivilegeMethods(type),
  })

  it('reads this.privileges for every simple method', () => {
    const instance = resource('wordpress', ['general.manage_labels', 'wordpress.update'])
    expect(instance.hasManageLabelsPrivilege()).toBe(true)
    expect(instance.hasWordPressUpdatePrivilege()).toBe(true)
    expect(instance.hasDeleteInstancePrivilege()).toBe(false)
    expect(instance.hasPrivilege('wordpress.update')).toBe(true)
  })

  it('detects any hosting privilege by prefix', () => {
    expect(resource('wordpress', ['hosting.manage_dns']).hasAnyHostingPrivilege()).toBe(true)
    expect(resource('wordpress', ['general.manage_labels']).hasAnyHostingPrivilege()).toBe(false)
  })

  it('gates installation details on the wordpress type', () => {
    expect(resource('wordpress', ['wordpress.view_installation_details']).hasViewInstallationDetailsPrivilege()).toBe(true)
    expect(resource('custom', ['wordpress.view_installation_details']).hasViewInstallationDetailsPrivilege()).toBe(false)
    expect(resource('custom', []).hasInstallationDetails()).toBe(false)
  })

  it('offers no maintenance mode on WP Cloud', () => {
    const privileges = [PRIVILEGES.MANAGE_MAINTENANCE_MODE]
    const onServer = (serverType: string) => ({ type: 'wordpress', privileges, ...createInstancePrivilegeMethods('wordpress', serverType) })
    expect(onServer('wp-cloud').hasManageMaintenanceModePrivilege()).toBe(false)
    expect(onServer('cpanel').hasManageMaintenanceModePrivilege()).toBe(true)
    expect(resource('wordpress', privileges).hasManageMaintenanceModePrivilege()).toBe(true)
  })

  it('keeps the app and lite user privileges apart', () => {
    const instance = resource('wordpress', ['general.manage_users'])
    expect(instance.hasManageUsersPrivilege()).toBe(false)
    expect(instance.hasManageGeneralUsersPrivilege()).toBe(true)
    expect(resource('wordpress', ['wordpress.manage_users']).hasManageWordpressUsersPrivilege()).toBe(true)
  })

  it('isOwner is true only when the project is owned', () => {
    expect(resource('wordpress', [], { owned: true }).isOwner()).toBe(true)
    expect(resource('wordpress', [], { owned: false }).isOwner()).toBe(false)
    expect(resource('wordpress', []).isOwner()).toBe(false)
  })

  // Legacy app `privilegeMethods.js:175-181`: the plan's switch and one card of the page.
  it('gates the Security page on its own privilege and the certificate or indexing one', () => {
    expect(resource('custom', ['wordpress.manage_security', 'hosting.manage_ssl']).hasSecuritySectionPrivilege()).toBe(true)
    expect(resource('wordpress', ['wordpress.manage_security', 'wordpress.manage_search_engine_indexing']).hasSecuritySectionPrivilege()).toBe(true)
    expect(resource('wordpress', ['hosting.manage_ssl', 'wordpress.manage_search_engine_indexing']).hasSecuritySectionPrivilege()).toBe(false)
    expect(resource('wordpress', ['wordpress.manage_security']).hasSecuritySectionPrivilege()).toBe(false)
    expect(resource('wordpress', ['wordpress.manage_security']).hasManageSecurityPrivilege()).toBe(true)
    expect(resource('wordpress', ['general.manage_reporting']).hasManageReportingPrivilege()).toBe(true)
  })

  it('detects the git and files source of a custom project', () => {
    expect(resource('custom', [], { source: { type: 'git' } }).hasGitSource()).toBe(true)
    expect(resource('custom', [], { source: { type: 'files' } }).hasFilesSource()).toBe(true)
    expect(resource('wordpress', [], { source: { type: 'git' } }).hasGitSource()).toBe(false)
  })
})
