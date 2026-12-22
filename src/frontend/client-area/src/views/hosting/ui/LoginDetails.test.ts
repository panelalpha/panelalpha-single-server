import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { flushPromises } from '@vue/test-utils'
import i18next from 'i18next'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import LoginDetails from './LoginDetails.vue'

const writeText = vi.fn()

// The kit i18n returns the key for a missing text; the lead is the one text whose interpolation this test reads, so the
// real text of the app fixture is added here (not a copy: a change of the text must reach this test).
const fixture = JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), '../../../../parity/fixtures/translation.en.json'), 'utf8')) as {
  heading: { hosting: Record<string, string> }
}

beforeAll(async () => {
  const warmUp = await mountKit(LoginDetails, { props: { kind: 'ftp', username: 'a', host: 'b', port: 21 } })
  warmUp.unmount()
  i18next.addResourceBundle('en', 'translation', {
    heading: { hosting: { loginDetails: { lead: fixture.heading.hosting['loginDetails.lead'] } } },
  }, true, true)
})

beforeEach(() => {
  writeText.mockReset().mockResolvedValue(undefined)
  Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
})

afterEach(() => {
  vi.restoreAllMocks()
})

async function mountDetails (kind: 'ftp' | 'sftp' | 'ssh', overrides: Record<string, unknown> = {}) {
  return mountKit(LoginDetails, {
    props: { kind, username: 'example_deploy', host: '203.0.113.24', port: kind === 'ftp' ? 21 : 2222, ...overrides },
  })
}

function value (wrapper: Awaited<ReturnType<typeof mountDetails>>, field: string): string {
  const element = wrapper.get(`[data-testid="login-details-${field}-value"]`)
  return field === 'command' ? element.text() : (element.get('input').element as HTMLInputElement).value
}

describe('LoginDetails', () => {
  it.each([['ftp', 'FTP'], ['sftp', 'SFTP'], ['ssh', 'SSH']] as const)('says the protocol word of %s in the lead', async (kind, word) => {
    const wrapper = await mountDetails(kind)

    const lead = wrapper.get('[data-testid="login-details-lead"]')
    expect(lead.text()).toBe(`Use these details in your ${word} client to connect as example_deploy.`)
    expect(lead.get('b').text()).toBe('example_deploy')
    wrapper.unmount()
  })

  it('shows host, port and username as read-only values', async () => {
    const wrapper = await mountDetails('sftp')

    expect(value(wrapper, 'host')).toBe('203.0.113.24')
    expect(value(wrapper, 'port')).toBe('2222')
    expect(value(wrapper, 'username')).toBe('example_deploy')
    expect(wrapper.get('[data-testid="login-details-host-value"] input').attributes('readonly')).toBeDefined()
    wrapper.unmount()
  })

  it.each(['host', 'port', 'username'])('names the %s input for a screen reader', async field => {
    const wrapper = await mountDetails('sftp')

    expect(wrapper.get(`[data-testid="login-details-${field}-value"] input`).attributes('aria-label')).toBe(`heading.hosting.loginDetails.${field}`)
    wrapper.unmount()
  })

  it('shows no Command row when the account name could not be typed into a shell safely', async () => {
    const wrapper = await mountDetails('sftp', { username: 'my user; id' })

    expect(wrapper.find('[data-testid="login-details-command"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('has no Command row for FTP and the FTP note', async () => {
    const wrapper = await mountDetails('ftp')

    expect(wrapper.find('[data-testid="login-details-command"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="login-details-password-note"]').text()).toBe('heading.hosting.loginDetails.passwordNote.ftp')
    wrapper.unmount()
  })

  it.each([['sftp', 'sftp -P'], ['ssh', 'ssh -p']] as const)('has the Command row of %s and the SFTP note', async (kind, command) => {
    const wrapper = await mountDetails(kind)

    expect(value(wrapper, 'command')).toBe(`${command} 2222 example_deploy@203.0.113.24`)
    expect(wrapper.get('[data-testid="login-details-command"]').text()).toContain('heading.hosting.loginDetails.command')
    expect(wrapper.get('[data-testid="login-details-password-note"]').text()).toBe('heading.hosting.loginDetails.passwordNote.sftp')
    wrapper.unmount()
  })

  it('copies the value of each field with its own copy button', async () => {
    const wrapper = await mountDetails('sftp')
    const expected: Record<string, string> = {
      host: '203.0.113.24',
      port: '2222',
      username: 'example_deploy',
      command: 'sftp -P 2222 example_deploy@203.0.113.24',
    }

    for (const [field, text] of Object.entries(expected)) {
      const button = wrapper.get(`[data-testid="login-details-${field}-copy"]`)
      expect(button.attributes('aria-label')).toBe(`button.copy heading.hosting.loginDetails.${field}`)
      await button.trigger('click')
      await flushPromises()
      expect(writeText).toHaveBeenLastCalledWith(text)
    }
    wrapper.unmount()
  })

  it('escapes the account name in the lead, so markup in it stays text', async () => {
    const wrapper = await mountDetails('ftp', { username: '<i>shop</i>' })

    const lead = wrapper.get('[data-testid="login-details-lead"]')
    expect(lead.find('i').exists()).toBe(false)
    expect(lead.get('b').text()).toBe('<i>shop</i>')
    wrapper.unmount()
  })
})
