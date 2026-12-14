import { flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import AiConsoleIntro from './AiConsoleIntro.vue'

async function mountIntro (props: Record<string, unknown>) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/ai-console', component: { template: '<div />' } },
      { path: '/settings', component: { template: '<div />' } },
    ],
  })
  await router.push('/ai-console')
  const wrapper = await mountKit(AiConsoleIntro, { props: { skills: [], disabled: false, ...props }, global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

describe('AiConsoleIntro', () => {
  it('without a model, links whoever may set it to Settings > AI Console', async () => {
    const { wrapper, router } = await mountIntro({ configured: false, canConfigure: true })

    const card = wrapper.get('[data-testid="ai-console-not-configured"]')
    expect(card.text()).toContain('heading.aiConsole.notConfigured.canConfigure')
    const link = wrapper.get('a[data-testid="ai-console-set-up"]')
    expect(link.attributes('href')).toBe('/settings?tab=ai-console')
    expect(link.text()).toContain('button.aiConsole.setUpModel')
    expect(wrapper.find('[data-testid="ai-console-suggestion"]').exists()).toBe(false)

    await link.trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.fullPath).toBe('/settings?tab=ai-console'))
  })

  it('without a model, tells a user who may not set it that the administrator does', async () => {
    const { wrapper } = await mountIntro({ configured: false, canConfigure: false })

    expect(wrapper.get('[data-testid="ai-console-not-configured"]').text()).toContain('heading.aiConsole.notConfigured.admin')
    expect(wrapper.find('[data-testid="ai-console-set-up"]').exists()).toBe(false)
  })

  it('with a model, offers the suggestions instead', async () => {
    const { wrapper } = await mountIntro({ configured: true })

    expect(wrapper.find('[data-testid="ai-console-not-configured"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="ai-console-suggestion"]').length).toBeGreaterThan(0)
  })

  it('names the skills with their acronyms (CA#6: "Domains and SSL", not "Domains and ssl")', async () => {
    const { wrapper } = await mountIntro({
      skills: [
        { name: 'build-from-scratch', description: 'Build a site.' },
        { name: 'deploy-app', description: 'Deploy a repository.' },
        { name: 'domains-and-ssl', description: 'Add a domain and its certificate.' },
        { name: 'troubleshoot-site', description: 'Find out why a site is down.' },
      ],
    })

    expect(wrapper.get('[data-testid="ai-console-skills"]').findAll('.ai-intro__skill').map(skill => skill.text()))
      .toEqual(['Build from scratch', 'Deploy app', 'Domains and SSL', 'Troubleshoot site'])
  })

  it('keeps a brand of a skill id in its own capitals', async () => {
    const { wrapper } = await mountIntro({
      skills: [{ name: 'wordpress-mcp', description: 'Connect the WordPress MCP.' }],
    })

    expect(wrapper.get('.ai-intro__skill').text()).toBe('WordPress MCP')
  })
})
