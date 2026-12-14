import type { VueWrapper } from '@vue/test-utils'
import type { InstanceResource } from '@/entities/project/instance-resource'
import type { ProjectSource } from '@/entities/project/project-source.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as instanceApi from '@/views/projects/project/instance.api'
import * as projectSourceApi from '@/entities/project/project-source.api'
import { emit } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { formatDate } from '@/shared/time/date-format'
import { fromNow } from '@/shared/time/from-now'
import AppButton from '@/shared/ui/buttons/AppButton.vue'
import { mountKit } from '@/test/mount-kit'
import FilesSourceInfoCard from './FilesSourceInfoCard.vue'
import GitSourceInfoCard from './GitSourceInfoCard.vue'

const push = vi.fn()

vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/projects/9/general', params: { id: '9' } }),
  useRouter: () => ({ push }),
}))

vi.mock('@/views/projects/project/instance.api', () => ({
  getGitSourceStatus: vi.fn(),
}))

vi.mock('@/entities/project/project-source.api', () => ({
  getProjectSource: vi.fn(),
  forgetProjectSource: vi.fn(),
}))

// `GET /instances/9/source` answer; `null` = the request gave no data (the cards fall back to the payload).
function mockSource (value: ProjectSource | null | Error): void {
  if (value instanceof Error) {
    vi.mocked(projectSourceApi.getProjectSource).mockRejectedValue(value)
    return
  }
  vi.mocked(projectSourceApi.getProjectSource).mockResolvedValue(value)
}

// The kit maps t(key) to the key (or to the `defaultValue` the card gives), so the assertions name legacy keys, not English copy.
const SOURCE = 'heading.instance.siteDetails.source'
const DEPLOYED_AT = '2026-10-20T12:34:56.000000Z'

interface Options {
  connected?: boolean
  redeploy?: boolean
  manageGit?: boolean
  manageContainers?: boolean
  isContainer?: boolean
  owner?: boolean
  database?: boolean
  source?: Record<string, unknown>
  details?: Record<string, unknown>
}

function makeInstance (options: Options = {}): InstanceResource {
  return {
    id: 9,
    git_repository: options.connected ? { connected: true, id: 3, repo_url: 'https://github.com/acme/site.git', branch: 'main', commits_behind: 0, last_deployed_commit_hash: null } : null,
    source: {
      repo_name: 'acme/site',
      branch: 'develop',
      database: options.database ? { present: true, label: 'MariaDB 11' } : { present: false },
      ...options.source,
    },
    details: options.details ?? {},
    type: 'custom',
    isContainer: options.isContainer ?? true,
    isOwner: () => options.owner ?? false,
    hasRedeployPrivilege: () => options.redeploy ?? true,
    hasManageGitPrivilege: () => options.manageGit ?? true,
    hasManageContainersPrivilege: () => options.manageContainers ?? true,
  } as unknown as InstanceResource
}

// The panel offers (or not) the Containers section: `hosting_sections` of `/home`.
function seedSession (hostingSections: string[] = ['file-manager', 'containers']): void {
  setActivePinia(createPinia())
  const app = editionApp('single-server-community', { hosting_sections: hostingSections })
  useSessionStore().hydrateHome({ app } as never)
}

const stubs = { 'router-link': { template: '<a class="router-link-stub"><slot /></a>' } }

// The text of the status chip in the title row; `null` when the card shows none.
function chipOf (wrapper: VueWrapper): string | null {
  const chip = wrapper.find('.v-card-title .status-label')
  return chip.exists() ? chip.text() : null
}

function rowOf (wrapper: VueWrapper, label: string) {
  const row = wrapper.findAll('.source-info-row').find(item => item.get('.source-info-row__label').text() === label)
  if (!row) {
    throw new Error(`No row "${label}"`)
  }
  return row
}

// The link of the Manage row button (`to` falls through AppButton to the v-btn; there is no router in the kit mount).
function manageLink (wrapper: VueWrapper): unknown {
  return wrapper.findAllComponents(AppButton).find(button => button.text() === 'button.manage')?.vm.$attrs.to
}

describe('GitSourceInfoCard', () => {
  beforeEach(() => {
    seedSession()
    vi.clearAllMocks()
    // clearAllMocks keeps implementations: start every test from the same /git answer.
    vi.mocked(instanceApi.getGitSourceStatus).mockReset().mockResolvedValue({ commits_behind: null })
    mockSource(null)
  })

  it('offers the manage button for a project without a connected repository and opens the page', async () => {
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBeNull()
    expect(rowOf(wrapper, `${SOURCE}.repository`).get('.source-info-row__value').text()).toBe('acme/site, develop')
    expect(rowOf(wrapper, `${SOURCE}.database`).text()).toContain(`${SOURCE}.database.notCreated`)
    expect(instanceApi.getGitSourceStatus).not.toHaveBeenCalled()
    expect(wrapper.get('.v-card-actions .v-btn').text()).toBe('button.manageGit')
    await wrapper.get('.v-card-actions .v-btn').trigger('click')
    expect(push).toHaveBeenCalledWith({ name: 'project-git', params: { id: 9 } })
    wrapper.unmount()
  })

  it('shows no chip and no action for a project without a connected repository and without manage_git', async () => {
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ manageGit: false }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBeNull()
    expect(wrapper.find('.v-card-actions').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows no commit chip while /git is held, and the database skeleton until the first /source answer', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockReturnValue(new Promise(() => undefined))
    vi.mocked(projectSourceApi.getProjectSource).mockReturnValue(new Promise(() => undefined))
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true, database: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBeNull()
    expect(rowOf(wrapper, `${SOURCE}.database`).find('.source-info-row__skeleton').exists()).toBe(true)
    expect(rowOf(wrapper, `${SOURCE}.database`).find('.v-btn').exists()).toBe(false)
    wrapper.unmount()
  })

  it('3 commits behind: warning chip "3 new commits" and the "Deploy New Commits" button', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 3 })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe('3 new commits')
    expect(wrapper.get('.v-card-title .status-label').classes()).toContain('status-label--warning')
    expect(wrapper.get('.v-card-actions .v-btn').text()).toBe('Deploy New Commits')
    wrapper.unmount()
  })

  it('1 commit behind: "1 new commit"', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 1 })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe('1 new commit')
    wrapper.unmount()
  })

  it('up to date: success chip, "Redeploy" and the redeploy request', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 0 })
    const instance = makeInstance({ connected: true, database: true })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe(`${SOURCE}.upToDate`)
    expect(wrapper.get('.v-card-title .status-label').classes()).toContain('status-label--success')
    expect(wrapper.text()).toContain('MariaDB 11')
    expect(wrapper.get('.v-card-actions .v-btn').text()).toBe('button.redeploy')
    await wrapper.get('.v-card-actions .v-btn').trigger('click')
    expect(wrapper.emitted('action-redeploy')?.[0]).toEqual([instance])
    wrapper.unmount()
  })

  it('a failed /git request shows no chip', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockRejectedValue(new Error('boom'))
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBeNull()
    expect(wrapper.text()).not.toContain('upToDate')
    expect(wrapper.text()).not.toContain('new commit')
    wrapper.unmount()
  })

  it('a running deploy shows the "Deploying..." chip and disables the redeploy button', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 3 })
    mockSource({ available: true, last_deploy: { status: 'running', finished_at: DEPLOYED_AT } })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe(`${SOURCE}.deploying`)
    expect(wrapper.get('.v-card-actions .v-btn').attributes('disabled')).toBeDefined()
    expect(wrapper.find('.source-deploy-time').exists()).toBe(false)
    wrapper.unmount()
  })

  it('a failed deploy shows the "Last Deploy Failed" chip', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 0 })
    mockSource({ available: true, last_deploy: { status: 'failed' } })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe(`${SOURCE}.deployFailed`)
    expect(wrapper.get('.v-card-title .status-label').classes()).toContain('status-label--error')
    wrapper.unmount()
  })

  it('hides the action row without the redeploy privilege', async () => {
    vi.mocked(instanceApi.getGitSourceStatus).mockResolvedValue({ commits_behind: 3 })
    const wrapper = await mountKit(GitSourceInfoCard, {
      props: { instance: makeInstance({ connected: true, redeploy: false }) },
      global: { stubs },
    })
    await flushPromises()

    expect(chipOf(wrapper)).toBe('3 new commits')
    expect(wrapper.find('.v-card-actions').exists()).toBe(false)
    wrapper.unmount()
  })

  it('Repository row: owner/name, branch and the relative deploy time with the full date in a tooltip', async () => {
    mockSource({ available: true, last_deploy: { status: 'finished', finished_at: DEPLOYED_AT } })
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ connected: true }) }, global: { stubs }, attachTo: document.body })
    await flushPromises()

    const value = rowOf(wrapper, `${SOURCE}.repository`).get('.source-info-row__value')
    expect(value.text()).toBe(`acme/site, main, ${fromNow(DEPLOYED_AT)}`)
    expect(value.attributes('title')).toBe('acme/site')
    expect(projectSourceApi.getProjectSource).toHaveBeenCalledWith(9, { fresh: false })

    await value.get('.source-deploy-time').trigger('mouseenter')
    await new Promise(resolve => setTimeout(resolve, 300))
    await flushPromises()
    expect(document.body.querySelector('.v-overlay--active')?.textContent).toContain(formatDate(DEPLOYED_AT, { time: true }))
    wrapper.unmount()
  })

  it('Database row: the label, or "Not Created" without one', async () => {
    const created = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()
    expect(rowOf(created, `${SOURCE}.database`).get('.source-info-row__value').text()).toBe('MariaDB 11')
    created.unmount()

    const missing = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()
    expect(rowOf(missing, `${SOURCE}.database`).get('.source-info-row__value').text()).toBe(`${SOURCE}.database.notCreated`)
    missing.unmount()
  })

  it('Manage row button: shown with a database, the privilege, a container project and the containers section; the link opens Containers', async () => {
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()

    const button = rowOf(wrapper, `${SOURCE}.database`).get('.v-btn')
    expect(button.text()).toBe('button.manage')
    expect(manageLink(wrapper)).toBe('/projects/9/advanced/containers')
    wrapper.unmount()
  })

  it.each([
    ['no database', { database: false }, undefined],
    ['no containers privilege', { database: true, manageContainers: false }, undefined],
    ['not a container project', { database: true, isContainer: false }, undefined],
    ['the panel does not offer containers', { database: true }, ['file-manager']],
  ] as Array<[string, Options, string[] | undefined]>)('Manage row button hidden: %s', async (_name, options, sections) => {
    seedSession(sections)
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance(options) }, global: { stubs } })
    await flushPromises()

    expect(rowOf(wrapper, `${SOURCE}.database`).find('.v-btn').exists()).toBe(false)
    wrapper.unmount()
  })

  it('takes the database from /source and the payload when the Engine could not answer', async () => {
    mockSource({ available: true, database: { present: true, label: 'MySQL 8' } })
    const fromSource = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ database: false }) }, global: { stubs } })
    await flushPromises()
    expect(fromSource.text()).toContain('MySQL 8')
    fromSource.unmount()

    mockSource({ available: false })
    const fallback = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()
    expect(fallback.text()).toContain('MariaDB 11')
    fallback.unmount()
  })

  it('reads /source fresh when the instance changes', async () => {
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()
    vi.mocked(projectSourceApi.getProjectSource).mockClear()

    emit('instance-item-changed', { id: 9 })
    await flushPromises()

    expect(projectSourceApi.getProjectSource).toHaveBeenCalledWith(9, { fresh: true })
    wrapper.unmount()
  })

  it('shows the database skeleton until the first /source answer, then keeps the values on refresh', async () => {
    let answerFirst!: (value: ProjectSource) => void
    vi.mocked(projectSourceApi.getProjectSource).mockReturnValueOnce(new Promise<ProjectSource>(resolve => {
      answerFirst = resolve
    }))
    const wrapper = await mountKit(GitSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()

    expect(wrapper.find('.source-info-row__skeleton').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('MySQL 8')

    answerFirst({ available: true, database: { present: true, label: 'MySQL 8' } } as ProjectSource)
    await flushPromises()
    expect(wrapper.find('.source-info-row__skeleton').exists()).toBe(false)
    expect(wrapper.text()).toContain('MySQL 8')

    let answerRefresh!: (value: ProjectSource) => void
    vi.mocked(projectSourceApi.getProjectSource).mockReturnValueOnce(new Promise<ProjectSource>(resolve => {
      answerRefresh = resolve
    }))
    emit('instance-item-changed', { id: 9 })
    await flushPromises()
    expect(wrapper.find('.source-info-row__skeleton').exists()).toBe(false)
    expect(wrapper.text()).toContain('MySQL 8')

    answerRefresh({ available: true, database: { present: true, label: 'MySQL 9' } } as ProjectSource)
    await flushPromises()
    expect(wrapper.text()).toContain('MySQL 9')
    wrapper.unmount()
  })
})

describe('FilesSourceInfoCard', () => {
  beforeEach(() => {
    seedSession()
    vi.clearAllMocks()
    mockSource(null)
  })

  it('renders the stack label and the deployed chip with the relative time, and emits the upload request', async () => {
    mockSource({ available: true, stack: { label: 'Node.js' }, last_deploy: { status: 'finished', finished_at: DEPLOYED_AT } })
    const instance = makeInstance({
      details: { detected_stack: { label: 'Node.js' }, archive_size: 2048 },
      source: { last_deploy: { status: 'finished', finished_at: DEPLOYED_AT } },
    })
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe(`${SOURCE}.deployed`)
    expect(wrapper.get('.v-card-title .status-label').classes()).toContain('status-label--success')
    expect(rowOf(wrapper, `${SOURCE}.files`).get('.source-info-row__value').text()).toBe(`Node.js, ${fromNow(DEPLOYED_AT)}`)
    expect(wrapper.text()).not.toContain('2 KB')
    await wrapper.get('.v-card-actions .v-btn').trigger('click')
    expect(wrapper.emitted('action-upload-version')?.[0]).toEqual([instance])
    wrapper.unmount()
  })

  it('shows the deploying and the failed deploy chips from /source', async () => {
    mockSource({ available: true, last_deploy: { status: 'running' } })
    const deploying = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()
    expect(chipOf(deploying)).toBe(`${SOURCE}.deploying`)
    deploying.unmount()

    mockSource({ available: true, last_deploy: { status: 'failed' } })
    const failed = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()
    expect(chipOf(failed)).toBe(`${SOURCE}.deployFailed`)
    expect(failed.get('.v-card-title .status-label').classes()).toContain('status-label--error')
    failed.unmount()
  })

  it('says that a files project waits for its archive, and keeps the upload as the way out', async () => {
    mockSource({ available: true, stack: { label: 'Node.js' }, last_deploy: { status: 'running', finished_at: null, waiting_for_files: true } })
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()

    expect(chipOf(wrapper)).toBe(`${SOURCE}.waitingForFiles`)
    expect(wrapper.get('.v-card-title .status-label').classes()).toContain('status-label--gray')
    expect(rowOf(wrapper, `${SOURCE}.files`).get('.source-info-row__value').text()).toBe(`Node.js, ${SOURCE}.waitingForFilesHint`)
    expect(wrapper.text()).toContain('button.uploadNewVersion')
    wrapper.unmount()
  })

  it('falls back to the payload stack when /source fails, and to "Uploaded Archive" without a stack', async () => {
    mockSource(new Error('boom'))
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance({ details: { detected_stack: { label: 'PHP' } } }) }, global: { stubs } })
    await flushPromises()
    expect(rowOf(wrapper, `${SOURCE}.files`).get('.source-info-row__value').text()).toBe('PHP')
    wrapper.unmount()

    const plain = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()
    expect(rowOf(plain, `${SOURCE}.files`).get('.source-info-row__value').text()).toBe('Uploaded Archive')
    plain.unmount()
  })

  it('shows the database skeleton until the first /source answer', async () => {
    vi.mocked(projectSourceApi.getProjectSource).mockReturnValue(new Promise(() => undefined))
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()

    expect(wrapper.findAll('.source-info-row__skeleton')).toHaveLength(2)
    expect(chipOf(wrapper)).toBeNull()
    wrapper.unmount()
  })

  it('Manage row button follows the Containers rule', async () => {
    const shown = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance({ database: true }) }, global: { stubs } })
    await flushPromises()
    expect(rowOf(shown, `${SOURCE}.database`).get('.v-btn').text()).toBe('button.manage')
    expect(manageLink(shown)).toBe('/projects/9/advanced/containers')
    shown.unmount()

    const hidden = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance({ database: true, isContainer: false }) }, global: { stubs } })
    await flushPromises()
    expect(rowOf(hidden, `${SOURCE}.database`).find('.v-btn').exists()).toBe(false)
    hidden.unmount()
  })

  it('has no action row without the redeploy privilege', async () => {
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance({ redeploy: false }) }, global: { stubs } })

    expect(wrapper.find('.v-card-actions').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('source cards frame (kit-page-frame)', () => {
  beforeEach(() => {
    seedSession()
    vi.clearAllMocks()
    mockSource(null)
  })

  it('Git and Files: a quarter column, a card with the source title and the actions row', async () => {
    for (const card of [GitSourceInfoCard, FilesSourceInfoCard]) {
      const wrapper = await mountKit(card, { props: { instance: makeInstance() }, global: { stubs } })
      await flushPromises()

      expect(wrapper.get('.responsive-card').classes()).toEqual(expect.arrayContaining(['v-col--cols-12', 'v-col--cols-sm-6', 'v-col--cols-md-6', 'v-col--cols-xl-3']))
      expect(wrapper.get('.info-card__title-text').text()).toBe('heading.instance.siteDetails.source.title')
      expect(wrapper.find('.v-card-actions .v-btn').exists()).toBe(true)
      wrapper.unmount()
    }
  })

  it('puts the chip in the title row, next to the title', async () => {
    mockSource({ available: true, last_deploy: { status: 'failed' } })
    const wrapper = await mountKit(FilesSourceInfoCard, { props: { instance: makeInstance() }, global: { stubs } })
    await flushPromises()

    expect(wrapper.get('.v-card-title .info-card__title-text').text()).toBe('heading.instance.siteDetails.source.title')
    expect(wrapper.get('.v-card-title .status-label').text()).toBe(`${SOURCE}.deployFailed`)
    wrapper.unmount()
  })
})

describe('source cards have no source setting rows', () => {
  beforeEach(() => {
    seedSession()
    vi.clearAllMocks()
    vi.mocked(instanceApi.getGitSourceStatus).mockReset().mockResolvedValue({ commits_behind: null })
    mockSource(null)
  })

  it.each([['Git', GitSourceInfoCard], ['Files', FilesSourceInfoCard]])('%s card: shows no setting row', async (_name, card) => {
    const wrapper = await mountKit(card, { props: { instance: makeInstance({ owner: true }) }, global: { stubs } })
    await flushPromises()

    expect(wrapper.findAll('[data-testid^="source-setting-"]')).toHaveLength(0)
    expect(wrapper.text()).not.toContain(`${SOURCE}.settings.`)
    wrapper.unmount()
  })
})
