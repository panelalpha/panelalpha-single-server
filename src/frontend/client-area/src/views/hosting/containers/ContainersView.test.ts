import type { Container, ContainerGroup, ProxyRule } from './containers.api'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { clickOverlay, expectLegacyTransition, expectOverlayBeforeCard, openDialogs } from '@/views/hosting/dialog-shell.fixtures'
import { makeService } from '@/views/hosting/hosting.fixtures'
import { listContainerMetrics } from '@/entities/project/project-metrics.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import LogsTableItemSkeletonMobile from '@/shared/ui/skeletons/LogsTableItemSkeletonMobile.vue'
import LogsTableSkeletonItem from '@/shared/ui/skeletons/LogsTableSkeletonItem.vue'
import { iconButtonsSnapshot } from '@/test/icon-buttons'
import { mountKit } from '@/test/mount-kit'
import { containerLogs, createProxyRule, deleteProxyRule, listContainerGroups, listDomains, listProxyRules, projectAction, serviceAction, updateProxyRule } from './containers.api'
import ContainersView from './ContainersView.vue'

vi.mock('./containers.api', () => ({
  listContainerGroups: vi.fn(),
  listProxyRules: vi.fn(),
  projectAction: vi.fn(),
  serviceAction: vi.fn(),
  containerLogs: vi.fn(),
  createProxyRule: vi.fn(),
  deleteProxyRule: vi.fn(),
  updateProxyRule: vi.fn(),
  listDomains: vi.fn(),
}))

vi.mock('@/entities/project/project-metrics.api', () => ({
  listContainerMetrics: vi.fn(),
}))

/** A container as the Engine documents it (the panel passes it through). */
function container (overrides: Partial<Container> = {}): Container {
  return {
    name: 'example-web-1',
    service: 'web',
    status: 'running',
    status_text: 'Up 2 hours (healthy)',
    health: 'healthy',
    image: 'nginx:1.27',
    created_at: '2026-11-24T07:31:56Z',
    exit_code: 0,
    ...overrides,
  }
}

const web = container()
const db = container({ name: 'example-db-1', service: 'db', status: 'exited', status_text: 'Exited (0) 5 minutes ago', health: null, image: 'postgres:16' })
const worker = container({ name: 'example-worker-1', service: 'worker', status: 'restarting', status_text: 'Restarting (1) 3 seconds ago', health: null, image: 'worker:latest', exit_code: 1 })

const exampleGroup: ContainerGroup = { account: { id: 11, username: 'example', domain: 'example.com' }, containers: [web, db, worker] }

function deferred<T> () {
  let resolve!: (value: T) => void
  let reject!: (reason: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

function service (accounts: { id: number, domain: string, ipv4_addresses?: string[] }[] = [{ id: 11, domain: 'example.com' }], privileges = ['hosting.manage_containers']) {
  return makeService({ privileges, server_accounts: accounts })
}

function proxyService (accounts?: { id: number, domain: string, ipv4_addresses?: string[] }[]) {
  return service(accounts, ['hosting.manage_containers', 'hosting.manage_proxy_routing'])
}

function rule (overrides: Partial<ProxyRule> = {}): ProxyRule {
  return {
    id: 1,
    transport: 'http',
    upstream_port: 8080,
    upstream_protocol: 'http',
    listen_port: 80,
    server_name: 'example.com',
    upstream_host: 'example',
    username: 'example',
    ...overrides,
  }
}

// Every mounted view is unmounted in `afterEach`, so a failed assertion leaves no component, interval or overlay behind.
const mounted: VueWrapper[] = []

async function mountContainers (hostingService = service(), attachTo?: Element) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: hostingService }, global: { plugins: [pinia] }, attachTo })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

/** For a test whose subject is the unmount itself (or that mounts twice): unmounts now and takes the wrapper off the `afterEach` list. */
function unmountNow (wrapper: VueWrapper) {
  mounted.splice(mounted.indexOf(wrapper), 1)
  wrapper.unmount()
}

describe('ContainersView', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(listContainerGroups).mockResolvedValue([exampleGroup])
    vi.mocked(listProxyRules).mockResolvedValue([])
  })

  afterEach(() => {
    for (const wrapper of mounted.splice(0)) {
      wrapper.unmount()
    }
    vi.useRealTimers()
  })

  describe('variants', () => {
    async function mountVariant (props: Record<string, unknown>, hostingService = service()) {
      const pinia = createPinia()
      setActivePinia(pinia)
      const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: hostingService, ...props }, global: { plugins: [pinia] } })
      mounted.push(wrapper)
      await flushPromises()
      return wrapper
    }

    it('renders the Advanced page frame in the project variant', async () => {
      const wrapper = await mountVariant({ variant: 'project' })

      expect(wrapper.classes()).toContain('advanced-hosting-page')
      const header = wrapper.find('.page-title.page-title--advanced')
      expect(header.exists()).toBe(true)
      expect(header.find('.page-title__title-box h4.page-title__title[data-testid="containers-title"]').exists()).toBe(true)
      const controls = header.find('.page-title__filter-controls')
      // No Refresh button: the list polls by itself; Actions is the only control.
      expect(controls.find('[data-testid="containers-refresh"]').exists()).toBe(false)
      expect(controls.find('[data-testid="containers-actions-button"]').exists()).toBe(true)
      expect(controls.classes()).not.toContain('justify-end')
      expect(header.find('.title-row').exists()).toBe(false)
    })

    it('keeps the hosting header without the Advanced classes', async () => {
      const wrapper = await mountVariant({})

      expect(wrapper.classes()).not.toContain('advanced-hosting-page')
      expect(wrapper.find('.title-row').exists()).toBe(true)
      expect(wrapper.find('.page-title--advanced').exists()).toBe(false)
      expect(wrapper.find('.page-title__filter-controls').classes()).toContain('justify-end')
    })

    it('loads the groups with the service and project id in the project variant', async () => {
      await mountVariant({ variant: 'project' }, makeService({ id: 5, privileges: ['hosting.manage_containers'], server_accounts: [{ id: 77 }] }))

      expect(listContainerGroups).toHaveBeenCalledWith(5, 77)
    })

    describe('CPU and memory', () => {
      const projectService = () => makeService({ id: 5, privileges: ['hosting.manage_containers'], server_accounts: [{ id: 11 }] })
      const metric = (name: string, cpu: number | null, memory: number | null, limit: number | null) =>
        ({ name, service: null, cpu_percent: cpu, memory_bytes: memory, memory_limit_bytes: limit })

      it('shows the columns and the latest values, matched by container name', async () => {
        vi.mocked(listContainerMetrics).mockResolvedValue([
          metric('example-db-1', 3.25, 512 * 1024 * 1024, null),
          metric('example-web-1', 12.5, 256 * 1024 * 1024, 1024 * 1024 * 1024),
        ])

        const wrapper = await mountVariant({ variant: 'project', instanceId: 9 }, projectService())

        expect(listContainerMetrics).toHaveBeenCalledWith(9)
        const headers = wrapper.findAll('[data-testid="containers-table"] tr.custom-sort .custom-sort__item').map(cell => cell.text())
        expect(headers).toEqual(expect.arrayContaining(['CPU', 'Memory']))
        const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
        // The rows keep the order of the list: web, db, worker.
        expect(rows[0]!.get('[data-testid="containers-cpu"]').text()).toBe('12.5%')
        expect(rows[0]!.get('[data-testid="containers-memory"]').text()).toBe('256 MB of 1 GB')
        expect(rows[1]!.get('[data-testid="containers-cpu"]').text()).toBe('3.3%')
        expect(rows[1]!.get('[data-testid="containers-memory"]').text()).toBe('512 MB')
        // A container the metrics list does not have shows the hyphen.
        expect(rows[2]!.get('[data-testid="containers-cpu"]').text()).toBe('-')
        expect(rows[2]!.get('[data-testid="containers-memory"]').text()).toBe('-')
      })

      it('shows the hyphen and no alert when the metrics call fails', async () => {
        vi.mocked(listContainerMetrics).mockRejectedValue(new Error('boom'))
        const pinia = createPinia()
        setActivePinia(pinia)
        const alerts = useAlertsStore()
        const addAlert = vi.spyOn(alerts, 'addAlert')
        const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: projectService(), variant: 'project', instanceId: 9 }, global: { plugins: [pinia] } })
        mounted.push(wrapper)
        await flushPromises()

        const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
        expect(rows).toHaveLength(3)
        for (const row of rows) {
          expect(row.get('[data-testid="containers-cpu"]').text()).toBe('-')
          expect(row.get('[data-testid="containers-memory"]').text()).toBe('-')
        }
        expect(addAlert).not.toHaveBeenCalled()
        // The list itself still loaded.
        expect(wrapper.text()).toContain('web')
      })

      it('shows the rows while the metrics call still waits, then fills the cells', async () => {
        let answer!: (value: ReturnType<typeof metric>[]) => void
        vi.mocked(listContainerMetrics).mockReturnValue(new Promise(done => {
          answer = done
        }))

        const wrapper = await mountVariant({ variant: 'project', instanceId: 9 }, projectService())

        const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
        expect(rows).toHaveLength(3)
        expect(rows[0]!.get('[data-testid="containers-cpu"]').text()).toBe('-')

        answer([metric('example-web-1', 12.5, null, null)])
        await flushPromises()
        expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')[0]!.get('[data-testid="containers-cpu"]').text()).toBe('12.5%')
      })

      it('asks no metrics in the hosting variant or without a project id', async () => {
        const hosting = await mountVariant({})
        expect(hosting.find('[data-testid="containers-cpu"]').exists()).toBe(false)

        const noId = await mountVariant({ variant: 'project' }, projectService())
        expect(noId.find('[data-testid="containers-cpu"]').exists()).toBe(false)

        expect(listContainerMetrics).not.toHaveBeenCalled()
      })
    })

    describe('scope to the project', () => {
      const own: ContainerGroup = { account: { id: 77, username: 'mine', domain: 'mine.example.com' }, containers: [web] }
      const other: ContainerGroup = { account: { id: 78, username: 'other', domain: 'other.example.com' }, containers: [web] }
      const projectService = () => makeService({ id: 5, privileges: ['hosting.manage_containers'], server_accounts: [{ id: 77 }] })

      it('renders only the group of the project', async () => {
        vi.mocked(listContainerGroups).mockResolvedValue([other, own])

        const wrapper = await mountVariant({ variant: 'project' }, projectService())

        expect(listContainerGroups).toHaveBeenCalledWith(5, 77)
        // `project`: no group header (the lite table has none), one table with the containers of the group of the project.
        expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(0)
        expect(wrapper.findAll('[data-testid="containers-table"]')).toHaveLength(1)
        expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(1)
        expect(wrapper.text()).not.toContain('other.example.com')
      })

      it('shows the empty table when no group matches', async () => {
        vi.mocked(listContainerGroups).mockResolvedValue([other])

        const wrapper = await mountVariant({ variant: 'project' }, projectService())

        expect(wrapper.find('[data-testid="containers-title"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="containers-group"]').exists()).toBe(false)
        expect(wrapper.find('[data-testid="containers-card"]').exists()).toBe(true)
        expect(wrapper.find('[data-testid="containers-table"]').exists()).toBe(true)
        expect(wrapper.text()).toContain('No Containers Found')
        expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
      })

      it('shows the table skeleton instead of the spinner on the first load', async () => {
        const innerWidth = window.innerWidth
        try {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 1440 })
          vi.mocked(listContainerGroups).mockReturnValue(new Promise(() => {}))

          const wrapper = await mountVariant({ variant: 'project' }, projectService())

          expect(wrapper.find('[data-testid="containers-card"]').classes()).toContain('data-table--loading')
          expect(wrapper.findComponent(LogsTableSkeletonItem).exists()).toBe(true)
          expect(wrapper.findComponent(LogsTableItemSkeletonMobile).exists()).toBe(false)
          expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
          expect(wrapper.text()).not.toContain('No Containers Found')
        } finally {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
        }
      })

      it('shows the mobile skeleton rows below the large breakpoint', async () => {
        const innerWidth = window.innerWidth
        try {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 500 })
          vi.mocked(listContainerGroups).mockReturnValue(new Promise(() => {}))

          const wrapper = await mountVariant({ variant: 'project' }, projectService())

          expect(wrapper.findAllComponents(LogsTableItemSkeletonMobile)).toHaveLength(5)
          expect(wrapper.findComponent(LogsTableSkeletonItem).exists()).toBe(false)
        } finally {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
        }
      })

      it('keeps the spinner and no skeleton on the first load of the hosting variant', async () => {
        vi.mocked(listContainerGroups).mockReturnValue(new Promise(() => {}))

        const { wrapper } = await mountContainers()

        expect(wrapper.find('.v-progress-circular').exists()).toBe(true)
        expect(wrapper.findComponent(LogsTableSkeletonItem).exists()).toBe(false)
      })

      it('does not show the skeleton on the reload after an action while the groups are on screen', async () => {
        vi.mocked(listContainerGroups).mockResolvedValue([own])
        const wrapper = await mountVariant({ variant: 'project' }, projectService())
        const pending = deferred<ContainerGroup[]>()
        vi.mocked(listContainerGroups).mockReturnValue(pending.promise)

        // Start All (no confirmation) reloads the groups with a non-silent load.
        await wrapper.get('[data-testid="containers-actions-button"]').trigger('click')
        await flushPromises()
        document.querySelector<HTMLElement>('[data-testid="containers-actions-item"]')!.click()
        await flushPromises()
        expect(listContainerGroups).toHaveBeenCalledTimes(2)

        expect(wrapper.find('[data-testid="containers-card"]').classes()).not.toContain('data-table--loading')
        expect(wrapper.findComponent(LogsTableSkeletonItem).exists()).toBe(false)
        expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(1)
        pending.resolve([own])
        await flushPromises()
      })

      it('scopes the silent poll as well', async () => {
        vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
        vi.mocked(listContainerGroups).mockResolvedValue([own])
        const wrapper = await mountVariant({ variant: 'project' }, projectService())
        vi.mocked(listContainerGroups).mockResolvedValue([other, own])

        vi.advanceTimersByTime(15_000)
        await flushPromises()

        expect(listContainerGroups).toHaveBeenCalledTimes(2)
        expect(wrapper.findAll('[data-testid="containers-table"]')).toHaveLength(1)
        expect(wrapper.text()).not.toContain('other.example.com')
      })

      it('keeps every group in the hosting variant', async () => {
        vi.mocked(listContainerGroups).mockResolvedValue([other, own])

        const wrapper = await mountVariant({}, projectService())

        expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(2)
      })
    })
  })

  it('loads the groups once and lists the containers of each account', async () => {
    const { wrapper } = await mountContainers()

    expect(listContainerGroups).toHaveBeenCalledTimes(1)
    expect(listContainerGroups).toHaveBeenCalledWith(1)
    expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(1)
    expect(wrapper.text()).toContain('example.com')
    expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
    expect(wrapper.text()).toContain('running')
    expect(wrapper.text()).toContain('nginx:1.27')
  })

  it('lays the group table out as cards on a narrow screen and as a table on a wide one', async () => {
    const innerWidth = window.innerWidth
    try {
      vi.mocked(listContainerGroups).mockResolvedValue([exampleGroup])
      Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 500 })
      const narrow = await mountContainers()
      expect(narrow.wrapper.findAll('.mobile-table-item').length).toBeGreaterThan(0)
      expect(narrow.wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
      unmountNow(narrow.wrapper)

      Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 1200 })
      const wide = await mountContainers()
      expect(wide.wrapper.findAll('.mobile-table-item')).toHaveLength(0)
      expect(wide.wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
    } finally {
      Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
    }
  })

  it('shows the group under its username when the account has no domain', async () => {
    vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, account: { id: 11, username: 'example', domain: null } }])

    const { wrapper } = await mountContainers()

    expect(wrapper.find('[data-testid="containers-group-title"]').text()).toBe('example')
  })

  it('shows only the title when there are no groups', async () => {
    vi.mocked(listContainerGroups).mockResolvedValue([])

    const { wrapper } = await mountContainers()

    expect(wrapper.find('[data-testid="containers-title"]').text()).toBe('heading.hosting.containers.title')
    expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(0)
    expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
  })

  it('shows the empty text in a group without containers', async () => {
    vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers: [] }])

    const { wrapper } = await mountContainers()

    expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(1)
    expect(wrapper.text()).toContain('No Containers Found')
  })

  it('shows only the spinner while the first load is pending', async () => {
    vi.mocked(listContainerGroups).mockReturnValue(new Promise(() => {}))

    const { wrapper } = await mountContainers()

    expect(wrapper.find('.v-progress-circular').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="containers-group"]')).toHaveLength(0)
  })

  it('raises an alert on a failed load, resets the spinner and keeps the title', async () => {
    vi.mocked(listContainerGroups).mockRejectedValueOnce({ response: { data: { message: 'Server Error' } } })

    const { wrapper, alerts } = await mountContainers()

    expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['Server Error'])
    expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
    expect(wrapper.find('[data-testid="containers-title"]').exists()).toBe(true)
  })

  it('keeps a failed poll silent and the list that was shown', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    const { wrapper, alerts } = await mountContainers()
    vi.mocked(listContainerGroups).mockRejectedValueOnce({ response: { data: { message: 'Server Error' } } })

    vi.advanceTimersByTime(15_000)
    await flushPromises()

    expect(listContainerGroups).toHaveBeenCalledTimes(2)
    expect(alerts.activeAlerts).toEqual([])
    expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
    expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
  })

  it('polls the groups every 15 seconds without the spinner', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    const { wrapper } = await mountContainers()
    const pending = deferred<ContainerGroup[]>()
    vi.mocked(listContainerGroups).mockReturnValueOnce(pending.promise)

    vi.advanceTimersByTime(14_999)
    expect(listContainerGroups).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(1)
    expect(listContainerGroups).toHaveBeenCalledTimes(2)
    await flushPromises()
    expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
    pending.resolve([exampleGroup])
    await flushPromises()
  })

  it('keeps the newer data when a poll finishes before a load that was started earlier, and resets the spinner', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    const oldLoad = deferred<ContainerGroup[]>()
    const newPoll = deferred<ContainerGroup[]>()
    vi.mocked(listContainerGroups).mockReturnValueOnce(oldLoad.promise).mockReturnValueOnce(newPoll.promise)

    const { wrapper } = await mountContainers()
    expect(wrapper.find('.v-progress-circular').exists()).toBe(true)

    vi.advanceTimersByTime(15_000)
    newPoll.resolve([{ ...exampleGroup, account: { id: 12, username: 'newer', domain: 'newer.test' } }])
    await flushPromises()
    oldLoad.resolve([exampleGroup])
    await flushPromises()

    expect(wrapper.text()).toContain('newer.test')
    expect(wrapper.text()).not.toContain('example.com')
    expect(wrapper.find('.v-progress-circular').exists()).toBe(false)
  })

  it('shows the uptime of a running container and the dash for one that does not run, with the status text as the title', async () => {
    const { wrapper } = await mountContainers()
    const uptime = wrapper.findAll('.containers-uptime')

    expect(uptime.map(cell => cell.text())).toEqual(['2 hours', '—', '—'])
    expect(uptime[0]!.attributes('title')).toBe('Up 2 hours (healthy)')
    expect(uptime[1]!.attributes('title')).toBe('Exited (0) 5 minutes ago')
  })

  it('has no Public URLs column and no row globe in the hosting variant, even with the privilege', async () => {
    const { wrapper } = await mountContainers(proxyService())

    expect(wrapper.get('[data-testid="containers-table"]').text()).not.toContain('Public URLs')
    expect(wrapper.find('[data-testid="containers-urls-cell"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="containers-row-public-urls"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="containers-table"] [data-testid="containers-public-urls"]').exists()).toBe(false)
  })

  // Characterization of the row actions: the markup, the tooltip text and its class stay as written by hand.
  it('renders the service actions with their tooltips unchanged', async () => {
    const { wrapper } = await mountContainers()

    expect(await iconButtonsSnapshot(wrapper)).toMatchInlineSnapshot(`
      [
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.service.stop"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.service.stop</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.service.restart"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.service.restart</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.logs.title"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.logs.title</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.service.start"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.service.start</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--disabled v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" disabled="" aria-label="heading.hosting.containers.service.restart"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": null,
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.logs.title"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.logs.title</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.service.stop"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.service.stop</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.service.restart"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.service.restart</span>",
          },
        },
        {
          "html": "<button type="button" class="v-btn v-btn--icon v-theme--light v-btn--density-default v-btn--size-small v-btn--variant-text" aria-label="heading.hosting.containers.logs.title"><span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content" data-no-activator=""><i class="v-icon notranslate v-theme--light v-icon--size-default" aria-hidden="true"><svg></svg></i></span></button>",
          "tooltip": {
            "className": "v-overlay__content",
            "html": "<span>heading.hosting.containers.logs.title</span>",
          },
        },
      ]
    `)
  })

  it('stops polling when it is unmounted', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
    const { wrapper } = await mountContainers()
    unmountNow(wrapper)

    vi.advanceTimersByTime(60_000)

    expect(listContainerGroups).toHaveBeenCalledTimes(1)
  })

  describe('project and service actions', () => {
    const UP = 'heading.hosting.containers.action.up'
    const RESTART = 'heading.hosting.containers.action.restart'
    const STOP = 'heading.hosting.containers.action.stop'
    const PULL = 'heading.hosting.containers.action.pull'
    const SERVICE_STOP = 'heading.hosting.containers.service.stop'
    const SERVICE_RESTART = 'heading.hosting.containers.service.restart'

    function actionButton (wrapper: VueWrapper, key: string) {
      const button = wrapper.findAll('[data-testid="containers-group"] button').find(item => item.text() === key)
      if (!button) {
        throw new Error(`No project action button "${key}"`)
      }
      return button
    }

    // The Confirm button of the confirmation dialog: the label of the action, in the overlay.
    function confirmButton (label: string) {
      const button = [...document.querySelectorAll('button')].find(item => item.textContent?.trim() === label && item.closest('.v-overlay'))
      if (!button) {
        throw new Error(`No confirmation button "${label}"`)
      }
      return button
    }

    function confirmDialogOpen (wrapper: VueWrapper): boolean {
      return wrapper.findComponent({ name: 'VDialog' }).props('modelValue')
    }

    const confirmText = () => document.querySelector('[data-testid="containers-confirm"]')?.textContent ?? ''
    const webRowActions = (wrapper: VueWrapper) => wrapper.findAll('[data-testid="containers-table"] tbody tr')[0]!.findAll('td').at(-1)!.findAll('button')

    let host: HTMLElement

    beforeEach(() => {
      host = document.createElement('div')
      document.body.append(host)
    })

    afterEach(() => {
      host.remove()
    })

    it('runs Start All at once for the account and reloads the groups', async () => {
      const { wrapper } = await mountContainers()

      await actionButton(wrapper, UP).trigger('click')
      await flushPromises()

      expect(projectAction).toHaveBeenCalledWith(1, 11, 'up')
      expect(listContainerGroups).toHaveBeenCalledTimes(2)
      expect(confirmDialogOpen(wrapper)).toBe(false)
    })

    it('disables the group buttons and spins the clicked one while the project action runs', async () => {
      const request = deferred<void>()
      vi.mocked(projectAction).mockReturnValueOnce(request.promise)
      const { wrapper } = await mountContainers()

      await actionButton(wrapper, UP).trigger('click')
      await flushPromises()

      expect(actionButton(wrapper, UP).classes()).toContain('v-btn--loading')
      expect(actionButton(wrapper, RESTART).attributes('disabled')).toBeDefined()

      request.resolve()
      await flushPromises()

      expect(actionButton(wrapper, UP).classes()).not.toContain('v-btn--loading')
      expect(actionButton(wrapper, RESTART).attributes('disabled')).toBeUndefined()
    })

    it('raises an alert and does not reload when a project action fails', async () => {
      vi.mocked(projectAction).mockRejectedValueOnce({ response: { data: { message: 'Engine error' } } })
      const { wrapper, alerts } = await mountContainers()

      await actionButton(wrapper, UP).trigger('click')
      await flushPromises()

      expect(alerts.activeAlerts).toHaveLength(1)
      expect(listContainerGroups).toHaveBeenCalledTimes(1)
      expect(actionButton(wrapper, UP).attributes('disabled')).toBeUndefined()
    })

    it('asks before Restart, Stop All and Pull & Redeploy, and runs the action on confirm (ID-46)', async () => {
      const { wrapper } = await mountContainers(service(), host)

      for (const [label, action] of [[RESTART, 'restart'], [STOP, 'stop'], [PULL, 'pull']] as const) {
        vi.mocked(projectAction).mockClear()
        await actionButton(wrapper, label).trigger('click')
        await flushPromises()

        expect(projectAction).not.toHaveBeenCalled()
        expect(confirmDialogOpen(wrapper)).toBe(true)
        expect(confirmText()).toContain(`heading.hosting.containers.confirm.${action}.title`)
        expect(confirmText()).toContain(`heading.hosting.containers.confirm.${action}.message`)

        confirmButton(label).click()
        await flushPromises()

        expect(confirmDialogOpen(wrapper)).toBe(false)
        expect(projectAction).toHaveBeenCalledWith(1, 11, action)
      }
    })

    it('is a danger dialog without a checkbox: the warning icon and a red button that is enabled at once', async () => {
      const { wrapper } = await mountContainers(service(), host)

      await actionButton(wrapper, RESTART).trigger('click')
      await flushPromises()

      expect(document.querySelector('[data-testid="containers-confirm"] input[type="checkbox"]')).toBeNull()
      expect(confirmText()).not.toContain('message.confirmAction')
      const button = confirmButton(RESTART) as HTMLButtonElement
      expect(button.disabled).toBe(false)
      expect(button.className).toContain('bg-error')
    })

    it('runs nothing when the confirmation is cancelled', async () => {
      const { wrapper } = await mountContainers(service(), host)

      await actionButton(wrapper, STOP).trigger('click')
      await flushPromises()
      confirmButton('button.cancel').click()
      await flushPromises()

      expect(confirmDialogOpen(wrapper)).toBe(false)
      expect(projectAction).not.toHaveBeenCalled()
      expect(listContainerGroups).toHaveBeenCalledTimes(1)
    })

    it('has no Down button (ID-46)', async () => {
      const { wrapper } = await mountContainers()

      // The row actions are icon buttons without text; the labelled ones are the group buttons.
      const labels = wrapper.findAll('[data-testid="containers-group"] button').map(button => button.text()).filter(Boolean)
      expect(labels).toEqual([UP, RESTART, STOP, PULL])
    })

    it('asks before stopping a container, then runs the action with the account and the service and reloads the groups', async () => {
      const { wrapper } = await mountContainers(service(), host)
      // The web row is running: the one Start/Stop button (first) stops it.
      await webRowActions(wrapper)[0]!.trigger('click')
      await flushPromises()

      expect(serviceAction).not.toHaveBeenCalled()
      expect(confirmText()).toContain('heading.hosting.containers.confirm.serviceStop.title')

      confirmButton(SERVICE_STOP).click()
      await flushPromises()

      expect(serviceAction).toHaveBeenCalledWith(1, 11, 'web', 'stop')
      expect(listContainerGroups).toHaveBeenCalledTimes(2)
    })

    it('starts a stopped container at once', async () => {
      const { wrapper } = await mountContainers()
      const dbRowActions = wrapper.findAll('[data-testid="containers-table"] tbody tr')[1]!.findAll('td').at(-1)!.findAll('button')

      await dbRowActions[0]!.trigger('click')
      await flushPromises()

      expect(serviceAction).toHaveBeenCalledWith(1, 11, 'db', 'start')
      expect(confirmDialogOpen(wrapper)).toBe(false)
    })

    it('raises an alert and does not reload when a container action fails', async () => {
      vi.mocked(serviceAction).mockRejectedValueOnce({ response: { data: { message: 'Engine error' } } })
      const { wrapper, alerts } = await mountContainers(service(), host)

      await webRowActions(wrapper)[0]!.trigger('click')
      await flushPromises()
      confirmButton(SERVICE_STOP).click()
      await flushPromises()

      expect(alerts.activeAlerts).toHaveLength(1)
      expect(listContainerGroups).toHaveBeenCalledTimes(1)
      expect(webRowActions(wrapper)[0]!.attributes('disabled')).toBeUndefined()
    })

    it('names the icon buttons for assistive technology, with the text of their tooltips', async () => {
      const { wrapper } = await mountContainers()

      expect(wrapper.find('[data-testid="containers-refresh"]').exists()).toBe(false)
      expect(actionButton(wrapper, UP).attributes('aria-label')).toBe(UP)
      expect(webRowActions(wrapper).map(button => button.attributes('aria-label'))).toEqual([
        SERVICE_STOP,
        SERVICE_RESTART,
        'heading.hosting.containers.logs.title',
      ])
    })

    it('spins the clicked row button and disables the other buttons of the row while the container action runs', async () => {
      const request = deferred<void>()
      vi.mocked(serviceAction).mockReturnValueOnce(request.promise)
      const { wrapper } = await mountContainers(service(), host)

      await webRowActions(wrapper)[1]!.trigger('click')
      await flushPromises()
      expect(confirmText()).toContain('heading.hosting.containers.confirm.serviceRestart.title')
      confirmButton(SERVICE_RESTART).click()
      await flushPromises()

      expect(serviceAction).toHaveBeenCalledWith(1, 11, 'web', 'restart')
      expect(webRowActions(wrapper)[1]!.classes()).toContain('v-btn--loading')
      expect(webRowActions(wrapper)[0]!.attributes('disabled')).toBeDefined()
      expect(webRowActions(wrapper)[2]!.attributes('disabled')).toBeDefined()
      expect(wrapper.find('[data-testid="containers-table"] .v-progress-circular:not(.v-btn .v-progress-circular)').exists()).toBe(false)

      request.resolve()
      await flushPromises()

      expect(webRowActions(wrapper)[1]!.classes()).not.toContain('v-btn--loading')
      expect(webRowActions(wrapper)[0]!.attributes('disabled')).toBeUndefined()
    })

    it('opens the confirmation after the legacy overlay and closes it on an overlay click without running the action (kit-dialog-hosting)', async () => {
      const { wrapper } = await mountContainers(service(), host)
      await actionButton(wrapper, RESTART).trigger('click')
      await flushPromises()

      expectOverlayBeforeCard('.v-overlay__content > .v-card')
      expectLegacyTransition(wrapper)
      await clickOverlay(expectOverlayBeforeCard('.v-overlay__content > .v-card'))

      expect(confirmDialogOpen(wrapper)).toBe(false)
      expect(projectAction).not.toHaveBeenCalled()
    })
  })

  describe('project Actions menu', () => {
    const projectGroup: ContainerGroup = { account: { id: 77, username: 'mine', domain: 'mine.example.com' }, containers: [web] }
    const projectService = () => makeService({ id: 5, privileges: ['hosting.manage_containers'], server_accounts: [{ id: 77 }] })
    const MENU_KEYS = [
      'heading.hosting.containers.action.up',
      'heading.hosting.containers.action.restart',
      'heading.hosting.containers.action.stop',
      'heading.hosting.containers.action.pull',
    ]

    async function mountProject (groups: ContainerGroup[] = [projectGroup]) {
      vi.mocked(listContainerGroups).mockResolvedValue(groups)
      const pinia = createPinia()
      setActivePinia(pinia)
      const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: projectService(), variant: 'project' }, global: { plugins: [pinia] } })
      mounted.push(wrapper)
      await flushPromises()
      return { wrapper, alerts: useAlertsStore() }
    }

    function actionsButton (wrapper: VueWrapper) {
      return wrapper.get('[data-testid="containers-actions-button"]')
    }

    function confirmDialogOpen (wrapper: VueWrapper): boolean {
      return wrapper.findComponent({ name: 'VDialog' }).props('modelValue')
    }

    async function openMenu (wrapper: VueWrapper) {
      await actionsButton(wrapper).trigger('click')
      await flushPromises()
      return [...document.querySelectorAll<HTMLElement>('[data-testid="containers-actions-item"]')]
    }

    it('shows Actions in the title with the legacy items in order, without Down (ID-46)', async () => {
      const { wrapper } = await mountProject()

      expect(wrapper.get('.page-title__filter-controls').find('[data-testid="containers-actions-button"]').exists()).toBe(true)
      expect(actionsButton(wrapper).attributes('aria-label')).toBe('button.actions')
      const items = await openMenu(wrapper)
      expect(items.map(item => item.textContent?.trim())).toEqual(MENU_KEYS)
    })

    it('keeps the name of Actions below the small breakpoint, where only the icon is shown', async () => {
      const innerWidth = window.innerWidth
      try {
        Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 500 })
        const { wrapper } = await mountProject()

        expect(wrapper.find('.quick-actions-label').exists()).toBe(false)
        expect(actionsButton(wrapper).attributes('aria-label')).toBe('button.actions')
      } finally {
        Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
      }
    })

    it('runs Start All from the menu on the group of the project at once and reloads the groups', async () => {
      const { wrapper } = await mountProject()

      const items = await openMenu(wrapper)
      items[0]!.click()
      await flushPromises()

      expect(projectAction).toHaveBeenCalledWith(5, 77, 'up')
      expect(listContainerGroups).toHaveBeenCalledTimes(2)
    })

    it('asks before Restart from the menu and runs it on the group of the project on confirm (ID-46)', async () => {
      const { wrapper } = await mountProject()

      const items = await openMenu(wrapper)
      items[1]!.click()
      await flushPromises()

      expect(projectAction).not.toHaveBeenCalled()
      expect(confirmDialogOpen(wrapper)).toBe(true)

      const confirm = [...document.querySelectorAll<HTMLElement>('[data-testid="containers-confirm"] .v-card-actions .v-btn')]
        .find(button => button.textContent?.trim() === 'heading.hosting.containers.action.restart')!
      confirm.click()
      await flushPromises()

      expect(projectAction).toHaveBeenCalledWith(5, 77, 'restart')
      expect(listContainerGroups).toHaveBeenCalledTimes(2)
    })

    it('spins Actions and disables it while an action runs', async () => {
      const request = deferred<void>()
      vi.mocked(projectAction).mockReturnValueOnce(request.promise)
      const { wrapper } = await mountProject()
      const items = await openMenu(wrapper)

      items[0]!.click()
      await flushPromises()

      expect(actionsButton(wrapper).classes()).toContain('v-btn--loading')
      expect(actionsButton(wrapper).attributes('disabled')).toBeDefined()

      request.resolve()
      await flushPromises()

      expect(actionsButton(wrapper).classes()).not.toContain('v-btn--loading')
      expect(actionsButton(wrapper).attributes('disabled')).toBeUndefined()
    })

    it('disables Actions while the project has no group', async () => {
      const { wrapper } = await mountProject([])

      expect(actionsButton(wrapper).attributes('disabled')).toBeDefined()
    })

    it('disables Actions while the group of the project has no container', async () => {
      const { wrapper } = await mountProject([{ ...projectGroup, containers: [] }])

      expect(actionsButton(wrapper).attributes('disabled')).toBeDefined()
    })
  })

  describe('logs dialog', () => {
    const LOGS = 'heading.hosting.containers.logs.title'

    let host: HTMLElement

    beforeEach(() => {
      host = document.createElement('div')
      document.body.append(host)
    })

    afterEach(() => {
      host.remove()
    })

    // Logs is the last button of the row.
    async function openWebLogs (wrapper: VueWrapper) {
      const webRowActions = wrapper.findAll('[data-testid="containers-table"] tbody tr')[0].findAll('td').at(-1)!.findAll('button')
      await webRowActions.at(-1)!.trigger('click')
      await flushPromises()
    }

    function logsDialog (): Element | null {
      return document.querySelector('.logs-pre')
    }

    // Refresh is a footer button next to Close; the title has only the X.
    function logsRefreshButton (): HTMLElement {
      const button = [...document.querySelectorAll('.v-dialog button')].find(item => item.textContent?.trim() === 'button.refresh')
      if (!button) {
        throw new Error('No refresh button in the Logs dialog')
      }
      return button as HTMLElement
    }

    function logsSkeleton (): Element | null {
      return document.querySelector('[data-testid="containers-logs-skeleton"]')
    }

    it('asks for the log of the container and shows it in the dialog', async () => {
      vi.mocked(containerLogs).mockResolvedValueOnce('nginx started\nlistening on 80')
      const { wrapper } = await mountContainers(service(), host)

      await openWebLogs(wrapper)

      expect(containerLogs).toHaveBeenCalledWith(1, 11, 'web')
      expect(document.querySelector('.v-dialog')?.textContent).toContain(`${LOGS}: web`)
      expect(logsDialog()?.textContent).toBe('nginx started\nlistening on 80')
    })

    it('shows the skeleton instead of the log while the request is pending, with the loader in Refresh', async () => {
      const request = deferred<string>()
      vi.mocked(containerLogs).mockReturnValueOnce(request.promise)
      const { wrapper } = await mountContainers(service(), host)

      await openWebLogs(wrapper)

      expect(logsDialog()).toBeNull()
      expect(logsSkeleton()).not.toBeNull()
      expect(logsRefreshButton().classList).toContain('v-btn--loading')

      request.resolve('done')
      await flushPromises()

      expect(logsSkeleton()).toBeNull()
      expect(logsDialog()?.textContent).toBe('done')
    })

    it('shows the empty text for an empty log', async () => {
      vi.mocked(containerLogs).mockResolvedValueOnce('')
      const { wrapper } = await mountContainers(service(), host)

      await openWebLogs(wrapper)

      expect(logsDialog()?.textContent).toBe('heading.hosting.containers.logs.empty')
    })

    it('writes the error text into the log without an alert', async () => {
      vi.mocked(containerLogs).mockRejectedValueOnce({ response: { data: { message: 'Engine error' } } })
      const { wrapper, alerts } = await mountContainers(service(), host)

      await openWebLogs(wrapper)

      expect(logsDialog()?.textContent).toBe('heading.hosting.containers.logs.error')
      expect(alerts.activeAlerts).toEqual([])
    })

    it('keeps the skeleton of the newer request when an earlier one is answered first', async () => {
      const first = deferred<string>()
      const second = deferred<string>()
      vi.mocked(containerLogs).mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
      const { wrapper } = await mountContainers(service(), host)
      await openWebLogs(wrapper)
      await openWebLogs(wrapper)

      first.resolve('old log')
      await flushPromises()

      expect(logsDialog()).toBeNull()
      expect(logsSkeleton()).not.toBeNull()

      second.resolve('new log')
      await flushPromises()

      expect(logsDialog()?.textContent).toBe('new log')
    })

    it('drops the late log of an earlier refresh when a newer one has been answered', async () => {
      const first = deferred<string>()
      vi.mocked(containerLogs).mockReturnValueOnce(first.promise).mockResolvedValueOnce('new log')
      const { wrapper } = await mountContainers(service(), host)
      await openWebLogs(wrapper)
      logsRefreshButton().click()
      await flushPromises()
      expect(logsDialog()?.textContent).toBe('new log')

      first.resolve('old log')
      await flushPromises()

      expect(logsDialog()?.textContent).toBe('new log')
    })

    it('asks again for the same container when the refresh button is clicked', async () => {
      vi.mocked(containerLogs).mockResolvedValueOnce('first').mockResolvedValueOnce('second')
      const { wrapper } = await mountContainers(service(), host)
      await openWebLogs(wrapper)

      logsRefreshButton().click()
      await flushPromises()

      expect(containerLogs).toHaveBeenCalledTimes(2)
      expect(containerLogs).toHaveBeenLastCalledWith(1, 11, 'web')
      expect(logsDialog()?.textContent).toBe('second')
    })

    it('has only the X in the title and Refresh with Close in the footer', async () => {
      vi.mocked(containerLogs).mockResolvedValueOnce('log')
      const { wrapper } = await mountContainers(service(), host)
      await openWebLogs(wrapper)

      expect(document.querySelectorAll('.v-dialog .v-card-title button')).toHaveLength(1)
      expect(document.querySelector('.v-dialog .v-card-title button')?.getAttribute('aria-label')).toBe('button.close')
      expect(logsRefreshButton()).toBeDefined()
      expect([...document.querySelectorAll('.v-dialog button')].some(item => item.textContent?.trim() === 'button.close')).toBe(true)
    })
    it('opens after the legacy overlay and closes it on an overlay click (kit-dialog-hosting)', async () => {
      vi.mocked(containerLogs).mockResolvedValueOnce('log')
      const { wrapper } = await mountContainers(service(), host)
      await openWebLogs(wrapper)

      expectLegacyTransition(wrapper)
      await clickOverlay(expectOverlayBeforeCard('.v-overlay__content > .v-card'))

      expect(openDialogs(wrapper)).toBe(0)
    })
  })

  describe('Public URLs dialog', () => {
    const ADD_URL = 'Add URL'

    let host: HTMLElement

    beforeEach(() => {
      host = document.createElement('div')
      document.body.append(host)
      vi.mocked(listDomains).mockResolvedValue([{ domain: 'example.com' }, { domain: null }, { domain: 'shop.example.com' }])
    })

    afterEach(() => {
      host.remove()
    })

    async function openDialog (wrapper: VueWrapper, index = 0) {
      await wrapper.findAll('[data-testid="containers-public-urls"]')[index]!.trigger('click')
      await flushPromises()
    }

    function dialogText (): string {
      return document.querySelector('[data-testid="containers-urls-dialog"]')?.textContent ?? ''
    }

    function dialogButton (label: string): HTMLElement {
      const button = [...document.querySelectorAll('.v-dialog button')].find(item => item.textContent?.trim() === label)
      if (!button) {
        throw new Error(`No "${label}" button in the dialog`)
      }
      return button as HTMLElement
    }

    function urlsDialogOpen (wrapper: VueWrapper): boolean {
      // The dialogs are declared as the danger dialog, Logs, then Public URLs.
      return wrapper.findAllComponents({ name: 'VDialog' })[2]!.props('modelValue')
    }

    function confirmOpen (wrapper: VueWrapper): boolean {
      return wrapper.findAllComponents({ name: 'VDialog' })[0]!.props('modelValue')
    }

    // The Remove button of the danger dialog over the URLs dialog.
    function confirmRemove (): HTMLElement {
      const button = [...document.querySelectorAll('[data-testid="containers-confirm"] .v-card-actions button')]
        .find(item => item.textContent?.trim() === 'button.remove')
      if (!button) {
        throw new Error('No Remove button in the danger dialog')
      }
      return button as HTMLElement
    }

    async function typeInto (testid: string, value: string) {
      const input = document.querySelector(`[data-testid="${CSS.escape(testid)}"] input`) as HTMLInputElement
      input.value = value
      input.dispatchEvent(new Event('input'))
      await flushPromises()
    }

    async function chooseTransport (wrapper: VueWrapper, transport: string) {
      const select = wrapper.findAllComponents({ name: 'VSelect' }).find(item => item.attributes('data-testid') === 'containers-urls-transport')
      if (!select) {
        throw new Error('No transport select')
      }
      select.vm.$emit('update:modelValue', transport)
      await flushPromises()
    }

    const preview = () => document.querySelector('[data-testid="containers-urls-preview"]')?.textContent?.trim() ?? ''

    it('is offered per project only with the proxy routing privilege, and the rules are asked only then', async () => {
      const without = await mountContainers(service(), host)
      expect(without.wrapper.find('[data-testid="containers-public-urls"]').exists()).toBe(false)
      expect(listProxyRules).not.toHaveBeenCalled()
      unmountNow(without.wrapper)

      vi.mocked(listContainerGroups).mockResolvedValue([exampleGroup, { account: { id: 12, username: 'other', domain: 'other.test' }, containers: [web] }])
      const withPrivilege = await mountContainers(proxyService(), host)
      expect(listProxyRules).toHaveBeenCalledWith(1)
      // The hosting variant is unchanged: one action per project group, in its header, none in the rows.
      expect(withPrivilege.wrapper.findAll('[data-testid="containers-group"] [data-testid="containers-public-urls"]')).toHaveLength(2)
      expect(withPrivilege.wrapper.find('[data-testid="containers-table"] [data-testid="containers-public-urls"]').exists()).toBe(false)
      expect(withPrivilege.wrapper.find('[data-testid="containers-row-public-urls"]').exists()).toBe(false)
    })

    it('keeps the list when the proxy rules fail, without an alert', async () => {
      vi.mocked(listProxyRules).mockRejectedValueOnce({ response: { data: { message: 'Server Error' } } })

      const { wrapper, alerts } = await mountContainers(proxyService(), host)

      expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(3)
      expect(alerts.activeAlerts).toEqual([])
    })

    it('lists the rules of its project only: an HTTP URL and a stream address on the server IP, with the container port', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([
        rule({ id: 1, upstream_port: 8080, listen_port: 80, server_name: 'example.com' }),
        rule({ id: 2, transport: 'tcp', upstream_port: 5432, upstream_protocol: null, listen_port: 15_432, server_name: null }),
        rule({ id: 3, username: 'other', upstream_host: 'other', server_name: 'other.test' }),
      ])
      const { wrapper } = await mountContainers(proxyService([{ id: 11, domain: 'example.com', ipv4_addresses: ['192.0.2.10'] }]), host)

      await openDialog(wrapper)

      const rows = [...document.querySelectorAll('[data-testid="containers-urls-rule"]')].map(row => row.textContent ?? '')
      expect(rows).toHaveLength(2)
      // eslint-disable-next-line unicorn/prefer-https -- plain http: a port 80 rule without an https upstream
      expect(rows[0]).toContain('http://example.com/')
      expect(rows[0]).toContain('HTTP · container port 8080 → port 80')
      expect(rows[1]).toContain('192.0.2.10:15432')
      expect(rows[1]).toContain('TCP · container port 5432 → port 15432')
      expect(dialogText()).not.toContain('other.test')
      expect(dialogText()).toContain('Public URLs (example.com)')
    })

    it('shows the project intro without a container', async () => {
      const { wrapper } = await mountContainers(proxyService(), host)

      await openDialog(wrapper)

      expect(dialogText()).toContain('Send traffic from an address on the internet to a port of a container in this project.')
    })

    it('takes the server IP of the project variant from the prop', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 2, transport: 'tcp', upstream_protocol: null, listen_port: 9091, server_name: null })])
      const pinia = createPinia()
      setActivePinia(pinia)
      const projectService = makeService({ id: 1, privileges: ['hosting.manage_containers', 'hosting.manage_proxy_routing'], server_accounts: [{ id: 11, ipv4_addresses: ['192.0.2.10'] }] })
      const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: projectService, variant: 'project', serverIp: '203.0.113.7' }, global: { plugins: [pinia] }, attachTo: host })
      mounted.push(wrapper)
      await flushPromises()

      // `project`: Public URLs sits in the title next to Actions.
      expect(wrapper.find('.page-title__filter-controls [data-testid="containers-public-urls"]').exists()).toBe(true)
      await openDialog(wrapper)

      expect(dialogText()).toContain('203.0.113.7:9091')
      expect(dialogText()).not.toContain('192.0.2.10')
    })

    it('shows the empty text without rules, and the primary domain and the preview once a port is typed', async () => {
      const { wrapper } = await mountContainers(proxyService(), host)

      await openDialog(wrapper)

      expect(listDomains).toHaveBeenCalledWith(11)
      expect(document.querySelector('[data-testid="containers-urls-empty"]')?.textContent).toContain('No public URLs configured for this project')
      expect(preview()).toBe('→ —')
      // No error before anything is typed.
      expect(dialogText()).not.toContain('Enter a port from 1 to 65535')

      await typeInto('containers-urls-container-port', '8080')

      // The listen port follows the container port until it is typed.
      expect((document.querySelector('[data-testid="containers-urls-listen-port"] input') as HTMLInputElement).value).toBe('8080')
      // eslint-disable-next-line unicorn/prefer-https -- plain http: a non-443 preview is never https
      expect(preview()).toBe('→ http://example.com:8080/')
    })

    it('posts an HTTP rule with the project username, the chosen domain, the typed container port and listen port, and keeps the dialog open', async () => {
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)
      await typeInto('containers-urls-container-port', '3000')
      await typeInto('containers-urls-listen-port', '80')
      // What the reload sees: the alert is raised first.
      const atReload: number[] = []
      vi.mocked(listContainerGroups).mockImplementationOnce(async () => {
        atReload.push(alerts.activeAlerts.length)
        return [exampleGroup]
      })

      dialogButton(ADD_URL).click()
      await flushPromises()

      expect(createProxyRule).toHaveBeenCalledWith(1, {
        transport: 'http',
        listen_ip: null,
        listen_port: 80,
        server_name: 'example.com',
        upstream_host: 'example',
        upstream_port: 3000,
        upstream_protocol: 'http',
        enabled: true,
      })
      expect(atReload).toEqual([1])
      expect(alerts.activeAlerts.map(alert => alert.successMessage)).toEqual(['Public URL added'])
      expect(urlsDialogOpen(wrapper)).toBe(true)
      // The ports are emptied for the next URL.
      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('')
    })

    it('posts a TCP rule on a listen port of the server, without a domain', async () => {
      vi.mocked(listDomains).mockResolvedValue([])
      const { wrapper } = await mountContainers(proxyService([{ id: 11, domain: 'example.com', ipv4_addresses: ['192.0.2.10'] }]), host)
      await openDialog(wrapper)

      await chooseTransport(wrapper, 'tcp')
      // A stream needs no domain: the select and its warning are gone.
      expect(document.querySelector('[data-testid="containers-urls-domain"]')).toBeNull()
      expect(dialogText()).not.toContain('Add a domain to this project')
      await typeInto('containers-urls-container-port', '5432')
      await typeInto('containers-urls-listen-port', '15432')
      expect(preview()).toBe('→ 192.0.2.10:15432')

      dialogButton(ADD_URL).click()
      await flushPromises()

      expect(createProxyRule).toHaveBeenCalledWith(1, {
        transport: 'tcp',
        listen_ip: null,
        listen_port: 15_432,
        server_name: null,
        upstream_host: 'example',
        upstream_port: 5432,
        upstream_protocol: null,
        enabled: true,
      })
    })

    it('refuses a port outside 1 to 65535 and an HTTP URL without a domain, and sends nothing', async () => {
      vi.mocked(listDomains).mockResolvedValue([])
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      dialogButton(ADD_URL).click()
      await flushPromises()
      expect(dialogText()).toContain('Enter a port from 1 to 65535')

      await typeInto('containers-urls-container-port', '70000')
      dialogButton(ADD_URL).click()
      await flushPromises()
      expect(dialogText()).toContain('Enter a port from 1 to 65535')

      await typeInto('containers-urls-container-port', '8080')
      expect(dialogText()).not.toContain('Enter a port from 1 to 65535')
      expect(dialogText()).toContain('Add a domain to this project before creating an HTTP public URL.')
      dialogButton(ADD_URL).click()
      await flushPromises()

      expect(createProxyRule).not.toHaveBeenCalled()
      expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['Select a domain for the public URL'])
    })

    it('keeps the form and raises the error when the rule cannot be saved', async () => {
      vi.mocked(createProxyRule).mockRejectedValueOnce({ response: { data: { message: 'Port 80 is already in use by another rule.' } } })
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)
      await typeInto('containers-urls-container-port', '8080')

      dialogButton(ADD_URL).click()
      await flushPromises()

      expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['Port 80 is already in use by another rule.'])
      expect(urlsDialogOpen(wrapper)).toBe(true)
      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('8080')
    })

    // The texts of the danger dialog (the URL, the container port and the project) are checked in `containers.test.ts` (`confirmCopy`).
    it('asks before removing a rule, then deletes it and keeps the dialog open', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 5, upstream_port: 8080, listen_port: 443, server_name: 'shop.example.com' })])
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)
      vi.mocked(listProxyRules).mockResolvedValue([])

      ;(document.querySelector('[data-testid="containers-urls-remove"]') as HTMLElement).click()
      await flushPromises()

      expect(confirmOpen(wrapper)).toBe(true)
      const confirmText = document.querySelector('[data-testid="containers-confirm"]')?.textContent ?? ''
      expect(confirmText).toContain('heading.hosting.containers.confirm.removeUrl.title')
      expect(confirmText).toContain('heading.hosting.containers.confirm.removeUrl.message')
      expect(urlsDialogOpen(wrapper)).toBe(true)
      expect(deleteProxyRule).not.toHaveBeenCalled()

      confirmRemove().click()
      await flushPromises()

      expect(deleteProxyRule).toHaveBeenCalledWith(1, 5)
      expect(alerts.activeAlerts.map(alert => alert.successMessage)).toEqual(['Public URL removed'])
      expect(urlsDialogOpen(wrapper)).toBe(true)
      expect(document.querySelectorAll('[data-testid="containers-urls-rule"]')).toHaveLength(0)
    })

    it('goes back to the default domain after Cancel edit of a TCP rule, which has no domain', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 6, transport: 'tcp', upstream_port: 5432, upstream_protocol: null, listen_port: 15_432, server_name: null })])
      const { wrapper } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)
      const selected = () => document.querySelector('[data-testid="containers-urls-domain"] .v-select__selection')?.textContent?.trim()
      expect(selected()).toBe('example.com')

      ;(document.querySelector('[data-testid="containers-urls-edit"]') as HTMLElement).click()
      await flushPromises()
      // A stream rule has no protocol field: Enabled takes the whole row, so Listen port starts the next row.
      expect(document.querySelector('[data-testid="containers-urls-enabled"]')!.closest('.urls-field')!.classList.contains('urls-field--wide')).toBe(true)
      ;(document.querySelector('[data-testid="containers-urls-cancel-edit"]') as HTMLElement).click()
      await flushPromises()

      // The edited rule had no domain; the Add form starts with the default domain again, not an empty select.
      expect(selected()).toBe('example.com')
    })

    it('edits a rule: the form is filled, the domain and the listen port are read only, and Save sends the update', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 5, upstream_port: 8080, listen_port: 80, server_name: 'example.com', enabled: true })])
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      ;(document.querySelector('[data-testid="containers-urls-edit"]') as HTMLElement).click()
      await flushPromises()

      expect(document.querySelector('[data-testid="containers-urls-form-title"]')?.textContent).toContain('Edit public URL')
      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('8080')
      expect((document.querySelector('[data-testid="containers-urls-listen-port"] input') as HTMLInputElement).disabled).toBe(true)
      expect(document.querySelector('[data-testid="containers-urls-domain"]')?.classList.contains('v-input--disabled')).toBe(true)
      expect(document.querySelector('[data-testid="containers-urls-enabled"]')).not.toBeNull()

      await typeInto('containers-urls-container-port', '9090')
      const enabled = wrapper.findAllComponents({ name: 'VSwitch' }).find(item => item.attributes('data-testid') === 'containers-urls-enabled')
      enabled!.vm.$emit('update:modelValue', false)
      await flushPromises()
      dialogButton('Save').click()
      await flushPromises()

      expect(updateProxyRule).toHaveBeenCalledWith(1, 5, { upstream_host: 'example', upstream_port: 9090, upstream_protocol: 'http', enabled: false })
      expect(createProxyRule).not.toHaveBeenCalled()
      expect(alerts.activeAlerts.map(alert => alert.successMessage)).toEqual(['Public URL updated'])
      expect(document.querySelector('[data-testid="containers-urls-form-title"]')?.textContent).toContain('Add a public URL')
    })

    it('keeps the edit form and shows the message when the update is refused', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 5 })])
      vi.mocked(updateProxyRule).mockRejectedValueOnce({ response: { data: { message: 'Port 9090 is not published.' } } })
      const { wrapper, alerts } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      ;(document.querySelector('[data-testid="containers-urls-edit"]') as HTMLElement).click()
      await flushPromises()
      await typeInto('containers-urls-container-port', '9090')
      dialogButton('Save').click()
      await flushPromises()

      expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['Port 9090 is not published.'])
      expect(document.querySelector('[data-testid="containers-urls-form-title"]')?.textContent).toContain('Edit public URL')
      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('9090')
    })

    it('goes back to the Add form when the edit is cancelled', async () => {
      vi.mocked(listProxyRules).mockResolvedValue([rule({ id: 5 })])
      const { wrapper } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      ;(document.querySelector('[data-testid="containers-urls-edit"]') as HTMLElement).click()
      await flushPromises()
      ;(document.querySelector('[data-testid="containers-urls-cancel-edit"]') as HTMLElement).click()
      await flushPromises()

      expect(document.querySelector('[data-testid="containers-urls-form-title"]')?.textContent).toContain('Add a public URL')
      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('')
      expect(updateProxyRule).not.toHaveBeenCalled()
    })

    it('offers the published ports as quick picks when the container list reports them', async () => {
      const reported = container({ ports: [
        { target_port: 80, published_port: 8080, protocol: 'tcp', host_ip: null },
        { target_port: 80, published_port: 8080, protocol: 'tcp', host_ip: '::' },
        { target_port: 9000, published_port: 9090, protocol: 'tcp', host_ip: null },
      ] })
      vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers: [reported, db] }])
      const { wrapper } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      const picks = document.querySelector('[data-testid="containers-urls-quick-ports"]')
      expect([...picks!.querySelectorAll('button')].map(button => button.textContent?.trim())).toEqual(['8080', '9090'])
      // The port buttons are a group named by the "Published ports" label above them.
      const group = picks!.querySelector('[role="group"]')!
      expect(document.querySelector(`#${CSS.escape(group.getAttribute('aria-labelledby')!)}`)?.textContent?.trim()).toBe('Published ports')
      ;(picks!.querySelectorAll('button')[1] as HTMLElement).click()
      await flushPromises()

      expect((document.querySelector('[data-testid="containers-urls-container-port"] input') as HTMLInputElement).value).toBe('9090')
      // eslint-disable-next-line unicorn/prefer-https -- plain http: a non-443 preview is never https
      expect(preview()).toBe('→ http://example.com:9090/')
    })

    it('has no quick picks while the container list reports no ports', async () => {
      const { wrapper } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      expect(document.querySelector('[data-testid="containers-urls-quick-ports"]')).toBeNull()
    })

    // The project variant: a Public URLs column and a globe per container row, the shared button only as a fallback.
    describe('per container', () => {
      const port = (published: number) => ({ target_port: 80, published_port: published, protocol: 'tcp', host_ip: null })
      const metric = (name: string, cpu: number, memory: number) => ({ name, service: null, cpu_percent: cpu, memory_bytes: memory, memory_limit_bytes: null })
      const proxyPrivileges = ['hosting.manage_containers', 'hosting.manage_proxy_routing']
      const webC = container({ ports: [port(8080), port(9090)] })
      const dbC = container({ name: 'example-db-1', service: 'db', image: 'postgres:16', ports: [port(5432)] })

      async function mountProject (containers: Container[], rules: ProxyRule[] = [], extra: Record<string, unknown> = {}, privileges = proxyPrivileges) {
        vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers }])
        vi.mocked(listProxyRules).mockResolvedValue(rules)
        const pinia = createPinia()
        setActivePinia(pinia)
        const projectService = makeService({ id: 1, privileges, server_accounts: [{ id: 11 }] })
        const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: projectService, variant: 'project', serverIp: '192.0.2.10', ...extra }, global: { plugins: [pinia] }, attachTo: host })
        mounted.push(wrapper)
        await flushPromises()
        return wrapper
      }

      const cells = (wrapper: VueWrapper) => wrapper.findAll('[data-testid="containers-urls-cell"]')
      const globes = (wrapper: VueWrapper) => wrapper.findAll('[data-testid="containers-row-public-urls"]')
      const sharedButton = (wrapper: VueWrapper) => wrapper.find('.page-title__filter-controls [data-testid="containers-public-urls"]')
      const listenPort = () => (document.querySelector('[data-testid="containers-urls-listen-port"] input') as HTMLInputElement).value

      function portSelect (wrapper: VueWrapper) {
        const select = wrapper.findAllComponents({ name: 'VSelect' }).find(item => item.attributes('data-testid') === 'containers-urls-container-port')
        if (!select) {
          throw new Error('No container port select')
        }
        return select
      }

      async function chooseContainerPort (wrapper: VueWrapper, value: string) {
        portSelect(wrapper).vm.$emit('update:modelValue', value)
        await flushPromises()
      }

      it('shows one cell per container: unknown ports, no ports, ports without a URL, and the number of URLs', async () => {
        const unknown = container({ name: 'example-a-1', service: 'a' })
        const none = container({ name: 'example-b-1', service: 'b', ports: [] })
        const noUrl = container({ name: 'example-c-1', service: 'c', ports: [port(3000), port(3001)] })
        const withUrls = container({ name: 'example-d-1', service: 'd', ports: [port(8080), port(9090)] })
        const wrapper = await mountProject([unknown, none, noUrl, withUrls], [
          rule({ id: 1, upstream_port: 8080, listen_port: 80, server_name: 'plain.example.com' }),
          rule({ id: 2, upstream_port: 8080, listen_port: 443, server_name: 'example.com' }),
          rule({ id: 3, transport: 'tcp', upstream_port: 9090, upstream_protocol: null, listen_port: 15_432, server_name: null }),
        ])

        expect(wrapper.get('[data-testid="containers-table"]').text()).toContain('Public URLs')
        const items = cells(wrapper)
        expect(items.map(cell => cell.attributes('data-kind'))).toEqual(['unknown', 'none', 'ports', 'urls'])
        expect(items[0]!.text()).toBe('Ports unknown')
        expect(items[0]!.attributes('title')).toBe('This Engine does not report the container ports. Use Public URLs above the table.')
        expect(items[1]!.text()).toBe('—')
        expect(items[1]!.attributes('title')).toBe('This container publishes no ports')
        expect(items[2]!.text()).toBe('Ports 3000, 3001, no public URL')
        // A long address would widen the table: only the count is in the cell.
        expect(items[3]!.text()).toBe('3 URLs')
      })

      it('lists the addresses in the tooltip of the count', async () => {
        const wrapper = await mountProject([webC], [rule({ id: 2, transport: 'tcp', upstream_port: 9090, upstream_protocol: null, listen_port: 15_432, server_name: null })])

        const cell = cells(wrapper)[0]!
        expect(cell.attributes('data-kind')).toBe('urls')
        expect(cell.text()).toBe('1 URL')
        await cell.trigger('mouseenter')
        await vi.waitFor(() => expect(document.querySelector('[data-testid="containers-urls-address"]')?.textContent?.trim()).toBe('192.0.2.10:15432'))
      })

      it('enables the globe only for a container with a published port', async () => {
        const unknown = container({ name: 'example-a-1', service: 'a' })
        const none = container({ name: 'example-b-1', service: 'b', ports: [] })
        const zero = container({ name: 'example-c-1', service: 'c', ports: [port(0)] })
        const wrapper = await mountProject([unknown, none, zero, webC])

        const buttons = globes(wrapper)
        expect(buttons).toHaveLength(4)
        expect(buttons.map(button => button.attributes('disabled') !== undefined)).toEqual([true, true, true, false])
        expect(buttons[3]!.attributes('aria-label')).toBe('Public URLs')
      })

      it('puts the globe between Restart and Logs', async () => {
        const wrapper = await mountProject([webC])

        const labels = wrapper.findAll('[data-testid="containers-table"] tbody tr')[0]!.findAll('button').map(button => button.attributes('aria-label'))
        expect(labels).toEqual(['heading.hosting.containers.service.stop', 'heading.hosting.containers.service.restart', 'Public URLs', 'heading.hosting.containers.logs.title'])
      })

      it('opens the dialog of one container from its globe, with its rules only and a select of its published ports', async () => {
        const wrapper = await mountProject([webC, dbC], [
          rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' }),
          rule({ id: 2, transport: 'tcp', upstream_port: 5432, upstream_protocol: null, listen_port: 15_432, server_name: null }),
          rule({ id: 3, upstream_port: 7777, listen_port: 80, server_name: 'other.example.com' }),
        ])

        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        expect(dialogText()).toContain('Public URLs: web')
        const rows = [...document.querySelectorAll('[data-testid="containers-urls-rule"]')].map(row => row.textContent ?? '')
        expect(rows).toHaveLength(1)
        expect(rows[0]).toContain('https://example.com/')
        expect(document.querySelector('[data-testid="containers-urls-quick-ports"]')).toBeNull()
        const select = portSelect(wrapper)
        expect(select.props('items')).toEqual([{ title: '8080', value: '8080' }, { title: '9090', value: '9090' }])
        expect(select.props('modelValue')).toBe('8080')
        // Edit and Remove of a rule stay.
        expect(document.querySelector('[data-testid="containers-urls-edit"]')).not.toBeNull()
        expect(document.querySelector('[data-testid="containers-urls-remove"]')).not.toBeNull()
      })

      it('shows the empty text of a container without rules', async () => {
        const wrapper = await mountProject([webC], [rule({ id: 3, upstream_port: 7777 })])

        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        expect(document.querySelector('[data-testid="containers-urls-empty"]')?.textContent).toContain('This container has no public URLs yet')
      })

      it('shows the globe and the container intro in the header', async () => {
        const wrapper = await mountProject([webC])

        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        // The icon sits in the title (`h6`), so the close X does not count; the modal gets the globe.
        expect(document.querySelector('[data-testid="containers-urls-dialog"] .v-card-title h6 .v-icon')).not.toBeNull()
        expect(wrapper.findAllComponents({ name: 'BasicModal' }).some(modal => modal.props('icon') === '$globe')).toBe(true)
        expect(dialogText()).toContain('Send traffic from an address on the internet to a port of this container.')
      })

      it('gives each rule a copy button: the link URL for HTTP, ip:port for TCP', async () => {
        const wrapper = await mountProject([webC, dbC], [
          rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' }),
          rule({ id: 2, transport: 'tcp', upstream_port: 8080, upstream_protocol: null, listen_port: 15_432, server_name: null }),
        ])

        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        const buttons = wrapper.findAllComponents({ name: 'CopyTextButton' })
        expect(buttons.map(button => button.props('text'))).toEqual(['https://example.com/', '192.0.2.10:15432'])
        expect(document.querySelectorAll('[data-testid="containers-urls-copy"]')).toHaveLength(2)
        expect(document.querySelector('[data-testid="containers-urls-rule"] a')?.getAttribute('href')).toBe('https://example.com/')
        // A stream address is plain text, not a link.
        expect(document.querySelectorAll('[data-testid="containers-urls-rule"]')[1]!.querySelector('a')).toBeNull()
      })

      it('closes the dialog with the footer Cancel', async () => {
        const wrapper = await mountProject([webC])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        dialogButton('button.cancel').click()
        await flushPromises()

        expect(wrapper.findAllComponents({ name: 'VDialog' })[2]!.props('modelValue')).toBe(false)
      })

      it('leaves edit mode with Cancel edit and keeps the dialog open', async () => {
        const wrapper = await mountProject([webC], [rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' })])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        ;(document.querySelector('[data-testid="containers-urls-edit"]') as HTMLElement).click()
        await flushPromises()
        const cancelEdit = document.querySelector('[data-testid="containers-urls-cancel-edit"]') as HTMLElement
        expect(cancelEdit.textContent?.trim()).toBe('Cancel edit')
        cancelEdit.click()
        await flushPromises()

        expect(document.querySelector('[data-testid="containers-urls-form-title"]')?.textContent).toContain('Add a public URL')
        expect(document.querySelector('[data-testid="containers-urls-cancel-edit"]')).toBeNull()
        expect(wrapper.findAllComponents({ name: 'VDialog' })[2]!.props('modelValue')).toBe(true)
      })

      it('shows the remove button without the error colour and ties each label to its field', async () => {
        const wrapper = await mountProject([webC], [rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' })])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        const remove = document.querySelector('[data-testid="containers-urls-remove"]')!
        expect(remove.querySelector('.text-error')).toBeNull()
        expect(remove.className).not.toContain('error')
        for (const [label, id] of [['Container port', 'containers-urls-container-port-input'], ['Protocol', 'containers-urls-transport-input'], ['Domain', 'containers-urls-domain-input'], ['Listen port', 'containers-urls-listen-port-input']] as const) {
          const element = document.querySelector(`label[for="${CSS.escape(id)}"]`)
          expect(element?.textContent?.trim()).toBe(label)
          const field = document.querySelector(`#${CSS.escape(id)}`)
          expect(field).not.toBeNull()
          // The label comes before its field in the page, so it shows above it.
          expect(element!.compareDocumentPosition(field!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
        }
      })

      it('names the copy, edit and remove buttons of a rule with its address', async () => {
        const wrapper = await mountProject([webC], [
          rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' }),
          rule({ id: 2, upstream_port: 8080, listen_port: 443, server_name: 'other.example.com' }),
        ])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        const names = (testid: string): Array<string | null> =>
          [...document.querySelectorAll(`[data-testid="${CSS.escape(testid)}"]`)].map(element => element.getAttribute('aria-label'))
        expect(names('containers-urls-copy')).toEqual(['Copy address: https://example.com/', 'Copy address: https://other.example.com/'])
        expect(names('containers-urls-edit')).toEqual(['Edit: https://example.com/', 'Edit: https://other.example.com/'])
        expect(names('containers-urls-remove')).toEqual(['button.remove: https://example.com/', 'button.remove: https://other.example.com/'])
      })

      it('escapes the service name in the title', async () => {
        const wrapper = await mountProject([container({ service: '<b>x</b>', ports: [port(8080)] })])

        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        expect(dialogText()).toContain('Public URLs: <b>x</b>')
        expect(document.querySelector('[data-testid="containers-urls-dialog"] b')).toBeNull()
      })

      it('adds an HTTP rule on listen port 443 to the selected published port', async () => {
        const wrapper = await mountProject([webC])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()
        expect(listenPort()).toBe('443')

        await chooseContainerPort(wrapper, '9090')
        // HTTP keeps 443 whatever the container port is.
        expect(listenPort()).toBe('443')
        dialogButton(ADD_URL).click()
        await flushPromises()

        expect(createProxyRule).toHaveBeenCalledWith(1, {
          transport: 'http',
          listen_ip: null,
          listen_port: 443,
          server_name: 'example.com',
          upstream_host: 'example',
          upstream_port: 9090,
          upstream_protocol: 'http',
          enabled: true,
        })
      })

      it('lets the TCP listen port follow the transport and the container port until a listen port is typed', async () => {
        const wrapper = await mountProject([webC])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()

        await chooseTransport(wrapper, 'tcp')
        expect(listenPort()).toBe('8080')
        await chooseContainerPort(wrapper, '9090')
        expect(listenPort()).toBe('9090')
        await chooseTransport(wrapper, 'http')
        expect(listenPort()).toBe('443')
        await chooseTransport(wrapper, 'udp')
        expect(listenPort()).toBe('9090')

        await typeInto('containers-urls-listen-port', '15000')
        await chooseContainerPort(wrapper, '8080')
        await chooseTransport(wrapper, 'tcp')
        expect(listenPort()).toBe('15000')

        dialogButton(ADD_URL).click()
        await flushPromises()
        expect(createProxyRule).toHaveBeenCalledWith(1, expect.objectContaining({ transport: 'tcp', listen_port: 15_000, upstream_port: 8080, server_name: null }))
      })

      it('starts the next URL again from the first published port and the default listen port', async () => {
        const wrapper = await mountProject([webC])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()
        await chooseContainerPort(wrapper, '9090')

        dialogButton(ADD_URL).click()
        await flushPromises()

        expect(portSelect(wrapper).props('modelValue')).toBe('8080')
        expect(listenPort()).toBe('443')
      })

      it('opens the dialog of the container from the number of URLs', async () => {
        const wrapper = await mountProject([webC, dbC], [
          rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' }),
          rule({ id: 2, upstream_port: 9090, listen_port: 80, server_name: 'two.example.com' }),
        ])

        await wrapper.get('[data-testid="containers-urls-count"]').trigger('click')
        await flushPromises()

        expect(dialogText()).toContain('Public URLs: web')
        expect(document.querySelectorAll('[data-testid="containers-urls-rule"]')).toHaveLength(2)
      })

      it('shows the shared button while a container has unknown ports and opens the project dialog', async () => {
        const wrapper = await mountProject([container(), dbC])

        expect(sharedButton(wrapper).exists()).toBe(true)
        await sharedButton(wrapper).trigger('click')
        await flushPromises()

        // The project dialog: the project title, the number field and the quick picks.
        expect(dialogText()).toContain('Public URLs (example.com)')
        expect(document.querySelector('[data-testid="containers-urls-container-port"] input')).not.toBeNull()
        expect(document.querySelector('[data-testid="containers-urls-quick-ports"]')).not.toBeNull()
      })

      it('hides the shared button when every port is known and every rule matches a container', async () => {
        const wrapper = await mountProject([webC, dbC], [rule({ id: 1, upstream_port: 8080 }), rule({ id: 2, upstream_port: 5432 })])

        expect(sharedButton(wrapper).exists()).toBe(false)
        expect(wrapper.find('.page-title__filter-controls [data-testid="containers-actions-button"]').exists()).toBe(true)
      })

      it('shows the shared button for a rule that matches no container', async () => {
        const wrapper = await mountProject([webC, dbC], [rule({ id: 1, upstream_port: 8080 }), rule({ id: 4, upstream_port: 7777 })])

        expect(sharedButton(wrapper).exists()).toBe(true)
        await sharedButton(wrapper).trigger('click')
        await flushPromises()
        expect(document.querySelectorAll('[data-testid="containers-urls-rule"]')).toHaveLength(2)
      })

      it('shows the shared button when the project has no container, so a URL can still be added', async () => {
        const wrapper = await mountProject([])

        expect(sharedButton(wrapper).exists()).toBe(true)
      })

      it('shows Ports unknown, disabled globes and the shared button for a list without ports (Engine 2.5.0, G50)', async () => {
        const wrapper = await mountProject([container(), container({ name: 'example-db-1', service: 'db' })])

        expect(cells(wrapper).map(cell => cell.text())).toEqual(['Ports unknown', 'Ports unknown'])
        expect(globes(wrapper).map(button => button.attributes('disabled') !== undefined)).toEqual([true, true])
        expect(sharedButton(wrapper).exists()).toBe(true)
      })

      it('keeps the form of an open container dialog through a poll and moves a dropped port to the first one left', async () => {
        vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
        const wrapper = await mountProject([webC])
        await globes(wrapper)[0]!.trigger('click')
        await flushPromises()
        await chooseTransport(wrapper, 'tcp')
        await chooseContainerPort(wrapper, '9090')
        await typeInto('containers-urls-listen-port', '15000')

        // The poll answers the same ports: nothing moves.
        vi.advanceTimersByTime(15_000)
        await flushPromises()
        expect(dialogText()).toContain('Public URLs: web')
        expect(portSelect(wrapper).props('modelValue')).toBe('9090')
        expect(listenPort()).toBe('15000')

        // The next poll no longer reports 9090: Add must not send it.
        vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers: [container({ ports: [port(8080)] })] }])
        vi.advanceTimersByTime(15_000)
        await flushPromises()
        expect(portSelect(wrapper).props('items')).toEqual([{ title: '8080', value: '8080' }])
        expect(portSelect(wrapper).props('modelValue')).toBe('8080')
        expect(listenPort()).toBe('15000')
      })

      it('has no column, no globe and no shared button without the proxy routing privilege', async () => {
        const wrapper = await mountProject([container(), webC], [], {}, ['hosting.manage_containers'])

        expect(wrapper.get('[data-testid="containers-table"]').text()).not.toContain('Public URLs')
        expect(cells(wrapper)).toHaveLength(0)
        expect(globes(wrapper)).toHaveLength(0)
        expect(sharedButton(wrapper).exists()).toBe(false)
        expect(listProxyRules).not.toHaveBeenCalled()
      })

      it('shows Public URLs in the mobile card and keeps CPU and Memory on their own values', async () => {
        const innerWidth = window.innerWidth
        try {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 500 })
          vi.mocked(listContainerMetrics).mockResolvedValue([metric('example-web-1', 12.5, 256 * 1024 * 1024)])
          const wrapper = await mountProject([webC], [rule({ id: 1, upstream_port: 8080, listen_port: 443, server_name: 'example.com' })], { instanceId: 9 })

          const row = wrapper.findAll('[data-testid="containers-table"] tbody tr')[0]!
          const fields = Object.fromEntries(row.findAll('.mobile-table-item__row').map(field => [
            field.find('.mobile-table-item__header').text(),
            field.find('.mobile-table-item__value').text(),
          ]))
          // The mobile field shows the count, as the table cell does (the addresses are in its tooltip).
          expect(fields['Public URLs']).toBe('1 URL')
          expect(fields.CPU).toBe('12.5%')
          expect(fields.Memory).toBe('256 MB')
          expect(fields.Uptime).toBe('2 hours')
        } finally {
          Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: innerWidth })
        }
      })
    })

    it('opens after the legacy overlay, with the legacy transition, and closes it on an overlay click (kit-dialog-hosting)', async () => {
      const { wrapper } = await mountContainers(proxyService(), host)
      await openDialog(wrapper)

      const overlay = expectOverlayBeforeCard('.v-overlay__content > .v-card')
      expectLegacyTransition(wrapper)
      await clickOverlay(overlay)

      expect(urlsDialogOpen(wrapper)).toBe(false)
    })
  })
})

describe('tabela (kit-data-table)', () => {
  const originalWidth = window.innerWidth

  beforeEach(() => {
    vi.resetAllMocks()
    window.innerWidth = 1600
    vi.mocked(listContainerGroups).mockResolvedValue([exampleGroup])
  })

  afterEach(() => {
    for (const wrapper of mounted.splice(0)) {
      wrapper.unmount()
    }
    window.innerWidth = originalWidth
  })

  const projectService = () => makeService({ id: 5, privileges: ['hosting.manage_containers'], server_accounts: [{ id: 11 }] })

  async function mountProject () {
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper: VueWrapper = await mountKit(ContainersView, { props: { service: projectService(), variant: 'project' }, global: { plugins: [pinia] } })
    mounted.push(wrapper)
    await flushPromises()
    return wrapper
  }

  const services = (wrapper: VueWrapper) => wrapper.findAll('[data-testid="containers-table"] tbody tr').map(row => row.findAll('td')[0]!.text())
  const header = (wrapper: VueWrapper, title: string) => wrapper.findAll('[data-testid="containers-table"] tr.custom-sort .custom-sort__item').find(cell => cell.text().includes(title))!

  it('lists a row per container with the service, the image, the state chip and the uptime', async () => {
    const { wrapper } = await mountContainers()

    expect(services(wrapper)).toEqual(['web', 'db', 'worker'])
    const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
    const cells = rows[0]!.findAll('td').map(cell => cell.text())
    expect(cells.slice(0, 4)).toEqual(['web', 'nginx:1.27', 'running', '2 hours'])
    expect(rows[0]!.find('.v-chip').text()).toBe('running')
    expect(rows[1]!.find('.v-chip').text()).toBe('exited')
    expect(rows[2]!.find('.v-chip').text()).toBe('restarting')
    // Service, Image, State, Uptime and the actions: no Ports column.
    expect(rows[0]!.findAll('td')).toHaveLength(5)
  })

  it('sorts by the clicked Image header', async () => {
    const { wrapper } = await mountContainers()

    await header(wrapper, 'heading.hosting.containers.col.image').trigger('click')
    await flushPromises()

    expect(services(wrapper)).toEqual(['web', 'db', 'worker'])
    await header(wrapper, 'heading.hosting.containers.col.image').trigger('click')
    await flushPromises()
    expect(services(wrapper)).toEqual(['worker', 'db', 'web'])
  })

  it('sorts by the clicked Service header and flips the direction on the second click, and does not sort by State', async () => {
    const { wrapper } = await mountContainers()

    await header(wrapper, 'heading.hosting.containers.col.service').trigger('click')
    await flushPromises()
    expect(services(wrapper)).toEqual(['db', 'web', 'worker'])

    await header(wrapper, 'heading.hosting.containers.col.service').trigger('click')
    await flushPromises()
    expect(services(wrapper)).toEqual(['worker', 'web', 'db'])

    await header(wrapper, 'heading.hosting.containers.col.state').trigger('click')
    await flushPromises()
    expect(services(wrapper)).toEqual(['worker', 'web', 'db'])
  })

  it('sorts the table of one group without touching the table of another group, and keeps the sort through a header keypress', async () => {
    // The sort is view state per group (`sorts` by account id).
    const other: ContainerGroup = { account: { id: 12, username: 'other', domain: 'other.test' }, containers: [web, db, worker] }
    vi.mocked(listContainerGroups).mockResolvedValue([exampleGroup, other])
    const { wrapper } = await mountContainers()
    const tables = () => wrapper.findAll('[data-testid="containers-table"]')
    const servicesOf = (index: number) => tables()[index]!.findAll('tbody tr').map(row => row.findAll('td')[0]!.text())
    const serviceHeader = (index: number) => tables()[index]!.findAll('tr.custom-sort .custom-sort__item').find(cell => cell.text().includes('heading.hosting.containers.col.service'))!

    expect(tables()).toHaveLength(2)
    await serviceHeader(0).trigger('click')
    await flushPromises()
    expect(servicesOf(0)).toEqual(['db', 'web', 'worker'])
    expect(servicesOf(1)).toEqual(['web', 'db', 'worker'])

    await serviceHeader(1).trigger('keydown', { key: 'Enter' })
    await serviceHeader(1).trigger('keydown', { key: 'Enter' })
    await flushPromises()
    expect(servicesOf(1)).toEqual(['worker', 'web', 'db'])
    expect(servicesOf(0)).toEqual(['db', 'web', 'worker'])
  })

  it('lists every container with no footer and no pagination', async () => {
    const many = Array.from({ length: 12 }, (_, index) => container({ name: `example-svc${index + 1}-1`, service: `svc${index + 1}` }))
    vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers: many }])

    const { wrapper } = await mountContainers()

    expect(wrapper.findAll('[data-testid="containers-table"] tbody tr')).toHaveLength(12)
    expect(wrapper.find('.data-iterator-footer').exists()).toBe(false)
    expect(wrapper.find('.v-pagination').exists()).toBe(false)
  })

  it('enables the actions by the container state and runs the chosen one for its row', async () => {
    const { wrapper } = await mountContainers()

    const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
    const exited = rows[1]!.findAll('td').at(-1)!.findAll('button')
    expect(exited[0]!.attributes('disabled')).toBeUndefined()
    expect(exited[1]!.attributes('disabled')).toBeDefined()
    await exited[0]!.trigger('click')
    await flushPromises()

    expect(serviceAction).toHaveBeenCalledWith(1, 11, 'db', 'start')
  })

  it('shows the empty text in the table of a group without containers, with no header', async () => {
    vi.mocked(listContainerGroups).mockResolvedValue([{ ...exampleGroup, containers: [] }])

    const { wrapper } = await mountContainers()

    expect(wrapper.get('[data-testid="containers-table"]').text()).toContain('No Containers Found')
    expect(wrapper.findAll('[data-testid="containers-table"] tbody tr .v-chip')).toHaveLength(0)
  })

  it('shows the project table with the rows of its group and the same sort', async () => {
    vi.mocked(listContainerGroups).mockResolvedValue([{ account: { id: 11, username: 'example', domain: 'example.com' }, containers: [web, db] }])

    const wrapper = await mountProject()

    expect(services(wrapper)).toEqual(['web', 'db'])
    await header(wrapper, 'heading.hosting.containers.col.service').trigger('click')
    await flushPromises()
    expect(services(wrapper)).toEqual(['db', 'web'])
  })

  it('shows the skeleton instead of the rows in the project table on the first load, and the empty text without a group', async () => {
    vi.mocked(listContainerGroups).mockReturnValue(new Promise(() => {}))
    const loading = await mountProject()
    expect(loading.findComponent(LogsTableSkeletonItem).exists()).toBe(true)
    expect(loading.findAll('[data-testid="containers-table"] tbody .v-chip')).toHaveLength(0)
    loading.unmount()
    mounted.splice(mounted.indexOf(loading), 1)

    vi.mocked(listContainerGroups).mockResolvedValue([])
    const empty = await mountProject()
    expect(empty.get('[data-testid="containers-table"]').text()).toContain('No Containers Found')
  })

  it('lays each container out as a card of labelled fields on a narrow screen, with the actions in the card', async () => {
    window.innerWidth = 500
    const { wrapper } = await mountContainers()

    const rows = wrapper.findAll('[data-testid="containers-table"] tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0]!.findAll('.mobile-table-item__header').length).toBeGreaterThan(0)
    expect(rows[0]!.text()).toContain('web')
    // Start/Stop, Restart and Logs.
    expect(rows[0]!.findAll('button')).toHaveLength(3)
  })

  it('sorts by the Service label of a card on a narrow screen and flips the direction on the second click', async () => {
    window.innerWidth = 500
    const { wrapper } = await mountContainers()
    const label = () => wrapper.findAll('[data-testid="containers-table"] tbody tr')[0]!.findAll('.mobile-table-item__header')[0]!
    const cardServices = () => wrapper.findAll('[data-testid="containers-table"] tbody tr').map(row => row.findAll('.mobile-table-item__value')[0]!.text())

    await label().trigger('click')
    await flushPromises()
    expect(cardServices()).toEqual(['db', 'web', 'worker'])

    await label().trigger('click')
    await flushPromises()
    expect(cardServices()).toEqual(['worker', 'web', 'db'])
  })
})
