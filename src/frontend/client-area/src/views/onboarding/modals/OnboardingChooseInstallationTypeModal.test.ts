import { flushPromises } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { afterEach, describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import OnboardingChooseInstallationTypeModal from './OnboardingChooseInstallationTypeModal.vue'

async function mountModal (props: Record<string, unknown> = {}) {
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = mountKit(OnboardingChooseInstallationTypeModal, {
    props: { modelValue: true, available: ['wordpress', 'git', 'go'], selected: 'wordpress', ...props },
    attachTo: host,
    global: { plugins: [createPinia()] },
  })
  await flushPromises()
  return wrapper
}

function el (testId: string): HTMLElement | null {
  return document.querySelector<HTMLElement>(`[data-testid="${CSS.escape(testId)}"]`)
}

function continueButton (): HTMLButtonElement {
  const button = [...document.querySelectorAll<HTMLButtonElement>('button')].find(b => b.textContent?.includes('button.continue'))
  if (!button) {
    throw new Error('Continue not found')
  }
  return button
}

afterEach(() => {
  document.body.innerHTML = ''
})

describe('OnboardingChooseInstallationTypeModal: PanelAlpha Go', () => {
  it('offers PanelAlpha Go as a selectable card when the panel is paired with the Hub', async () => {
    await mountModal()

    expect(el('onboarding-installation-type-go')).not.toBeNull()
    // The PanelAlpha GO! mark, not a line icon.
    expect(el('onboarding-installation-type-go')?.querySelector('img.installation-type__go-mark')).not.toBeNull()
    expect(el('onboarding-installation-type-go-locked')).toBeNull()
  })

  it('greys PanelAlpha Go and asks to connect to the Hub first when the panel is not paired', async () => {
    const wrapper = await mountModal({ goLocked: true })

    expect(el('onboarding-installation-type-go')).toBeNull()
    const locked = el('onboarding-installation-type-go-locked')
    expect(locked?.textContent).toContain('heading.onboarding.instanceSource.go.lockedSubtitle')
    expect(locked?.textContent).not.toContain('heading.onboarding.instanceSource.go.connectHub')
    expect(document.querySelector('input[value="go"]')).toBeNull()

    // A plain row outside any label, not a radio.
    expect(locked?.closest('label')).toBeNull()
    expect(locked?.getAttribute('role')).toBeNull()

    const connect = el('onboarding-installation-type-go-connect')
    expect(connect?.textContent).toContain('button.connect.default')
    expect(connect?.getAttribute('aria-label')).toBe('button.onboarding.goCatalog.connectHub')

    connect?.click()
    expect(wrapper.emitted('connect-hub')).toHaveLength(1)
    expect(wrapper.emitted('update:selected')).toBeUndefined()
  })

  it.each([{ goLocked: false }, { goLocked: true }])('lists the rows as WordPress, Git, Files, From a Backup, then PanelAlpha Go last (%o)', async props => {
    await mountModal({ available: ['wordpress', 'git', 'files', 'go', 'backup'], ...props })

    const list = document.querySelector('.selection-box')!
    const rows = [...list.children].map(row => {
      const input = row.querySelector<HTMLInputElement>('input[type="radio"]')
      return input ? input.value : row.dataset.testid
    })
    expect(rows).toEqual([
      'wordpress',
      'git',
      'files',
      'backup',
      props.goLocked ? 'onboarding-installation-type-go-locked' : 'go',
    ])
  })

  it('never goes on with a locked PanelAlpha Go', async () => {
    const wrapper = await mountModal({ goLocked: true, selected: 'go' })

    continueButton().click()

    expect(wrapper.emitted('next')).toBeUndefined()
  })
})

describe('OnboardingChooseInstallationTypeModal: Create from backup', () => {
  it('offers the backup card only when a service allows it, and goes on with it', async () => {
    await mountModal()
    expect(el('onboarding-installation-type-backup')).toBeNull()
    document.body.innerHTML = ''

    const wrapper = await mountModal({ available: ['wordpress', 'backup'], selected: 'backup' })
    expect(el('onboarding-installation-type-backup')?.textContent).toContain('heading.onboarding.instanceSource.backup.title')

    continueButton().click()
    expect(wrapper.emitted('next')).toEqual([['backup']])
  })
})

describe('OnboardingChooseInstallationTypeModal: the footer', () => {
  // The sticky rule for a phone (`OnboardingChooseInstallationTypeModal.style.test.ts`) needs the class on the footer's own element,
  // the one inside the scrolling dialog content, with Continue in it.
  it('puts the footer class on the actions row that holds Continue', async () => {
    await mountModal()

    const footer = document.querySelector<HTMLElement>('.installation-type__footer')
    expect(footer?.classList.contains('v-card-actions')).toBe(true)
    expect(footer?.contains(continueButton())).toBe(true)
  })
})
