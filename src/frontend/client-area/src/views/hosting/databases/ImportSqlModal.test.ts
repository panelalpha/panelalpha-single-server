import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useDatabaseTransfer } from '@/entities/wordpress/use-database-transfer'
import { getWordPressDatabaseName } from '@/entities/wordpress/wp-tools.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import { mountKit } from '@/test/mount-kit'
import ImportSqlModal from './ImportSqlModal.vue'

const importFile = vi.fn()

vi.mock('@/entities/wordpress/use-database-transfer', () => ({ useDatabaseTransfer: vi.fn() }))
vi.mock('@/entities/wordpress/wp-tools.api', () => ({ getWordPressDatabaseName: vi.fn() }))

async function mountModal () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(ImportSqlModal, {
    props: { 'modelValue': true, 'instanceId': 4, 'folder': 'shop.example', 'onUpdate:modelValue': (value: boolean) => wrapper.setProps({ modelValue: value }) },
    global: { plugins: [pinia] },
  })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountModal>>['wrapper']

// The dialog is teleported to the body.
const byTestId = (id: string) => document.querySelector<HTMLElement>(`[data-testid="${CSS.escape(id)}"]`)

async function chooseFile (name = 'site.sql') {
  const input = byTestId('import-sql-file') as HTMLInputElement
  const file = new File(['select 1'], name)
  Object.defineProperty(input, 'files', { configurable: true, value: [file] })
  input.dispatchEvent(new Event('change'))
  await flushPromises()
  return file
}

async function confirm (wrapper: Mounted) {
  wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', true)
  await flushPromises()
}

async function clickImport (wrapper: Mounted) {
  await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'confirm')
  await flushPromises()
}

describe('ImportSqlModal', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    importFile.mockResolvedValue(true)
    vi.mocked(useDatabaseTransfer).mockReturnValue({ busy: { value: false }, download: vi.fn(), importFile } as never)
    vi.mocked(getWordPressDatabaseName).mockResolvedValue('wpuser_shop')
  })

  it('asks for a .sql file and for the overwrite confirm', async () => {
    const { wrapper } = await mountModal()

    expect((byTestId('import-sql-file') as HTMLInputElement).accept).toBe('.sql')
    const modal = wrapper.findComponent(BasicModal)
    expect(modal.props('confirmRequired')).toBe(true)
    expect(modal.props('confirmed')).toBe(false)
    expect(wrapper.findComponent(BasicModalField).props('field')).toMatchObject({ type: 'checkbox', label: 'form.confirmDatabaseImport' })
    wrapper.unmount()
  })

  it('does not import before the checkbox is ticked', async () => {
    const { wrapper } = await mountModal()

    await chooseFile()
    await clickImport(wrapper)

    expect(importFile).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('does not import without a file, even when confirmed', async () => {
    const { wrapper } = await mountModal()

    await confirm(wrapper)
    await clickImport(wrapper)

    expect(importFile).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('imports the chosen file of the project after the checkbox, then closes', async () => {
    const { wrapper } = await mountModal()

    const file = await chooseFile()
    expect(byTestId('import-sql-file-name')!.textContent!.trim()).toBe('site.sql')
    await confirm(wrapper)
    await clickImport(wrapper)

    expect(importFile).toHaveBeenCalledWith(4, 'shop.example', file)
    expect(wrapper.props('modelValue')).toBe(false)
    wrapper.unmount()
  })

  it('closes on Cancel and imports nothing', async () => {
    const { wrapper } = await mountModal()

    await wrapper.findComponent(BasicModal).vm.$emit('button-click', 'cancel')
    await flushPromises()

    expect(importFile).not.toHaveBeenCalled()
    expect(wrapper.props('modelValue')).toBe(false)
    wrapper.unmount()
  })
})

// The Databases page lists every database of the project, but the import writes to the WordPress one only (wp-config DB_NAME).
describe('ImportSqlModal target database', () => {
  const targetText = () => byTestId('import-sql-target')!.textContent!.replace(/\s+/g, ' ').trim()

  function deferred () {
    let resolve!: (value: string | null) => void
    const promise = new Promise<string | null>(done => {
      resolve = done
    })
    return { promise, resolve }
  }

  beforeEach(() => {
    vi.clearAllMocks()
    importFile.mockResolvedValue(true)
    vi.mocked(useDatabaseTransfer).mockReturnValue({ busy: { value: false }, download: vi.fn(), importFile } as never)
    vi.mocked(getWordPressDatabaseName).mockResolvedValue('wpuser_shop')
  })

  it('names the WordPress database of the project it overwrites', async () => {
    const { wrapper } = await mountModal()

    expect(getWordPressDatabaseName).toHaveBeenCalledTimes(1)
    expect(getWordPressDatabaseName).toHaveBeenCalledWith(4)
    expect(byTestId('import-sql-target')!.dataset.state).toBe('done')
    expect(targetText()).toBe('heading.hosting.databases.import.target wpuser_shop')
    const name = byTestId('import-sql-target-name')!
    expect(name.textContent).toBe('wpuser_shop')
    expect(name.classList).toContain('font-weight-bold')
    wrapper.unmount()
  })

  it('says it is loading until the name is read', async () => {
    const pending = deferred()
    vi.mocked(getWordPressDatabaseName).mockReturnValue(pending.promise)
    const { wrapper } = await mountModal()

    expect(byTestId('import-sql-target')!.dataset.state).toBe('loading')
    expect(targetText()).toBe('message.loading')

    pending.resolve('wpuser_shop')
    await flushPromises()
    expect(byTestId('import-sql-target-name')!.textContent).toBe('wpuser_shop')
    wrapper.unmount()
  })

  it.each([
    ['the read fails', () => vi.mocked(getWordPressDatabaseName).mockRejectedValue(new Error('503'))],
    ['the answer has no name', () => vi.mocked(getWordPressDatabaseName).mockResolvedValue(null)],
  ])('names the WordPress database without a name when %s, and still imports', async (_case, arrange) => {
    arrange()
    const { wrapper } = await mountModal()

    expect(byTestId('import-sql-target')!.dataset.state).toBe('done')
    expect(targetText()).toBe('heading.hosting.databases.import.targetUnknown')
    expect(byTestId('import-sql-target-name')).toBeNull()

    const file = await chooseFile()
    await confirm(wrapper)
    await clickImport(wrapper)
    expect(importFile).toHaveBeenCalledWith(4, 'shop.example', file)
    wrapper.unmount()
  })

  it('shows the name as text, never as HTML', async () => {
    vi.mocked(getWordPressDatabaseName).mockResolvedValue('<img src=x onerror=alert(1)>')
    const { wrapper } = await mountModal()

    const name = byTestId('import-sql-target-name')!
    expect(name.textContent).toBe('<img src=x onerror=alert(1)>')
    expect(name.querySelector('img')).toBeNull()
    wrapper.unmount()
  })

  it('reads the name again when the dialog opens again, and keeps only the newest answer', async () => {
    const first = deferred()
    const second = deferred()
    vi.mocked(getWordPressDatabaseName).mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
    const { wrapper } = await mountModal()

    await wrapper.setProps({ modelValue: false })
    await wrapper.setProps({ modelValue: true })
    await flushPromises()
    expect(getWordPressDatabaseName).toHaveBeenCalledTimes(2)

    second.resolve('wpuser_new')
    await flushPromises()
    first.resolve('wpuser_old')
    await flushPromises()
    expect(byTestId('import-sql-target-name')!.textContent).toBe('wpuser_new')
    wrapper.unmount()
  })
})
