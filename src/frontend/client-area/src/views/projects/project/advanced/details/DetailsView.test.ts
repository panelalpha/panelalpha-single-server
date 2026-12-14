import type { VueWrapper } from '@vue/test-utils'
import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import i18next from 'i18next'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getServerMetricsCurrent } from '@/views/hosting/hosting.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import DetailsView from './DetailsView.vue'

// The redeploy modals do HTTP on open; these tests only check which one is mounted and opened after a limits Save.
const redeploy = vi.hoisted(() => ({ git: vi.fn(), files: vi.fn() }))

vi.mock('@/views/projects/project/general/modals/GitRedeployModal.vue', async () => {
  const { defineComponent } = await import('vue')
  return {
    default: defineComponent({
      name: 'GitRedeployModal',
      emits: ['reload-instance'],
      setup (_props, { expose }) {
        expose({ open: redeploy.git })
        return () => null
      },
    }),
  }
})

vi.mock('@/views/projects/project/general/modals/FilesUploadVersionModal.vue', async () => {
  const { defineComponent } = await import('vue')
  return {
    default: defineComponent({
      name: 'FilesUploadVersionModal',
      emits: ['reload-instance'],
      setup (_props, { expose }) {
        expose({ open: redeploy.files })
        return () => null
      },
    }),
  }
})

vi.mock('@/entities/project/ui/ProjectLimitsModal.vue', async () => {
  const { defineComponent } = await import('vue')
  return {
    default: defineComponent({ name: 'ProjectLimitsModal', emits: ['saved'], setup: () => () => null }),
  }
})

vi.mock('@/views/projects/project/instance.api', () => ({
  getInstallationDetails: vi.fn(),
}))

vi.mock('@/views/hosting/hosting.api', () => ({
  getServerMetricsCurrent: vi.fn(),
}))

interface Options {
  config?: boolean
  container?: boolean
  source?: 'git' | 'files' | null
  redeploy?: boolean
  manageLimits?: boolean
}

function makeInstance ({ config = false, container = true, source = 'git', redeploy: canRedeploy = true, manageLimits = true }: Options = {}): InstanceResource {
  return {
    id: 7,
    title: 'Site',
    type: container ? 'custom' : 'wordpress',
    isContainer: container,
    staging: false,
    screenshot_url: null,
    resources: {
      usage: null,
      disk: null,
      limits: { memory_limit: 2048, cpu_limit: 1, disk_space_limit: 10_240, inodes_limit: -1, device_read_bps: -1, device_write_bps: -1 },
      ceilings: { memory_limit: null, cpu_limit: null, disk_space_limit: null, inodes_limit: null, device_read_bps: null, device_write_bps: null },
    },
    hasGitSource: () => source === 'git',
    hasFilesSource: () => source === 'files',
    hasRedeployPrivilege: () => canRedeploy,
    hasManageLimitsPrivilege: () => manageLimits,
    hasManageConfigPrivilege: () => config,
    hasViewInstallationDetailsPrivilege: () => false,
  } as unknown as InstanceResource
}

// Renders only the card's Limits row, for the tests of its link.
const LIMITS_ROW_CARD = { template: '<div><slot name="limits" /></div>' }

// Renders only the card's site name slot, for the rename field.
const SITE_NAME_CARD = { template: '<div><slot name="site-name" /></div>' }

async function mountView (instance: InstanceResource, singleServer = false, edition?: string, card?: object): Promise<VueWrapper> {
  const pinia = createPinia()
  setActivePinia(pinia)
  const app = editionApp(edition ?? (singleServer ? 'single-server-pro' : 'multi-server-business'))
  useSessionStore().home = { app: { ...app, single_server: { active: singleServer } }, user: { services: [] } } as never
  const wrapper = await mountKit(DetailsView, {
    props: { instance },
    global: {
      plugins: [pinia],
      stubs: { SiteDetailsCard: card ?? (edition ? LIMITS_ROW_CARD : true), ProjectUsageCards: true, InstallationDetailsCard: true, InstanceCardImgNotAvailable: true },
    },
  })
  await flushPromises()
  return wrapper
}

async function saveLimits (wrapper: VueWrapper, needsRebuild = true): Promise<void> {
  wrapper.findComponent({ name: 'ProjectLimitsModal' }).vm.$emit('saved', needsRebuild)
  await flushPromises()
}

function byTestId (wrapper: VueWrapper, id: string) {
  return wrapper.find(`[data-testid="${id}"]`)
}

const NOTE = 'project-limits-rebuild-note'
const REDEPLOY = 'project-limits-redeploy'

describe('DetailsView after a limits Save', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('shows no rebuild note before a Save', async () => {
    const wrapper = await mountView(makeInstance())

    expect(byTestId(wrapper, NOTE).exists()).toBe(false)
  })

  it('shows the note with Redeploy now for a git container project, which opens the git redeploy modal', async () => {
    const wrapper = await mountView(makeInstance({ source: 'git' }))
    await saveLimits(wrapper)

    expect(byTestId(wrapper, NOTE).text()).toContain('heading.instance.advanced.projectLimits.rebuildNote')
    expect(wrapper.findComponent({ name: 'FilesUploadVersionModal' }).exists()).toBe(false)
    await byTestId(wrapper, REDEPLOY).trigger('click')
    expect(redeploy.git).toHaveBeenCalledOnce()
    expect(redeploy.files).not.toHaveBeenCalled()
  })

  it('opens the files upload modal for a files container project', async () => {
    const wrapper = await mountView(makeInstance({ source: 'files' }))
    await saveLimits(wrapper)

    expect(wrapper.findComponent({ name: 'GitRedeployModal' }).exists()).toBe(false)
    await byTestId(wrapper, REDEPLOY).trigger('click')
    expect(redeploy.files).toHaveBeenCalledOnce()
    expect(redeploy.git).not.toHaveBeenCalled()
  })

  it('shows no Redeploy now without the redeploy privilege', async () => {
    const wrapper = await mountView(makeInstance({ redeploy: false }))
    await saveLimits(wrapper)

    expect(byTestId(wrapper, NOTE).exists()).toBe(true)
    expect(byTestId(wrapper, REDEPLOY).exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'GitRedeployModal' }).exists()).toBe(false)
  })

  it('shows no note when the save changed no limit that needs a rebuild', async () => {
    const wrapper = await mountView(makeInstance())
    await saveLimits(wrapper, false)

    expect(byTestId(wrapper, 'project-limits-rebuild-note').exists()).toBe(false)
  })

  it('keeps the note after a later save that needs no rebuild', async () => {
    const wrapper = await mountView(makeInstance())
    await saveLimits(wrapper, true)
    await saveLimits(wrapper, false)

    expect(byTestId(wrapper, NOTE).exists()).toBe(true)
  })

  it('closes the note', async () => {
    const wrapper = await mountView(makeInstance())
    await saveLimits(wrapper)

    await byTestId(wrapper, 'project-limits-rebuild-note-close').trigger('click')
    expect(byTestId(wrapper, NOTE).exists()).toBe(false)
  })
})

describe('DetailsView server size for the usage rings', () => {
  const GB = 1024 * 1024 * 1024

  function unlimitedDisk (): InstanceResource {
    const instance = makeInstance()
    instance.resources = {
      ...instance.resources!,
      disk: { total_bytes: GB, limit_bytes: -1, measured_at: null },
    }
    return instance
  }

  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('passes the server size to the cards on a single server when a ring has no limit', async () => {
    vi.mocked(getServerMetricsCurrent).mockResolvedValue({ ram_total: 4 * 1024 * 1024, disk_total: 100 * GB } as never)
    const wrapper = await mountView(unlimitedDisk(), true)

    expect(getServerMetricsCurrent).toHaveBeenCalledOnce()
    expect(wrapper.findComponent({ name: 'ProjectUsageCards' }).props('server')).toEqual({ memoryBytes: 4 * GB, diskBytes: 100 * GB })
  })

  it('does not ask for the server size when every ring has a limit', async () => {
    await mountView(makeInstance(), true)

    expect(getServerMetricsCurrent).not.toHaveBeenCalled()
  })

  it('does not ask for the server size outside a single server, where the metrics do not exist', async () => {
    const wrapper = await mountView(unlimitedDisk(), false)

    expect(getServerMetricsCurrent).not.toHaveBeenCalled()
    expect(wrapper.findComponent({ name: 'ProjectUsageCards' }).props('server')).toBeNull()
  })

  it('keeps the bare amount without an error alert when the metrics fail', async () => {
    vi.mocked(getServerMetricsCurrent).mockRejectedValue(new Error('down'))
    const wrapper = await mountView(unlimitedDisk(), true)

    expect(wrapper.findComponent({ name: 'ProjectUsageCards' }).props('server')).toBeNull()
  })
})

describe('DetailsView site language row', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  function languageRow (wrapper: VueWrapper): unknown {
    return wrapper.findComponent({ name: 'SiteDetailsCard' }).props('languageRow')
  }

  it('shows the row for a WordPress project with the config privilege', async () => {
    expect(languageRow(await mountView(makeInstance({ container: false, config: true })))).toBe(true)
  })

  it('hides the row without the config privilege', async () => {
    expect(languageRow(await mountView(makeInstance({ container: false, config: false })))).toBe(false)
  })

  it('hides the row for a project that is not WordPress', async () => {
    expect(languageRow(await mountView(makeInstance({ container: true, config: true })))).toBe(false)
  })
})

// `general.manage_limits` is the server's answer: Community's owner has it, a client of a panel with an Admin Area never does.
describe('DetailsView Limits link', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('offers Manage, and the editable modal, to a user who may change the limits (Community)', async () => {
    const wrapper = await mountView(makeInstance(), true, 'single-server-community')

    expect(byTestId(wrapper, 'project-limits-summary').text()).toBe('2 GB RAM · 1 core CPU · 10 GB disk')
    expect(byTestId(wrapper, 'project-limits-manage').text()).toBe('heading.instance.advanced.siteDetails.card.site.limits.manage')
    expect(wrapper.findComponent({ name: 'ProjectLimitsModal' }).vm.$attrs['read-only']).toBe(false)
  })

  it('shows no Limits row and mounts no limits modal for a client of a paid panel (Pro)', async () => {
    const wrapper = await mountView(makeInstance({ manageLimits: false }), true)

    expect(wrapper.findComponent({ name: 'SiteDetailsCard' }).props('limitsRow')).toBe(false)
    expect(wrapper.findComponent({ name: 'ProjectLimitsModal' }).exists()).toBe(false)
  })
})

describe('DetailsView resources of a project without containers', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('shows the RAM, CPU and disk cards for a container project', async () => {
    const wrapper = await mountView(makeInstance())

    expect(wrapper.findComponent({ name: 'ProjectUsageCards' }).exists()).toBe(true)
  })

  it('shows no RAM, CPU and disk cards for a WordPress project', async () => {
    const wrapper = await mountView(makeInstance({ container: false }))

    expect(wrapper.findComponent({ name: 'ProjectUsageCards' }).exists()).toBe(false)
  })

  it('shows no Limits row and mounts no limits or redeploy modal for a WordPress project', async () => {
    const wrapper = await mountView(makeInstance({ container: false }))

    expect(wrapper.findComponent({ name: 'SiteDetailsCard' }).props('limitsRow')).toBe(false)
    expect(wrapper.findComponent({ name: 'ProjectLimitsModal' }).exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'GitRedeployModal' }).exists()).toBe(false)
  })

  it('does not ask for the server size for a WordPress project', async () => {
    const instance = makeInstance({ container: false })
    instance.resources = { ...instance.resources!, disk: { total_bytes: 1024, limit_bytes: -1, measured_at: null } }
    await mountView(instance, true)

    expect(getServerMetricsCurrent).not.toHaveBeenCalled()
  })
})

// base#411: the rename field's message named the field "Site Name"; it renames the project.
describe('DetailsView rename field', () => {
  it('names the project in the message for a name longer than 25 characters', async () => {
    const instance = { ...makeInstance(), hasUpdateSiteNamePrivilege: () => true } as unknown as InstanceResource
    const wrapper = await mountView(instance, true, 'single-server-community', SITE_NAME_CARD)
    i18next.addResource('en', 'translation', 'form.validation.maxLength', '{{field}} | {{length}}')

    const rules = wrapper.findComponent({ name: 'EditableHeader' }).props('rules') as ((v: unknown) => true | string)[]
    expect(rules.map(rule => rule('x'.repeat(26)))).toContain('form.label.projectName | 25')
    expect(rules.map(rule => rule('x'.repeat(25)))).toEqual([true, true])
  })
})
