import type * as InstallationPoll from './installation-poll'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { type EffectScope, effectScope } from 'vue'
import { createSsoUrl } from '@/entities/project/instance-actions.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { emit, resetAppEvents } from '@/shared/events/app-events'
import { useSessionStore } from '@/shared/session/session.store'
import { INSTALLATION_POLL_INTERVAL_MS, readInstallationInstance } from './installation-poll'
import { getDomainResolved, getSslCertificateDetected } from './onboarding.api'
import { useOnboardingStore } from './onboarding.store'
import { useOnboardingEvents } from './use-onboarding-events'

vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/instances' }),
  useRouter: () => ({ push: vi.fn() }),
}))

vi.mock('@/entities/project/instance-actions.api', () => ({
  createSsoUrl: vi.fn(),
  getServiceInstanceOptions: vi.fn(),
  retryInstall: vi.fn(),
}))

vi.mock('./installation-poll', async importOriginal => ({
  ...await importOriginal<typeof InstallationPoll>(),
  readInstallationInstance: vi.fn(),
}))

vi.mock('./onboarding.api', () => ({
  getSslCertificateDetected: vi.fn(),
  getDomainResolved: vi.fn(),
}))

/** A service that enables the files installation type, with room. */
function filesService (id: number, patch: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    id,
    status: 'active',
    instance_count: 0,
    instance_limit: 5,
    onboarding: { installation_type: { files: true } },
    ...patch,
  }
}

/** A simple-mode service whose post-installation action is the WP admin redirect (legacy super-quick `redirect`). */
const redirectService = {
  id: 3,
  status: 'active',
  onboarding_mode: 'simple',
  onboarding: { super_quick_post_installation_action: 'redirect', super_quick_redirect_delay_after_site_creation: 60 },
}

describe('useOnboardingEvents', () => {
  let scope: EffectScope

  beforeEach(() => {
    setActivePinia(createPinia())
    resetAppEvents()
    vi.useFakeTimers()
    vi.mocked(getSslCertificateDetected).mockReset()
    vi.mocked(getDomainResolved).mockReset()
    vi.mocked(readInstallationInstance).mockReset()
    vi.mocked(readInstallationInstance).mockResolvedValue({ async_status: { installation: 'in_progress' } })
    scope = effectScope()
    scope.run(() => useOnboardingEvents())
  })

  afterEach(() => {
    scope.stop()
    vi.useRealTimers()
  })

  it('applies a finished event that came before the install response, once the instance id is set', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')

    emit('instance-installation-finished', { id: 9, domain: 'shop.pl' })
    await vi.runAllTimersAsync()
    expect(onboarding.installationCompleted).toBe(false)

    onboarding.newInstance = { id: 9 }
    await vi.runAllTimersAsync()

    expect(onboarding.newInstance).toEqual({ id: 9, domain: 'shop.pl' })
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)
  })

  it('applies a failed event that came before the install response, and ignores an early event of another project', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')

    emit('instance-installation-finished', { id: 10, domain: 'other.pl' })
    emit('instance-installation-failed', { id: 9 })
    onboarding.newInstance = { id: 9 }
    await vi.runAllTimersAsync()

    expect(onboarding.newInstance).toEqual({ id: 9 })
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(true)
  })

  it('forgets early events when the flow restarts', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')

    emit('instance-installation-finished', { id: 9, domain: 'shop.pl' })
    onboarding.deactivateAll()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }
    await vi.runAllTimersAsync()

    expect(onboarding.installationCompleted).toBe(false)
  })

  it('ends the open progress from the project when no push arrives (no websocket)', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }
    vi.mocked(readInstallationInstance).mockResolvedValue({ id: 9, domain: 'shop.pl', async_status: { installation: 'finished' } })

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS)

    expect(readInstallationInstance).toHaveBeenCalledWith(9)
    expect(onboarding.newInstance).toEqual({ id: 9, domain: 'shop.pl', async_status: { installation: 'finished' } })
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)
  })

  it('shows the failure from the project when no push arrives', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }
    vi.mocked(readInstallationInstance).mockResolvedValue({ id: 9, async_status: { installation: 'failed' } })

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS)

    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(true)
  })

  it('reads no project once the push ended the progress, nor after the flow closed', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }
    emit('instance-installation-finished', { id: 9, domain: 'shop.pl' })
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 3)
    expect(readInstallationInstance).not.toHaveBeenCalled()

    onboarding.deactivateAll()
    onboarding.resetInstallation()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 10 }
    onboarding.deactivateAll()
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 3)
    expect(readInstallationInstance).not.toHaveBeenCalled()
  })

  it('completes the open progress and keeps the instance on instance-installation-finished', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-finished', { id: 9, domain: 'shop.pl' })
    await vi.runAllTimersAsync()

    expect(onboarding.newInstance).toEqual({ id: 9, domain: 'shop.pl' })
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)
  })

  it('shows the failure and keeps the instance on instance-installation-failed', () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-failed', { id: 9 })

    expect(onboarding.newInstance).toEqual({ id: 9 })
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(true)
  })

  it('shows no failure for the create deploy the flow is cancelling (PA-628 F3)', () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }
    onboarding.createDeployCancelling = true

    emit('instance-installation-failed', { id: 9 })

    expect(onboarding.installationCompleted).toBe(false)
    expect(onboarding.installationError).toBe(false)
  })

  it('completes the sync progress, with the failure on the failed event', () => {
    const onboarding = useOnboardingStore()
    onboarding.show('sync-progress')

    emit('service-sync-hosting-account-finished', {})
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)

    emit('service-sync-hosting-account-failed', {})
    expect(onboarding.installationError).toBe(true)
  })

  it('shows the panel\'s note when the sync ends with one, and nothing without', () => {
    const onboarding = useOnboardingStore()
    const alerts = useAlertsStore()
    onboarding.show('sync-progress')

    emit('service-sync-hosting-account-finished', undefined)
    expect(alerts.activeAlerts).toHaveLength(0)

    emit('service-sync-hosting-account-finished', 'Your hosting account will be added to your account by the administrator.')
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)
    expect(alerts.activeAlerts).toHaveLength(1)
    expect(alerts.activeAlerts[0]).toMatchObject({ success: true, successMessage: 'Your hosting account will be added to your account by the administrator.', sticky: true })
  })

  it('opens the standard form in retry mode on instance-retry-install-with-form', () => {
    const onboarding = useOnboardingStore()

    emit('instance-retry-install-with-form', { id: 9, install_details: { install_method: 'standard', name: 'shop' } })

    expect(onboarding.step).toBe('standard-form')
    expect(onboarding.retryInstanceId).toBe(9)
    expect(onboarding.retryWithForm).toBe(true)
  })

  it('offers the files services in the service choice on start-files-drop-install (legacy start-files-drop-install)', () => {
    useSessionStore().hydrateHome({ user: { services: [filesService(10), filesService(11), filesService(12, { status: 'expired' })] } } as never)
    const onboarding = useOnboardingStore()

    emit('start-files-drop-install', { uploadItems: [new File(['x'], 'shop-site.zip')] })

    expect(onboarding.step).toBe('choose-service')
    expect(onboarding.serviceChoices?.map(item => item.id)).toEqual([10, 11])
    expect(onboarding.filesDropLaunch).toBe(true)
  })

  it('shows zero-data for a drop with no active service', () => {
    useSessionStore().hydrateHome({ user: { services: [] } } as never)
    const onboarding = useOnboardingStore()

    emit('start-files-drop-install', { uploadItems: [new File(['x'], 'shop-site.zip')] })

    expect(onboarding.step).toBe('zero-data')
  })

  it('ignores a drop while a flow is open (the open-step check of the handler)', () => {
    useSessionStore().hydrateHome({ user: { services: [filesService(10), filesService(11)] } } as never)
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')

    emit('start-files-drop-install', { uploadItems: [new File(['x'], 'shop-site.zip')] })

    expect(onboarding.step).toBe('install-progress')
    expect(onboarding.filesDropLaunch).toBe(false)
  })

  it('stops the super-quick polling once the flow closes (run watch)', async () => {
    vi.mocked(getSslCertificateDetected).mockResolvedValue(false)
    vi.mocked(getDomainResolved).mockResolvedValue(false)
    const onboarding = useOnboardingStore()
    onboarding.selectedService = redirectService as never
    onboarding.show('super-quick-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-finished', { id: 9, domain: 'shop.pl', service_id: 3 })
    await vi.advanceTimersByTimeAsync(5000)
    const calls = vi.mocked(getSslCertificateDetected).mock.calls.length
    expect(calls).toBe(2)

    onboarding.deactivateAll()
    await vi.advanceTimersByTimeAsync(20_000)

    expect(getSslCertificateDetected).toHaveBeenCalledTimes(calls)
    expect(vi.getTimerCount()).toBe(0)
  })

  it('completes a Git deploy on a redirect service without asking WordPress for an SSO link', async () => {
    const onboarding = useOnboardingStore()
    onboarding.selectedService = redirectService as never
    onboarding.selectedInstallationType = 'git'
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-finished', { id: 9, domain: 'repo.pl', service_id: 3 })
    await vi.advanceTimersByTimeAsync(5000)

    expect(getSslCertificateDetected).not.toHaveBeenCalled()
    expect(createSsoUrl).not.toHaveBeenCalled()
    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(false)
  })

  it('leaves the store as it is for a finished event of another project', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-finished', { id: 10, domain: 'other.pl' })
    await vi.runAllTimersAsync()

    expect(onboarding.newInstance).toEqual({ id: 9 })
    expect(onboarding.installationCompleted).toBe(false)
    expect(onboarding.installationError).toBe(false)
  })

  it('leaves the store as it is for a failed event of another project', () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-failed', { id: 10 })

    expect(onboarding.newInstance).toEqual({ id: 9 })
    expect(onboarding.installationCompleted).toBe(false)
    expect(onboarding.installationError).toBe(false)
  })

  it('ignores a finished event while no instance is known yet', async () => {
    const onboarding = useOnboardingStore()
    onboarding.show('install-progress')

    emit('instance-installation-finished', { id: 9, domain: 'shop.pl' })
    await vi.runAllTimersAsync()

    expect(onboarding.newInstance).toBeNull()
    expect(onboarding.installationCompleted).toBe(false)
  })

  it('does not start the super-quick polling for another project', async () => {
    vi.mocked(getSslCertificateDetected).mockResolvedValue(false)
    vi.mocked(getDomainResolved).mockResolvedValue(false)
    const onboarding = useOnboardingStore()
    onboarding.selectedService = redirectService as never
    onboarding.show('super-quick-progress')
    onboarding.newInstance = { id: 9 }

    emit('instance-installation-finished', { id: 10, domain: 'other.pl', service_id: 3 })
    await vi.advanceTimersByTimeAsync(5000)

    expect(getSslCertificateDetected).not.toHaveBeenCalled()
    expect(onboarding.installationCompleted).toBe(false)
  })
})
