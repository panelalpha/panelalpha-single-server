import type { ChoiceQuestion } from './ai-console-timeline'
import type { VueWrapper } from '@vue/test-utils'
import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiConsoleChoicesCard from './AiConsoleChoicesCard.vue'

const domain: ChoiceQuestion = {
  question: 'Which domain should the shop use?',
  options: [
    { label: 'shop.example.com', value: 'shop.example.com', description: '' },
    { label: 'A free subdomain', value: 'Use a free subdomain', description: 'Ready at once' },
  ],
  multiSelect: false,
  allowOther: true,
}

const extras: ChoiceQuestion = {
  question: 'Which extras?',
  options: [
    { label: 'Backups', value: 'daily backups', description: '' },
    { label: 'Staging', value: 'a staging copy', description: '' },
    { label: 'SSL', value: 'SSL', description: '' },
  ],
  multiSelect: true,
  allowOther: false,
}

async function mountCard (questions: ChoiceQuestion[], disabled = false): Promise<VueWrapper> {
  const wrapper = await mountKit(AiConsoleChoicesCard, { props: { questions, disabled } })
  await flushPromises()
  return wrapper
}

function chips (wrapper: VueWrapper) {
  return wrapper.findAll('[data-testid="ai-console-choice"]')
}

describe('AiConsoleChoicesCard', () => {
  it('answers one single-select question with the value of the clicked chip', async () => {
    const wrapper = await mountCard([domain])

    expect(wrapper.get('[data-testid="ai-console-choices-question"]').text()).toBe('Which domain should the shop use?')
    expect(wrapper.find('[data-testid="ai-console-choices-step"]').exists()).toBe(false)
    expect(chips(wrapper).map(chip => chip.get('.ai-choices__chip-label').text())).toEqual(['shop.example.com', 'A free subdomain'])
    expect(chips(wrapper)[1]!.get('.ai-choices__chip-desc').text()).toBe('Ready at once')
    expect(chips(wrapper)[1]!.attributes('title')).toBe('Ready at once')
    expect(wrapper.find('[data-testid="ai-console-choices-next"]').exists()).toBe(false)

    await chips(wrapper)[1]!.trigger('click')
    expect(wrapper.emitted('answer')).toEqual([['Use a free subdomain']])
    wrapper.unmount()
  })

  it('toggles the chips of a multi-select question and goes on with Next', async () => {
    const wrapper = await mountCard([extras])

    const next = () => wrapper.get('[data-testid="ai-console-choices-next"]')
    expect(next().attributes('disabled')).toBeDefined()
    await chips(wrapper)[0]!.trigger('click')
    await chips(wrapper)[2]!.trigger('click')
    await chips(wrapper)[0]!.trigger('click')
    await chips(wrapper)[0]!.trigger('click')
    expect(chips(wrapper)[0]!.attributes('aria-pressed')).toBe('true')
    expect(chips(wrapper)[1]!.attributes('aria-pressed')).toBe('false')
    expect(wrapper.find('[data-testid="ai-console-choice-other"]').exists()).toBe(false)
    expect(wrapper.emitted('answer')).toBeUndefined()

    await next().trigger('click')
    expect(wrapper.emitted('answer')).toEqual([['SSL, daily backups']])
    wrapper.unmount()
  })

  it('takes a typed answer from Other…', async () => {
    const wrapper = await mountCard([domain])

    await wrapper.get('[data-testid="ai-console-choice-other"]').trigger('click')
    const input = wrapper.get('[data-testid="ai-console-choice-other-input"]')
    expect(wrapper.get('[data-testid="ai-console-choices-next"]').attributes('disabled')).toBeDefined()
    await input.setValue('  blog.example.org ')
    await wrapper.get('[data-testid="ai-console-choices-next"]').trigger('click')

    expect(wrapper.emitted('answer')).toEqual([['blog.example.org']])
    wrapper.unmount()
  })

  it('steps through several questions, goes back with the answer kept and sends one line per question', async () => {
    const wrapper = await mountCard([domain, extras])

    expect(wrapper.get('[data-testid="ai-console-choices-step"]').text()).toBe('heading.aiConsole.choices.step')
    expect(wrapper.find('[data-testid="ai-console-choices-back"]').exists()).toBe(false)
    await chips(wrapper)[0]!.trigger('click')
    expect(wrapper.get('[data-testid="ai-console-choices-question"]').text()).toBe('Which extras?')
    await chips(wrapper)[1]!.trigger('click')

    await wrapper.get('[data-testid="ai-console-choices-back"]').trigger('click')
    expect(wrapper.get('[data-testid="ai-console-choices-question"]').text()).toBe('Which domain should the shop use?')
    expect(chips(wrapper)[0]!.classes()).toContain('ai-choices__chip--picked')
    await chips(wrapper)[1]!.trigger('click')

    // The multi-select answer of the second question was kept.
    expect(chips(wrapper)[1]!.attributes('aria-pressed')).toBe('true')
    expect(wrapper.get('[data-testid="ai-console-choices-next"]').text()).toBe('button.send')
    await wrapper.get('[data-testid="ai-console-choices-next"]').trigger('click')

    expect(wrapper.emitted('answer')).toEqual([['Which domain should the shop use? — Use a free subdomain\nWhich extras? — a staging copy']])
    wrapper.unmount()
  })

  it('takes no click while a message is being sent', async () => {
    const wrapper = await mountCard([domain], true)

    expect(chips(wrapper)[0]!.attributes('disabled')).toBeDefined()
    await chips(wrapper)[0]!.trigger('click')
    expect(wrapper.emitted('answer')).toBeUndefined()
    wrapper.unmount()
  })
})
