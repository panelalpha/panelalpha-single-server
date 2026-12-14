import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as wpTools from '@/entities/wordpress/wp-tools.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import SiteLanguageSelect from './SiteLanguageSelect.vue'

vi.mock('@/entities/wordpress/wp-tools.api', () => ({ getSiteLanguage: vi.fn(), setSiteLanguage: vi.fn() }))

async function mountSelect () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(SiteLanguageSelect, { props: { instanceId: 6 }, global: { plugins: [pinia] } })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

function editor (wrapper: Awaited<ReturnType<typeof mountSelect>>['wrapper']) {
  return wrapper.findComponent({ name: 'EditableSelect' })
}

describe('SiteLanguageSelect', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(wpTools.getSiteLanguage).mockResolvedValue('en')
    vi.mocked(wpTools.setSiteLanguage).mockResolvedValue(undefined)
  })

  it('offers the 37 languages and shows the language of the site', async () => {
    vi.mocked(wpTools.getSiteLanguage).mockResolvedValue('pl_PL')
    const { wrapper } = await mountSelect()
    const select = editor(wrapper)

    expect(wpTools.getSiteLanguage).toHaveBeenCalledWith(6)
    expect(select.props('items')).toHaveLength(37)
    expect(select.props('modelValue')).toBe('pl_PL')
    expect(select.props('displayText')).toBe('languages.pl_PL')
    wrapper.unmount()
  })

  it('adds a language the list does not have under its own code', async () => {
    vi.mocked(wpTools.getSiteLanguage).mockResolvedValue('de_DE_formal')
    const { wrapper } = await mountSelect()
    const items = editor(wrapper).props('items') as Array<{ title: string, value: string }>

    expect(items).toHaveLength(38)
    expect(items[0]).toEqual({ title: 'de_DE_formal', value: 'de_DE_formal' })
    wrapper.unmount()
  })

  it('saves a new language and tells the user', async () => {
    const { wrapper, alerts } = await mountSelect()

    editor(wrapper).vm.$emit('update:model-value', 'pl_PL')
    await flushPromises()

    expect(wpTools.setSiteLanguage).toHaveBeenCalledWith(6, 'pl_PL')
    expect(editor(wrapper).props('modelValue')).toBe('pl_PL')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.siteLanguage.success' })
    wrapper.unmount()
  })

  it('does not save the language the site already has', async () => {
    const { wrapper } = await mountSelect()

    editor(wrapper).vm.$emit('update:model-value', 'en')
    await flushPromises()

    expect(wpTools.setSiteLanguage).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('keeps the old language and shows the long call message on a timeout', async () => {
    vi.mocked(wpTools.setSiteLanguage).mockRejectedValue({ isAxiosError: true, response: { status: 503 } })
    const { wrapper, alerts } = await mountSelect()

    editor(wrapper).vm.$emit('update:model-value', 'pl_PL')
    await flushPromises()

    expect(editor(wrapper).props('modelValue')).toBe('en')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'message.longCallMayStillRun' })
    wrapper.unmount()
  })

  it('shows a spinner in place of the value while the language is read', async () => {
    vi.mocked(wpTools.getSiteLanguage).mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountSelect()

    expect(wrapper.findComponent({ name: 'VProgressCircular' }).exists()).toBe(true)
    expect(editor(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows a dash without a pencil and alerts when the language cannot be read', async () => {
    vi.mocked(wpTools.getSiteLanguage).mockRejectedValue({ response: { status: 403, data: { message: 'No access.' } } })
    const { wrapper, alerts } = await mountSelect()

    expect(editor(wrapper).exists()).toBe(false)
    expect(wrapper.find('.edit-icon--edit').exists()).toBe(false)
    expect(wrapper.text()).toBe('-')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'No access.' })
    wrapper.unmount()
  })
})
