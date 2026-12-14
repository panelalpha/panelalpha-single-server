import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import DatabasesView from '@/views/hosting/databases/DatabasesView.vue'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import AdvancedDatabasesView from './AdvancedDatabasesView.vue'

vi.mock('@/views/hosting/databases/databases.api', () => ({
  listDatabases: vi.fn().mockResolvedValue({ data: [], meta: { usage: false } }),
  listUsers: vi.fn().mockResolvedValue({ data: [], meta: { usage: false } }),
  createDatabase: vi.fn(),
  renameDatabase: vi.fn(),
  deleteDatabase: vi.fn(),
  listDatabasesCached: vi.fn().mockResolvedValue([]),
  getServerInfo: vi.fn().mockResolvedValue({}),
  createUser: vi.fn(),
  updateUser: vi.fn(),
  deleteUser: vi.fn(),
  getPrivileges: vi.fn(),
  updatePrivileges: vi.fn(),
}))

vi.mock('@/entities/sso/phpmyadmin-sso.api', () => ({
  getPhpMyAdminSsoUrl: vi.fn(),
  getPhpMyAdminPreviewSsoUrl: vi.fn(),
  listPhpMyAdminDatabases: vi.fn(),
}))

function makeInstance (): InstanceResource {
  return {
    id: 9,
    service_id: 5,
    hostingId: 77,
    hostingServerType: 'cpanel',
    hostingAccountDetails: { homedir: '/home/shop', mysql_db_prefix: 'shop_' },
    diagnostic_mode: false,
    privileges: ['hosting.manage_mysql'],
    hasManageConfigPrivilege: () => false,
    hasManageFileManagerPrivilege: () => false,
  } as unknown as InstanceResource
}

describe('AdvancedDatabasesView', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  async function mountWith (overrides: Record<string, unknown>, edition = 'multi-server-business') {
    const pinia = createPinia()
    setActivePinia(pinia)
    useSessionStore().home = { app: editionApp(edition) } as never
    const wrapper = await mountKit(AdvancedDatabasesView, {
      props: { instance: { ...makeInstance(), type: 'wordpress', isContainer: false, domain: 'shop.example', hasManageConfigPrivilege: () => true, hasManageFileManagerPrivilege: () => true, ...overrides } as unknown as InstanceResource },
      global: { plugins: [pinia] },
    })
    await flushPromises()
    return wrapper
  }

  it('lets a WordPress project on PHP hosting import SQL into its domain folder when the user has the config and file manager privileges', async () => {
    const wrapper = await mountWith({})

    expect(wrapper.findComponent(DatabasesView).props('importSqlFolder')).toBe('shop.example')
    wrapper.unmount()
  })

  it.each([
    ['a container project', { isContainer: true }],
    ['a project that is not WordPress', { type: 'custom' }],
    ['no config privilege', { hasManageConfigPrivilege: () => false }],
    ['no file manager privilege', { hasManageFileManagerPrivilege: () => false }],
    ['no main domain', { domain: undefined }],
  ])('does not offer the SQL import for %s', async (_name, overrides) => {
    const wrapper = await mountWith(overrides)

    expect(wrapper.findComponent(DatabasesView).props('importSqlFolder')).toBeNull()
    wrapper.unmount()
  })

  it('renders DatabasesView in the project variant with the service built from the instance', async () => {
    const wrapper = await mountKit(AdvancedDatabasesView, { props: { instance: makeInstance() }, global: { plugins: [createPinia()] } })
    await flushPromises()

    const databases = wrapper.findComponent(DatabasesView)
    expect(databases.exists()).toBe(true)
    expect(databases.props('variant')).toBe('project')
    expect(databases.props('service').server_accounts[0]!.id).toBe(77)
    expect(databases.props('service').server_accounts[0]!.mysql_db_prefix).toBe('shop_')
    wrapper.unmount()
  })
})
