import { describe, expect, it } from 'vitest'
import { createInstancePrivilegeMethods } from '@/entities/privileges/instance-privilege-methods'
import { PRIVILEGES as P } from '@/entities/privileges/privileges'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import {
  ADVANCED_HOSTING_SECTIONS,
  type AdvancedHostingSource,
  hiddenHostingSectionRedirect,
  HOSTING_SECTION_DEFINITIONS,
  isAdvancedHostingSectionVisible,
} from './advanced-hosting-sections'

// The privilege methods are the real ones: they read `privileges` through `this`, as on the resource.
/** What the panel offers inside a project (`capabilities.hosting_sections`): every section, or none. */
const OFFERED = ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers']
const NONE: string[] = []

function source (privileges: string[], isContainer = false): AdvancedHostingSource {
  return { ...createInstancePrivilegeMethods('wordpress'), privileges, isContainer } as unknown as AdvancedHostingSource
}

describe('HOSTING_SECTION_DEFINITIONS', () => {
  it('keeps the legacy order and the title keys', () => {
    expect(HOSTING_SECTION_DEFINITIONS.map(s => s.key)).toEqual(['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'])
    expect(HOSTING_SECTION_DEFINITIONS.find(s => s.key === 'ftp')?.titleKey).toBe('heading.hosting.ftp.title')
  })

  it('shows databases with either the MySQL or the phpMyAdmin SSO privilege', () => {
    const databases = HOSTING_SECTION_DEFINITIONS.find(s => s.key === 'databases')
    expect(databases?.visible(source([P.MANAGE_MYSQL]))).toBe(true)
    expect(databases?.visible(source([P.PHPMYADMIN_SSO]))).toBe(true)
    expect(databases?.visible(source([]))).toBe(false)
  })
})

describe('ADVANCED_HOSTING_SECTIONS', () => {
  it('holds only the shipped sections', () => {
    expect(ADVANCED_HOSTING_SECTIONS.map(s => s.key)).toEqual(['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers'])
  })
})

describe('isAdvancedHostingSectionVisible', () => {
  it('is true for a shipped section with the privilege where the panel offers it', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FTP]), OFFERED, 'ftp')).toBe(true)
  })

  it('is false where the panel does not offer it', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FTP]), NONE, 'ftp')).toBe(false)
  })

  it('is false without the privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([]), OFFERED, 'ftp')).toBe(false)
  })

  it('shows databases where the panel offers it, with MANAGE_MYSQL or PHPMYADMIN_SSO alone, not without both or where the panel does not offer it', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_MYSQL]), OFFERED, 'databases')).toBe(true)
    expect(isAdvancedHostingSectionVisible(source([P.PHPMYADMIN_SSO]), OFFERED, 'databases')).toBe(true)
    expect(isAdvancedHostingSectionVisible(source([]), OFFERED, 'databases')).toBe(false)
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_MYSQL, P.PHPMYADMIN_SSO]), NONE, 'databases')).toBe(false)
  })

  it('is false for a section not shipped yet, even with its privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FTP]), OFFERED, 'unknown')).toBe(false)
  })
})

describe('isAdvancedHostingSectionVisible file-manager', () => {
  it('is true only where the panel offers it, with the file manager privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FILE_MANAGER]), OFFERED, 'file-manager')).toBe(true)
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FILE_MANAGER]), NONE, 'file-manager')).toBe(false)
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_FTP]), OFFERED, 'file-manager')).toBe(false)
  })
})

describe('cron section', () => {
  it('is visible where the panel offers it, with the cron privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_CRON]), OFFERED, 'cron')).toBe(true)
  })

  it('is hidden where the panel does not offer it and without the privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_CRON]), NONE, 'cron')).toBe(false)
    expect(isAdvancedHostingSectionVisible(source([]), OFFERED, 'cron')).toBe(false)
  })

  it('redirects a hidden cron section to Details and keeps a visible one', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/cron', '7', 'cron', source([]), OFFERED)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/cron', '7', 'cron', source([P.MANAGE_CRON]), OFFERED)).toBeNull()
  })
})

describe('isAdvancedHostingSectionVisible: sftp', () => {
  it('is true where the panel offers it, with manage_sftp and false without it', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_SFTP]), OFFERED, 'sftp')).toBe(true)
    expect(isAdvancedHostingSectionVisible(source([]), OFFERED, 'sftp')).toBe(false)
  })
})

describe('domains section', () => {
  it('is visible where the panel offers it, with the manage_domains privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_DOMAINS]), OFFERED, 'domains')).toBe(true)
  })

  it('is hidden where the panel does not offer it or without the privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_DOMAINS]), NONE, 'domains')).toBe(false)
    expect(isAdvancedHostingSectionVisible(source([]), OFFERED, 'domains')).toBe(false)
  })

  it('redirects a hidden domains section to Details and keeps a visible one', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/domains', '7', 'domains', source([]), OFFERED)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/domains', '7', 'domains', source([P.MANAGE_DOMAINS]), NONE)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/domains', '7', 'domains', source([P.MANAGE_DOMAINS]), OFFERED)).toBeNull()
  })
})

describe('containers section', () => {
  it('is visible where the panel offers it, with the privilege and isContainer', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_CONTAINERS], true), OFFERED, 'containers')).toBe(true)
  })

  it('is hidden with only the privilege', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_CONTAINERS], false), OFFERED, 'containers')).toBe(false)
  })

  it('is hidden with only isContainer', () => {
    expect(isAdvancedHostingSectionVisible(source([], true), OFFERED, 'containers')).toBe(false)
  })

  it('is hidden where the panel does not offer it', () => {
    expect(isAdvancedHostingSectionVisible(source([P.MANAGE_CONTAINERS], true), NONE, 'containers')).toBe(false)
  })

  it('redirects a hidden containers section to Details under /projects and /instances', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/containers', '7', 'containers', source([]), OFFERED)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/instances/7/advanced/containers', '7', 'containers', source([P.MANAGE_CONTAINERS]), OFFERED)).toBe('/instances/7/advanced/details')
  })
})

describe('hiddenHostingSectionRedirect', () => {
  it('redirects a hidden section to Details under /projects', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/ftp', '7', 'ftp', source([]), OFFERED)).toBe('/projects/7/advanced/details')
  })

  it('redirects a hidden section to Details under /instances', () => {
    expect(hiddenHostingSectionRedirect('/instances/7/advanced/ftp', '7', 'ftp', source([]), OFFERED)).toBe('/instances/7/advanced/details')
  })

  it('redirects a hidden databases section to Details', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/databases', '7', 'databases', source([]), OFFERED)).toBe('/projects/7/advanced/details')
  })

  it('redirects where the panel does not offer it', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/ftp', '7', 'ftp', source([P.MANAGE_FTP]), NONE)).toBe('/projects/7/advanced/details')
  })

  it('does not redirect a visible section', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/ftp', '7', 'ftp', source([P.MANAGE_FTP]), OFFERED)).toBeNull()
  })

  it('redirects a hidden file-manager section to Details', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/file-manager', '7', 'file-manager', source([]), OFFERED)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/file-manager', '7', 'file-manager', source([P.MANAGE_FILE_MANAGER]), NONE)).toBe('/projects/7/advanced/details')
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/file-manager', '7', 'file-manager', source([P.MANAGE_FILE_MANAGER]), OFFERED)).toBeNull()
  })

  it('does not redirect a route without a section', () => {
    expect(hiddenHostingSectionRedirect('/projects/7/advanced/details', '7', undefined, source([]), OFFERED)).toBeNull()
  })
})

// The panel names the sections a project may list (`capabilities.hosting_sections`): every edition's backend sends them all, so the
// project keeps its hosting sections everywhere; a section the panel leaves out is hidden whatever the privileges.
describe('the sections the panel offers', () => {
  const all = source([P.MANAGE_FILE_MANAGER, P.MANAGE_DOMAINS, P.MANAGE_FTP, P.MANAGE_SFTP, P.MANAGE_MYSQL, P.MANAGE_CRON, P.MANAGE_CONTAINERS], true)

  it.each(['single-server-community', 'single-server-pro', 'single-server-business', 'multi-server-business'])('shows every section in every edition: %s', edition => {
    const offered = editionApp(edition).capabilities.hosting_sections
    expect(OFFERED.filter(key => !isAdvancedHostingSectionVisible(all, offered, key))).toEqual([])
  })

  it('shows only the sections the panel lists', () => {
    expect(isAdvancedHostingSectionVisible(all, ['ftp', 'containers'], 'ftp')).toBe(true)
    expect(isAdvancedHostingSectionVisible(all, ['ftp', 'containers'], 'containers')).toBe(true)
    expect(isAdvancedHostingSectionVisible(all, ['ftp', 'containers'], 'cron')).toBe(false)
    expect(isAdvancedHostingSectionVisible(all, ['ftp', 'containers'], 'file-manager')).toBe(false)
  })
})
