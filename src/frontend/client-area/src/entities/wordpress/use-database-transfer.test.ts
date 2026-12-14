import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { useDatabaseTransfer } from './use-database-transfer'
import * as transfer from './wp-database-transfer'

vi.mock('i18next-vue', () => ({
  useTranslation: () => ({ t: (key: string, options?: { path?: string }) => (options?.path ? `${key}:${options.path}` : key) }),
}))

vi.mock('./wp-database-transfer', async importActual => ({
  ...await importActual<Record<string, unknown>>(),
  downloadDatabase: vi.fn(),
  importDatabaseFile: vi.fn(),
  transferFolderOf: vi.fn(async (_id: unknown, folder: string) => folder),
}))

describe('useDatabaseTransfer', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
  })

  it('shows a success alert for a finished download', async () => {
    vi.mocked(transfer.downloadDatabase).mockResolvedValue({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    const alerts = useAlertsStore()

    await expect(useDatabaseTransfer().download(3, 'shop.example')).resolves.toBe(true)

    expect(transfer.downloadDatabase).toHaveBeenCalledWith(3, 'shop.example')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'message.instance.databaseTransfer.downloaded' })
  })

  it('shows the error and the path of a file that could not be deleted', async () => {
    vi.mocked(transfer.importDatabaseFile).mockResolvedValue({
      failedStep: 'import',
      error: { isAxiosError: true, response: { status: 422, data: { message: 'Bad SQL' } } },
      leftover: 'shop.example/panelalpha-db-import-1.sql',
      leftoverInUse: false,
    })
    const alerts = useAlertsStore()
    const file = new Blob(['x'])

    await expect(useDatabaseTransfer().importFile(3, 'shop.example', file)).resolves.toBe(false)

    expect(transfer.importDatabaseFile).toHaveBeenCalledWith(3, 'shop.example', file)
    const shown = alerts.activeAlerts.map(alert => alert.errorMessage)
    expect(shown).toEqual(['Bad SQL', 'message.instance.databaseTransfer.leftover:shop.example/panelalpha-db-import-1.sql'])
  })

  it('names a file kept because the server may still use it with the "still in use" text, not the "could not delete" text', async () => {
    vi.mocked(transfer.downloadDatabase).mockResolvedValue({
      failedStep: 'export',
      error: { isAxiosError: true, response: { status: 504 } },
      leftover: 'shop.example/panelalpha-db-export-1.sql',
      leftoverInUse: true,
    })
    const alerts = useAlertsStore()

    await expect(useDatabaseTransfer().download(3, 'shop.example')).resolves.toBe(false)

    const shown = alerts.activeAlerts.map(alert => alert.errorMessage)
    expect(shown).toEqual(['message.longCallMayStillRun', 'message.instance.databaseTransfer.leftoverInUse:shop.example/panelalpha-db-export-1.sql'])
  })

  // A domain change keeps the folder of the old name: the dump went into a folder named after the new domain, which does not exist.
  it('downloads into and imports from the folder the project has after a domain change', async () => {
    vi.mocked(transfer.transferFolderOf).mockResolvedValue('old.example')
    vi.mocked(transfer.downloadDatabase).mockResolvedValue({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    vi.mocked(transfer.importDatabaseFile).mockResolvedValue({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    const file = new Blob(['x'])

    await useDatabaseTransfer().download(3, 'shop.example')
    await useDatabaseTransfer().importFile(3, 'shop.example', file)

    expect(transfer.downloadDatabase).toHaveBeenCalledWith(3, 'old.example')
    expect(transfer.importDatabaseFile).toHaveBeenCalledWith(3, 'old.example', file)
  })

  it('is busy while the chain runs and starts no second chain', async () => {
    let finish: (value: transfer.DatabaseTransferResult) => void = () => undefined
    vi.mocked(transfer.downloadDatabase).mockReturnValue(new Promise(resolve => {
      finish = resolve
    }))
    const { busy, download } = useDatabaseTransfer()

    const first = download(3, 'shop.example')
    expect(busy.value).toBe(true)
    await expect(download(3, 'shop.example')).resolves.toBe(false)
    // The chain looks up the folder first, so the download starts a tick later.
    await vi.waitFor(() => expect(transfer.downloadDatabase).toHaveBeenCalledTimes(1))

    finish({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    await first
    expect(busy.value).toBe(false)
  })
})
