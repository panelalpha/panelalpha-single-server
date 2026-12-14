import type { RestorableBackup } from '@/views/onboarding/onboarding.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { getRestorableBackups } from '@/views/onboarding/onboarding.api'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import OnboardingChooseBackupModal from './OnboardingChooseBackupModal.vue'

vi.mock('@/views/onboarding/onboarding.api', () => ({
  getRestorableBackups: vi.fn(),
}))

function backup (id: number, patch: Partial<RestorableBackup> = {}): RestorableBackup {
  return {
    id,
    instance_id: 40 + id,
    domain: `site${id}.example.com`,
    name: `site${id}`,
    created_at: '2026-11-20T10:00:00+00:00',
    size: 1_048_576,
    type: 'manual',
    note: null,
    ...patch,
  }
}

// A service that offers "Create from backup", on the given server.
function service (id: number, serverId: number | null) {
  return { id, status: 'active', instance_count: 0, instance_limit: 5, create_instance_from_backup_enabled: true, server_id: serverId }
}

async function mountModal (services: unknown[] = []) {
  const host = document.createElement('div')
  document.body.append(host)
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ user: { services } } as never)
  const wrapper = mountKit(OnboardingChooseBackupModal, {
    props: { modelValue: true },
    attachTo: host,
    global: { plugins: [pinia] },
  })
  await flushPromises()
  return wrapper
}

const el = (testId: string) => document.querySelector<HTMLElement>(`[data-testid="${CSS.escape(testId)}"]`)
const items = () => [...document.querySelectorAll<HTMLElement>('[data-testid="backup-item"]')]

function continueButton (): HTMLButtonElement {
  const button = [...document.querySelectorAll<HTMLButtonElement>('button')].find(b => b.textContent?.includes('button.continue'))
  if (!button) {
    throw new Error('Continue not found')
  }
  return button
}

beforeEach(() => {
  vi.mocked(getRestorableBackups).mockReset()
})

afterEach(() => {
  document.body.innerHTML = ''
})

describe('OnboardingChooseBackupModal', () => {
  it('loads the backups on open and shows the loading state meanwhile', async () => {
    vi.mocked(getRestorableBackups).mockReturnValue(new Promise(() => {}))
    await mountModal()

    expect(getRestorableBackups).toHaveBeenCalledTimes(1)
    expect(el('backups-loading')).not.toBeNull()
    expect(el('backups-empty')).toBeNull()
  })

  it('says which backups can be used when there is none', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([])
    await mountModal()

    expect(el('backups-empty')?.textContent).toContain('heading.onboarding.chooseBackup.empty')
    expect(continueButton().disabled).toBe(true)
  })

  it('lists the backups and emits the picked one only after a pick', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1), backup(2, { type: 'automatic', note: 'Nightly' })])
    const wrapper = await mountModal()

    expect(items()).toHaveLength(2)
    expect(items()[0]?.textContent).toContain('site1.example.com')
    expect(items()[0]?.textContent).toContain('heading.onboarding.chooseBackup.type.manual')
    expect(items()[1]?.textContent).toContain('heading.onboarding.chooseBackup.type.automatic')
    expect(items()[1]?.textContent).toContain('Nightly')
    // A deleted project's backup is never listed (the administrator restores it), so no row has a "deleted" chip.
    expect(document.querySelector('[data-testid="backup-deleted-chip"]')).toBeNull()
    expect(continueButton().disabled).toBe(true)

    items()[1]?.querySelector<HTMLInputElement>('input')?.click()
    await flushPromises()
    continueButton().click()

    expect(wrapper.emitted('backup-selected')).toEqual([[backup(2, { type: 'automatic', note: 'Nightly' })]])
  })

  it('lets a backup be picked for a service on its own server or on a server it can be restored on, with no note for its own', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { server_id: 1, other_server_ids: [] }), backup(2, { server_id: 2, other_server_ids: [1] })])
    await mountModal([service(10, 1)])

    expect(items().map(item => item.querySelector('input')?.disabled)).toEqual([false, false])
    expect(el('backup-other-server-hint')).toBeNull()

    items()[0]?.querySelector<HTMLInputElement>('input')?.click()
    await flushPromises()
    expect(el('backup-other-server-note')).toBeNull()
  })

  it('says what is not carried when the picked backup can only go onto another server', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { server_id: 2, other_server_ids: [1] })])
    await mountModal([service(10, 1)])

    expect(el('backup-other-server-note')).toBeNull()
    items()[0]?.querySelector<HTMLInputElement>('input')?.click()
    await flushPromises()

    const note = el('backup-other-server-note')
    expect(note?.textContent).toContain('heading.instance.otherServerRestore.restore')
    expect(note?.textContent).toContain('heading.instance.otherServerRestore.notCarried')
    for (const key of ['extra_domains', 'certificates', 'cron_jobs', 'ftp_logins', 'php', 'site_password', 'access_rules']) {
      expect(note?.textContent).toContain(`heading.instance.otherServerRestore.items.${key}`)
    }
  })

  it('leaves the note to the service step when a service on the own server of the backup can take it too', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { server_id: 2, other_server_ids: [1] })])
    await mountModal([service(10, 1), service(11, 2)])

    items()[0]?.querySelector<HTMLInputElement>('input')?.click()
    await flushPromises()

    expect(el('backup-other-server-note')).toBeNull()
  })

  it('does not let a backup be picked that no service can take', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { server_id: 2, other_server_ids: [] }), backup(2, { server_id: 1, other_server_ids: [] })])
    const wrapper = await mountModal([service(10, 1)])

    expect(items().map(item => item.querySelector('input')?.disabled)).toEqual([true, false])
    expect(items()[0]?.querySelector('[data-testid="backup-other-server-hint"]')?.textContent).toContain('heading.onboarding.chooseBackup.noServiceOnServer')
    expect(items()[1]?.querySelector('[data-testid="backup-other-server-hint"]')).toBeNull()

    items()[0]?.querySelector<HTMLInputElement>('input')?.click()
    await flushPromises()
    expect(continueButton().disabled).toBe(true)
    expect(wrapper.emitted('backup-selected')).toBeUndefined()
  })

  it('keeps every backup pickable when the server of the service is unknown', async () => {
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { server_id: 2, other_server_ids: [] })])
    await mountModal([service(10, null)])

    expect(items()[0]?.querySelector('input')?.disabled).toBe(false)
    expect(el('backup-other-server-hint')).toBeNull()
  })

  it('shows the error of a failed load', async () => {
    vi.mocked(getRestorableBackups).mockRejectedValue({ response: { status: 422, data: { message: 'The server is not reachable.' } } })
    await mountModal()

    expect(el('backups-error')?.textContent).toContain('The server is not reachable.')
  })

  // Note 616637 (390px): a domain without break points must truncate inside the card, not push it wider.
  it('lets a long domain truncate inside the card', async () => {
    const domain = `${'a'.repeat(120)}.example.com`
    vi.mocked(getRestorableBackups).mockResolvedValue([backup(1, { domain })])
    await mountModal()

    const info = items()[0]?.querySelector('.choose-backup__info')
    const name = info?.querySelector('.choose-backup__domain')
    expect(name?.textContent).toBe(domain)
    expect(name?.classList.contains('text-truncate')).toBe(true)
  })
})
