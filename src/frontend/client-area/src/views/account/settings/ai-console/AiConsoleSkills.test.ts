import type { ConsoleSettingsState, SkillUpdates } from '@/entities/ai-console/ai-console-settings.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as settingsApi from '@/entities/ai-console/ai-console-settings.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import AiConsoleSkills from './AiConsoleSkills.vue'

vi.mock('@/entities/ai-console/ai-console-settings.api', () => ({
  getConsoleSettings: vi.fn(),
  updateConsoleSettings: vi.fn(),
  listModels: vi.fn(),
  updateSkillUpdates: vi.fn(),
  checkSkillUpdates: vi.fn(),
}))

const COMMIT = '0e0b7744c1d2e3f4a5b6c7d8e9f0011223344556'

function updates (overrides: Partial<SkillUpdates> = {}): SkillUpdates {
  return {
    enabled: true,
    repository: 'panelalpha/agent-skills',
    ref: 'main',
    path: 'panel/skills',
    url: 'https://github.com/panelalpha/agent-skills/tree/main/panel/skills',
    commit: COMMIT,
    commit_url: `https://github.com/panelalpha/agent-skills/tree/${COMMIT}/panel/skills`,
    active: true,
    synced_at: '2026-11-27T10:15:00+00:00',
    checked_at: '2026-11-27T11:15:00+00:00',
    error: null,
    rejected: [],
    ...overrides,
  }
}

function state (skillUpdates: Partial<SkillUpdates> = {}, overrides: Partial<ConsoleSettingsState> = {}): ConsoleSettingsState {
  return {
    provider: { driver: 'anthropic', model: 'claude', compaction_model: null, url: null, has_key: true, configured: true },
    drivers: ['anthropic'],
    can_configure: true,
    compaction: { enabled: true, context_window: 128_000, threshold: 0.75, compact_at: 96_000 },
    skills: [
      { name: 'build-from-scratch', description: 'Build an app from nothing.', source: 'built-in' },
      { name: 'deploy-app', description: 'Deploy an app.', source: 'panelalpha' },
      { name: 'my-checklist', description: 'Our own checklist.', source: 'custom' },
    ],
    skill_updates: updates(skillUpdates),
    ...overrides,
  }
}

async function mountCard (initial: ConsoleSettingsState = state()) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(AiConsoleSkills, { props: { state: initial }, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

describe('AiConsoleSkills', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('lists every skill with its source', async () => {
    const wrapper = await mountCard()

    const rows = wrapper.findAll('[data-testid="ai-console-skill"]')
    expect(rows.map(row => row.find('.ai-skills-item__name').text())).toEqual(['build-from-scratch', 'deploy-app', 'my-checklist'])
    expect(rows.map(row => row.get('[data-testid="ai-console-skill-source"]').text())).toEqual([
      'heading.aiConsole.skills.source.builtIn',
      'heading.aiConsole.skills.source.panelalpha',
      'heading.aiConsole.skills.source.custom',
    ])
    expect(rows[1]!.text()).toContain('Deploy an app.')
    expect(rows[1]!.get('[data-testid="ai-console-skill-source"]').classes()).toContain('status-label--primary')
  })

  it('says when there are no skills', async () => {
    const wrapper = await mountCard(state({}, { skills: [] }))

    expect(wrapper.find('[data-testid="ai-console-skills-list"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ai-console-skills-empty"]').text()).toBe('heading.aiConsole.skills.none')
  })

  it('shows the switch, the source on GitHub, the commit and the times', async () => {
    const wrapper = await mountCard()

    expect(wrapper.get('[data-testid="ai-console-skills-updates"] input').element).toHaveProperty('checked', true)
    const source = wrapper.get('[data-testid="ai-console-skills-source"]')
    expect(source.text()).toBe('panelalpha/agent-skills/panel/skills')
    expect(source.attributes('href')).toBe('https://github.com/panelalpha/agent-skills/tree/main/panel/skills')
    expect(source.attributes('rel')).toBe('noopener noreferrer')
    const commit = wrapper.get('[data-testid="ai-console-skills-commit"] a')
    expect(commit.text()).toBe('0e0b774')
    expect(commit.attributes('href')).toBe(`https://github.com/panelalpha/agent-skills/tree/${COMMIT}/panel/skills`)
    expect(wrapper.get('[data-testid="ai-console-skills-synced"]').text()).toMatch(/^2026-11-27 \d\d:15$/)
    expect(wrapper.get('[data-testid="ai-console-skills-checked"]').text()).toMatch(/^2026-11-27 \d\d:15$/)
    expect(wrapper.find('[data-testid="ai-console-skills-error"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="ai-console-skills-check"]').attributes('disabled')).toBeUndefined()
  })

  it('shows no commit before the first download, the last error and the skipped skills', async () => {
    const wrapper = await mountCard(state({
      commit: null,
      commit_url: null,
      synced_at: null,
      error: 'The repository has no panel/skills folder at 376fbe9; nothing was changed.',
      rejected: [{ name: 'Bad_Name', reason: 'The folder name must be lowercase letters, digits and hyphens (at most 64).' }],
    }))

    expect(wrapper.get('[data-testid="ai-console-skills-commit"]').text()).toBe('heading.aiConsole.skills.noCommit')
    expect(wrapper.get('[data-testid="ai-console-skills-synced"]').text()).toBe('heading.aiConsole.skills.never')
    expect(wrapper.get('[data-testid="ai-console-skills-error"]').text()).toBe('heading.aiConsole.skills.error')
    expect(wrapper.get('[data-testid="ai-console-skills-rejected"]').text()).toContain('Bad_Name: The folder name must be lowercase')
  })

  it('turns the updates off at once and hands the new state up', async () => {
    const off = state({ enabled: false, active: false })
    vi.mocked(settingsApi.updateSkillUpdates).mockResolvedValue(off)
    const wrapper = await mountCard()

    await wrapper.get('[data-testid="ai-console-skills-updates"] input').setValue(false)
    await flushPromises()

    expect(settingsApi.updateSkillUpdates).toHaveBeenCalledWith(false)
    expect(wrapper.emitted('updated')).toEqual([[off]])
  })

  it('disables Check for updates while the updates are off', async () => {
    const wrapper = await mountCard(state({ enabled: false }))

    expect(wrapper.get('[data-testid="ai-console-skills-updates"] input').element).toHaveProperty('checked', false)
    expect(wrapper.get('[data-testid="ai-console-skills-check"]').attributes('disabled')).toBeDefined()
  })

  it('checks for updates, hands the new state up and says how it ended', async () => {
    const next = state({ commit: 'f'.repeat(40) })
    vi.mocked(settingsApi.checkSkillUpdates).mockResolvedValue({ state: next, result: { status: 'updated', message: '4 skills installed from fffffff.', commit: 'f'.repeat(40) } })
    const wrapper = await mountCard()

    await wrapper.get('[data-testid="ai-console-skills-check"]').trigger('click')
    await flushPromises()

    expect(settingsApi.checkSkillUpdates).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('updated')).toEqual([[next]])
    expect(useAlertsStore().activeAlerts.map(alert => alert.successMessage)).toEqual(['4 skills installed from fffffff.'])
  })

  it('leaves a failed check to the error line, and shows a refused request as an alert', async () => {
    const failed = state({ error: 'GitHub could not be reached.' })
    vi.mocked(settingsApi.checkSkillUpdates).mockResolvedValueOnce({ state: failed, result: { status: 'failed', message: 'GitHub could not be reached.', commit: null } })
    const wrapper = await mountCard()

    await wrapper.get('[data-testid="ai-console-skills-check"]').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('updated')).toEqual([[failed]])
    expect(useAlertsStore().activeAlerts).toEqual([])

    vi.mocked(settingsApi.checkSkillUpdates).mockRejectedValueOnce({ response: { status: 429, data: { message: 'Too Many Attempts.' } } })
    await wrapper.get('[data-testid="ai-console-skills-check"]').trigger('click')
    await flushPromises()
    expect(useAlertsStore().activeAlerts.map(alert => alert.success)).toEqual([false])
  })

  it('hides the updates section on a server that does not send them', async () => {
    const wrapper = await mountCard(state({}, { skill_updates: undefined }))

    expect(wrapper.find('[data-testid="ai-console-skills-list"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ai-console-skills-updates"]').exists()).toBe(false)
  })
})
