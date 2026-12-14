import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as wpTools from '@/entities/wordpress/wp-tools.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import { mountKit } from '@/test/mount-kit'
import SearchReplaceCard from './SearchReplaceCard.vue'

vi.mock('@/entities/wordpress/wp-tools.api', () => ({ runSearchReplace: vi.fn() }))

async function mountCard () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(SearchReplaceCard, {
    props: { instance: { id: 4 } as unknown as InstanceResource },
    global: { plugins: [pinia] },
  })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountCard>>['wrapper']

async function fill (wrapper: Mounted, search: string, replacement: string) {
  await wrapper.find('[data-testid="search-replace-search"] input').setValue(search)
  await wrapper.find('[data-testid="search-replace-replacement"] input').setValue(replacement)
}

async function clickRun (wrapper: Mounted) {
  await wrapper.find('[data-testid="search-replace-run"]').trigger('click')
  await flushPromises()
}

describe('SearchReplaceCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(wpTools.runSearchReplace).mockResolvedValue({ count: 3, message: 'Success: 3 replacements to be made.' })
  })

  it('starts with the dry run on and Run disabled until there is a search text', async () => {
    const { wrapper } = await mountCard()

    expect((wrapper.find('[data-testid="search-replace-dry-run"] input').element as HTMLInputElement).checked).toBe(true)
    expect(wrapper.find('[data-testid="search-replace-run"]').attributes('disabled')).toBeDefined()
    await fill(wrapper, 'http://old', '')
    expect(wrapper.find('[data-testid="search-replace-run"]').attributes('disabled')).toBeUndefined()
    wrapper.unmount()
  })

  it('keeps Run disabled for a search of spaces only, which the API refuses, and sends edge spaces as typed', async () => {
    const { wrapper } = await mountCard()

    await fill(wrapper, ' '.repeat(3), 'X')
    expect(wrapper.find('[data-testid="search-replace-run"]').attributes('disabled')).toBeDefined()
    await clickRun(wrapper)
    expect(wpTools.runSearchReplace).not.toHaveBeenCalled()

    await fill(wrapper, ' old ', 'X')
    expect(wrapper.find('[data-testid="search-replace-run"]').attributes('disabled')).toBeUndefined()
    await clickRun(wrapper)
    expect(wpTools.runSearchReplace).toHaveBeenCalledWith(4, { search: ' old ', replacement: 'X', dryRun: true })
    wrapper.unmount()
  })

  it('runs a dry run at once, with no dialog, and shows the count', async () => {
    const { wrapper } = await mountCard()

    await fill(wrapper, 'http://old', 'https://new')
    await clickRun(wrapper)

    expect(wpTools.runSearchReplace).toHaveBeenCalledWith(4, { search: 'http://old', replacement: 'https://new', dryRun: true })
    expect(wrapper.findComponent(BasicModal).exists()).toBe(false)
    expect(wrapper.find('[data-testid="search-replace-result"]').text()).toContain('message.instance.searchReplace.dryRun')
    wrapper.unmount()
  })

  it('asks to confirm a real run and sends it only after the checkbox', async () => {
    const { wrapper } = await mountCard()

    await fill(wrapper, 'http://old', 'https://new')
    await wrapper.findComponent(AppSwitch).vm.$emit('update:modelValue', false)
    await flushPromises()
    await clickRun(wrapper)

    expect(wpTools.runSearchReplace).not.toHaveBeenCalled()
    const modal = wrapper.findComponent(BasicModal)
    expect(modal.exists()).toBe(true)
    expect(modal.props('confirmRequired')).toBe(true)
    expect(modal.props('confirmed')).toBe(false)

    // The confirm button stays off until the checkbox is ticked.
    await modal.vm.$emit('button-click', 'confirm')
    await flushPromises()
    expect(wpTools.runSearchReplace).not.toHaveBeenCalled()

    wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', true)
    await flushPromises()
    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'confirm')
    await flushPromises()

    expect(wpTools.runSearchReplace).toHaveBeenCalledWith(4, { search: 'http://old', replacement: 'https://new', dryRun: false })
    wrapper.unmount()
  })

  it('shows the long call message when the Engine does not answer in time', async () => {
    vi.mocked(wpTools.runSearchReplace).mockRejectedValue({ isAxiosError: true, response: { status: 504 } })
    const { wrapper, alerts } = await mountCard()

    await fill(wrapper, 'a', 'b')
    await clickRun(wrapper)

    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'message.longCallMayStillRun' })
    wrapper.unmount()
  })

  it('shows the Engine refusal as it is', async () => {
    vi.mocked(wpTools.runSearchReplace).mockRejectedValue({ response: { status: 422, data: { message: 'Search must not start with a dash.' } } })
    const { wrapper, alerts } = await mountCard()

    await fill(wrapper, '-a', 'b')
    await clickRun(wrapper)

    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'Search must not start with a dash.' })
    wrapper.unmount()
  })

  it('keeps one button text whatever the dry run switch says', async () => {
    const { wrapper } = await mountCard()

    const button = () => wrapper.find('[data-testid="search-replace-run"]')
    expect(button().text()).toBe('button.searchReplace.run')
    await wrapper.findComponent(AppSwitch).vm.$emit('update:modelValue', false)
    await flushPromises()
    expect(button().text()).toBe('button.searchReplace.run')
    expect(button().text()).not.toContain('button.searchReplace.dryRun')
    wrapper.unmount()
  })

  it('puts the run button at the right end of the dry run row, which wraps', async () => {
    const { wrapper } = await mountCard()

    const row = wrapper.find('[data-testid="search-replace-dry-run-row"]')
    expect(row.find('[data-testid="search-replace-dry-run"]').exists()).toBe(true)
    expect(row.find('[data-testid="search-replace-run"]').exists()).toBe(true)
    expect(row.classes()).toContain('flex-wrap')
    expect(wrapper.find('[data-testid="search-replace-run"]').classes()).toContain('ml-auto')
    wrapper.unmount()
  })

  it('shows the result after the row, not inside it', async () => {
    const { wrapper } = await mountCard()

    await fill(wrapper, 'a', 'b')
    await clickRun(wrapper)

    const row = wrapper.find('[data-testid="search-replace-dry-run-row"]').element
    const result = wrapper.find('[data-testid="search-replace-result"]').element
    expect(row.contains(result)).toBe(false)
    expect(row.compareDocumentPosition(result) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    wrapper.unmount()
  })
})
