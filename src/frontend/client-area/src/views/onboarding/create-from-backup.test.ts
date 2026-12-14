// "Create from backup": the installation type, the backup step, the services that allow it, the domain and the create request.
import type { RestorableBackup } from './onboarding.api'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { useSessionStore } from '@/shared/session/session.store'
import { useOnboardingFlow } from './onboarding-flow'
import { disarmBackButton } from './onboarding-history'
import { availableInstallationTypes, backupServices, backupServicesFor, type OnboardingService } from './onboarding-service'
import { resolveAfterServiceChoice, resolveInstallationTypeSelected, serviceActionLabelKey } from './onboarding-steps'
import { createInstanceFromBackup, createServiceDomain } from './onboarding.api'
import { useOnboardingStore } from './onboarding.store'

vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/projects', query: {} }),
  useRouter: () => ({ push: vi.fn(), replace: vi.fn() }),
}))

vi.mock('./onboarding.api', () => ({
  createInstanceFromBackup: vi.fn(),
  createServiceDomain: vi.fn(),
}))

function service (patch: Record<string, unknown> = {}): OnboardingService {
  return {
    id: 10,
    status: 'active',
    instance_count: 0,
    instance_limit: 5,
    onboarding: { installation_type: { wordpress: true, git: true }, user_configurable_options: [] },
    create_instance_from_backup_enabled: true,
    ...patch,
  } as OnboardingService
}

function signIn (services: OnboardingService[]): void {
  useSessionStore().hydrateHome({ user: { services } } as never)
}

const BACKUP: RestorableBackup = {
  id: 5,
  instance_id: 42,
  domain: 'shop.example.com',
  name: 'shop',
  created_at: '2026-11-20T10:00:00+00:00',
  size: 1_048_576,
  type: 'manual',
  note: null,
}

const input = (services: OnboardingService[]) => ({ services, isReseller: false })

beforeEach(() => {
  setActivePinia(createPinia())
  vi.mocked(createInstanceFromBackup).mockReset()
  vi.mocked(createServiceDomain).mockReset()
})

afterEach(() => {
  disarmBackButton()
})

describe('the installation type', () => {
  it('is offered by a service whose plan allows it, after the plan types', () => {
    expect(availableInstallationTypes([service()])).toEqual(['wordpress', 'git', 'backup'])
    expect(availableInstallationTypes([service({ create_instance_from_backup_enabled: false })])).toEqual(['wordpress', 'git'])
  })

  it('is never read from the plan installation types', () => {
    const plan = service({ create_instance_from_backup_enabled: false, onboarding: { installation_type: { backup: true, wordpress: true } } })
    expect(availableInstallationTypes([plan])).toEqual(['wordpress'])
  })

  it('takes only the active services that allow it', () => {
    const services = [service(), service({ id: 11, create_instance_from_backup_enabled: false }), service({ id: 12, status: 'suspended' })]
    expect(backupServices(services).map(item => item.id)).toEqual([10])
  })
})

describe('the services that can take a backup', () => {
  const onServer = (id: number, serverId: number | null) => service({ id, server_id: serverId })

  it('are those on its own server, on a server it can be restored on, or of an unknown server', () => {
    const services = [onServer(10, 1), onServer(11, 2), onServer(12, 3), onServer(13, null)]
    expect(backupServicesFor(services, { server_id: 1, other_server_ids: [3] }).map(item => item.id)).toEqual([10, 12, 13])
    expect(backupServicesFor(services, { server_id: 1, other_server_ids: [] }).map(item => item.id)).toEqual([10, 13])
  })

  it('still need the plan switch, and are all of them without a backup', () => {
    const services = [onServer(10, 1), service({ id: 11, server_id: 1, create_instance_from_backup_enabled: false })]
    expect(backupServicesFor(services, { server_id: 1 }).map(item => item.id)).toEqual([10])
    expect(backupServicesFor(services, null).map(item => item.id)).toEqual([10])
  })
})

describe('the steps', () => {
  it('pick the backup first, then the domain after the service, or the limit', () => {
    const path = { kind: 'installation', type: 'backup' } as const
    expect(resolveInstallationTypeSelected(input([service(), service({ id: 11 })]), 'backup')).toBe('choose-backup')
    expect(resolveAfterServiceChoice(input([service()]), service(), path)).toBe('domain')
    expect(resolveAfterServiceChoice(input([service()]), service({ can_select_reseller_user: true, onboarding: { can_select_reseller_user: true } }), path)).toBe('domain')
    expect(resolveAfterServiceChoice(input([service()]), service({ instance_count: 5 }), path)).toBe('limit')
    expect(serviceActionLabelKey(path, 'domain', service())).toBe('button.domain.set')
  })
})

describe('the flow', () => {
  it('goes from the type to the backup step, then to the domain of the one service that allows it', async () => {
    signIn([service(), service({ id: 11, create_instance_from_backup_enabled: false })])
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()

    await flow.installationTypeSelected('backup')
    expect(onboarding.step).toBe('choose-backup')

    await flow.backupSelected(BACKUP)
    expect(onboarding.selectedBackup).toEqual(BACKUP)
    expect(onboarding.selectedService?.id).toBe(10)
    expect(onboarding.step).toBe('domain')
  })

  it('asks for the service when several allow it, offering only those', async () => {
    signIn([service(), service({ id: 11 }), service({ id: 12, create_instance_from_backup_enabled: false })])
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')

    await flow.backupSelected(BACKUP)

    expect(onboarding.step).toBe('choose-service')
    expect(onboarding.serviceChoices?.map(item => item.id)).toEqual([10, 11])

    await flow.serviceSelected(onboarding.serviceChoices![1]!)
    expect(onboarding.step).toBe('domain')

    flow.changeServiceButtonClicked()
    expect(onboarding.step).toBe('choose-service')
    expect(onboarding.serviceChoices?.map(item => item.id)).toEqual([10, 11])
  })

  it('offers only the services whose server can take the backup', async () => {
    signIn([service({ server_id: 1 }), service({ id: 11, server_id: 2 }), service({ id: 12, server_id: 3 })])
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')

    await flow.backupSelected({ ...BACKUP, server_id: 1, other_server_ids: [3] })

    expect(onboarding.step).toBe('choose-service')
    expect(onboarding.serviceChoices?.map(item => item.id)).toEqual([10, 12])

    await flow.serviceSelected(onboarding.serviceChoices![1]!)
    flow.changeServiceButtonClicked()
    expect(onboarding.serviceChoices?.map(item => item.id)).toEqual([10, 12])
  })

  it('goes straight to the domain of the one service on another server the backup can be restored on', async () => {
    signIn([service({ server_id: 2 }), service({ id: 11, server_id: 3 })])
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')

    await flow.backupSelected({ ...BACKUP, server_id: 1, other_server_ids: [3] })

    expect(onboarding.selectedService?.id).toBe(11)
    expect(onboarding.step).toBe('domain')
  })

  it('shows the note of a backup restored onto another server', async () => {
    signIn([service()])
    vi.mocked(createInstanceFromBackup).mockResolvedValue({
      data: { id: 99 },
      meta: { restored_on_other_server: true, not_restored: ['cron_jobs', 'php'], note: 'Restored on another server; cron jobs and PHP settings were not restored.' },
    })
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')
    await flow.backupSelected(BACKUP)

    await flow.domainSelected({ domain: 'copy.example.com' })

    expect(onboarding.newInstance).toEqual({ id: 99 })
    expect(onboarding.installationError).toBe(false)
    expect(useAlertsStore().activeAlerts).toEqual([expect.objectContaining({
      success: true,
      successMessage: 'Restored on another server; cron jobs and PHP settings were not restored.',
      sticky: true,
    })])
  })

  it('shows no note for a backup restored on its own server', async () => {
    signIn([service()])
    vi.mocked(createInstanceFromBackup).mockResolvedValue({ data: { id: 99 } })
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')
    await flow.backupSelected(BACKUP)

    await flow.domainSelected({ domain: 'copy.example.com' })

    expect(useAlertsStore().activeAlerts).toHaveLength(0)
  })

  it('creates the project from the backup after the domain, with no domain step request, and follows it', async () => {
    signIn([service()])
    vi.mocked(createInstanceFromBackup).mockResolvedValue({ data: { id: 99, domain: 'copy.example.com' } })
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')
    await flow.backupSelected(BACKUP)

    await flow.domainSelected({ domain: 'copy.example.com' })

    expect(createServiceDomain).not.toHaveBeenCalled()
    expect(createInstanceFromBackup).toHaveBeenCalledWith({
      service_id: 10,
      instance_id: 42,
      backup_id: 5,
      domain: 'copy.example.com',
      name: null,
    })
    expect(onboarding.step).toBe('install-progress')
    expect(onboarding.newInstance).toEqual({ id: 99, domain: 'copy.example.com' })
  })

  it('shows a refused create as the failed result with its message', async () => {
    signIn([service()])
    vi.mocked(createInstanceFromBackup).mockRejectedValue(Object.assign(new Error('refused'), {
      isAxiosError: true,
      response: { status: 422, data: { message: 'Only backups of container projects can be used.' } },
    }))
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')
    await flow.backupSelected(BACKUP)

    await flow.domainSelected({ domain: 'copy.example.com' })

    expect(onboarding.installationCompleted).toBe(true)
    expect(onboarding.installationError).toBe(true)
    expect(useAlertsStore().activeAlerts).toHaveLength(1)
  })

  it('Try again opens the backup step again', async () => {
    signIn([service()])
    vi.mocked(createInstanceFromBackup).mockResolvedValue({ data: { id: 99 } })
    const onboarding = useOnboardingStore()
    const flow = useOnboardingFlow()
    flow.start()
    await flow.installationTypeSelected('backup')
    await flow.backupSelected(BACKUP)
    await flow.domainSelected({ domain: 'copy.example.com' })
    onboarding.installationCompleted = true
    onboarding.installationError = true

    await flow.progressTryAgain()

    expect(onboarding.step).toBe('choose-backup')
    expect(onboarding.installationError).toBe(false)
    expect(onboarding.newInstance).toBeNull()
  })
})
