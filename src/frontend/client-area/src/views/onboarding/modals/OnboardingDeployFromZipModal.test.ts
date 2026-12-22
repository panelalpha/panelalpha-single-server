import { flushPromises } from '@vue/test-utils'
import i18next from 'i18next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import OnboardingDeployFromZipModal from './OnboardingDeployFromZipModal.vue'

let host: HTMLDivElement
const translationCalls: Array<{ key: string, options?: Record<string, unknown> }> = []

/** The kit's `t` returns the key, so a `{{size}}` in the copy is proven by the call and its parameter. */
function recordTranslations (): void {
  const fixedT = i18next.getFixedT.bind(i18next)
  vi.spyOn(i18next, 'getFixedT').mockImplementation(((...args: unknown[]) => {
    const translate = fixedT(...(args as [never])) as unknown as (key: string, options?: Record<string, unknown>) => string
    return (key: string, options?: Record<string, unknown>) => {
      translationCalls.push({ key, options })
      return translate(key, options)
    }
  }) as never)
}

/** The parameters the modal passed for a key (the rendered text of the kit is the key itself). */
function translationOptions (key: string): Record<string, unknown> | undefined {
  return translationCalls.find(call => call.key === key)?.options
}

async function mountModal (props: Record<string, unknown> = {}, uploadMaxBytes?: number) {
  const pinia = createPinia()
  setActivePinia(pinia)
  if (uploadMaxBytes !== undefined) {
    useSessionStore().home = { app: { upload_max_bytes: uploadMaxBytes } } as never
  }
  host = document.createElement('div')
  document.body.append(host)
  return mountKit(OnboardingDeployFromZipModal, {
    props: { isOpen: true, ...props },
    attachTo: host,
    global: { plugins: [pinia] },
  })
}

function file (name: string, relativePath?: string): File {
  const created = new File(['x'], name)
  if (relativePath) {
    Object.defineProperty(created, 'webkitRelativePath', { value: relativePath })
  }
  return created
}

function fileEntry (name: string): FileSystemEntry {
  return {
    isFile: true,
    isDirectory: false,
    name,
    file: (resolve: (value: File) => void) => resolve(file(name)),
  } as unknown as FileSystemEntry
}

function directoryEntry (name: string, children: FileSystemEntry[]): FileSystemEntry {
  return {
    isFile: false,
    isDirectory: true,
    name,
    createReader: () => {
      // Two batches, then the empty one that ends the read (as the browser does).
      const batches = [children, []]
      return { readEntries: (callback: (batch: FileSystemEntry[]) => void) => callback(batches.shift() ?? []) }
    },
  } as unknown as FileSystemEntry
}

/** A drop on the zone, carrying the entries a folder-aware browser offers. */
function dropOn (entries: FileSystemEntry[]): void {
  const zone = document.querySelector<HTMLElement>('[data-testid="onboarding-deploy-zip-drop-zone"]')
  if (!zone) {
    throw new Error('drop zone not found')
  }
  const event = new Event('drop', { bubbles: true, cancelable: true })
  Object.defineProperty(event, 'dataTransfer', {
    value: { types: ['Files'], files: [], items: entries.map(entry => ({ webkitGetAsEntry: () => entry })) },
  })
  zone.dispatchEvent(event)
}

/** A pick in the file input (or the folder input), as the picker hands it over. */
function pick (files: File[], testid = 'onboarding-deploy-zip-input'): void {
  const input = document.querySelector<HTMLInputElement>(`[data-testid="${CSS.escape(testid)}"]`)
  if (!input) {
    throw new Error('file input not found')
  }
  Object.defineProperty(input, 'files', { value: files, configurable: true })
  input.dispatchEvent(new Event('change'))
}

function zoneElement (): HTMLElement {
  const zone = document.querySelector<HTMLElement>('[data-testid="onboarding-deploy-zip-drop-zone"]')
  if (!zone) {
    throw new Error('drop zone not found')
  }
  return zone
}

function inputElement (): HTMLInputElement {
  const input = document.querySelector<HTMLInputElement>('[data-testid="onboarding-deploy-zip-input"]')
  if (!input) {
    throw new Error('file input not found')
  }
  return input
}

function dragEvent (type: 'dragenter' | 'dragleave' | 'dragover'): void {
  zoneElement().dispatchEvent(new Event(type, { bubbles: true, cancelable: true }))
}

/** A file entry whose read waits until `release()`: the zone stays in its reading state until then. */
function pendingFileEntry (name: string): { entry: FileSystemEntry, release: () => void } {
  const pending: { resolve?: (value: File) => void } = {}
  const entry = {
    isFile: true,
    isDirectory: false,
    name,
    file: (resolve: (value: File) => void) => {
      pending.resolve = resolve
    },
  } as unknown as FileSystemEntry
  return { entry, release: () => pending.resolve?.(file(name)) }
}

function continueButton (): HTMLButtonElement {
  const button = [...document.querySelectorAll<HTMLButtonElement>('button')].find(b => b.textContent?.includes('button.continue'))
  if (!button) {
    throw new Error('continue button not found')
  }
  return button
}

function selectionLabels (): string[] {
  return [...document.querySelectorAll('.selection-list span.text-truncate')].map(span => span.textContent?.trim() ?? '')
}

function removeButtons (): HTMLButtonElement[] {
  return [...document.querySelectorAll<HTMLButtonElement>('.selection-list button')]
}

/** The error box is on screen. Its copy is a slot of the translation, which the test translation does not render. */
function errorBox (): Element | null {
  return document.querySelector('[data-testid="onboarding-deploy-zip-error"]')
}

/** The error key the modal shows (the component state; the box renders it through the translation slot). */
function errorKey (m: { vm: object }): string | null {
  return (m.vm as unknown as { errorMessage: string | null }).errorMessage
}

afterEach(() => {
  host?.remove()
  translationCalls.length = 0
  vi.restoreAllMocks()
})

describe('OnboardingDeployFromZipModal', () => {
  it('empty state: the drop zone, the what-can-upload hints and a disabled continue', async () => {
    await mountModal()

    expect(document.querySelector('[data-testid="onboarding-deploy-zip-drop-zone"]')?.textContent).toContain('heading.onboarding.zipDeploy.dropZone.title')
    expect(document.querySelector('.what-can-upload')?.textContent).toContain('heading.onboarding.zipDeploy.whatCanIUpload.title')
    // The folder (or files) to pack, and one archive.
    expect(document.querySelectorAll('.what-can-upload__row')).toHaveLength(2)
    expect(document.querySelector('.what-can-upload')?.textContent).toContain('heading.onboarding.zipDeploy.whatCanIUpload.folder.title')
    expect(document.querySelector('[data-testid="onboarding-deploy-zip-folder"]')?.textContent).toContain('heading.onboarding.zipDeploy.file.selectFolder')
    expect(document.querySelector('.selection-list')).toBeNull()
    expect(continueButton().disabled).toBe(true)
  })

  it('names the panel\'s upload limit before a file is picked, in the zone and in what-can-upload', async () => {
    recordTranslations()
    await mountModal()

    expect(translationOptions('heading.onboarding.zipDeploy.dropZone.hint')).toEqual({ size: '256 MB' })
    expect(translationOptions('heading.onboarding.zipDeploy.whatCanIUpload.backup.description')).toEqual({ size: '256 MB' })
  })

  it('names the limit the panel serves, not a fixed 256 MB', async () => {
    recordTranslations()
    await mountModal({}, 5 * 1024 * 1024)

    expect(translationOptions('heading.onboarding.zipDeploy.dropZone.hint')).toEqual({ size: '5 MB' })
  })

  it('filled state: the picked archive is listed, no add-more, continue is enabled', async () => {
    await mountModal()

    pick([file('site.zip')])
    await flushPromises()

    expect(selectionLabels()).toEqual(['site.zip'])
    expect(document.querySelector('.drop-zone__add-more')).toBeNull()
    expect(continueButton().disabled).toBe(false)
  })

  it('the picker takes any file, several at a time, and the folder picker a whole folder', async () => {
    await mountModal()

    expect(inputElement().accept).toBe('')
    expect(inputElement().multiple).toBe(true)
    const folderInput = document.querySelector<HTMLInputElement>('[data-testid="onboarding-deploy-zip-folder-input"]')
    expect(folderInput?.webkitdirectory).toBe(true)
  })

  it('an archive is taken only on its own: the hints and add-more go', async () => {
    const m = await mountModal()

    pick([file('one.tar.gz')])
    await flushPromises()

    expect(document.querySelector('.what-can-upload')).toBeNull()
    expect(document.querySelector('.drop-zone__add-more')).toBeNull()
    expect(errorKey(m)).toBeNull()
  })

  it.each(['note.txt', 'second.zip'])('a pick refused beside an archive (%s) is listed and blocks continue until one of them is removed', async name => {
    const m = await mountModal()
    pick([file('static1.zip')])
    await flushPromises()

    pick([file(name)])
    await flushPromises()

    expect(selectionLabels()).toEqual(['static1.zip', name])
    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.archiveAlone')
    expect(continueButton().disabled).toBe(true)
    continueButton().click()
    expect(m.emitted('next')).toBeUndefined()

    removeButtons()[1]?.click()
    await flushPromises()

    expect(selectionLabels()).toEqual(['static1.zip'])
    expect(errorBox()).toBeNull()
    expect(continueButton().disabled).toBe(false)
  })

  it('a drop refused beside chosen files is listed and blocks continue, and the refusal follows what is left', async () => {
    const m = await mountModal()
    pick([file('index.html')])
    await flushPromises()

    dropOn([fileEntry('dump.sql'), fileEntry('site.zip')])
    await flushPromises()
    expect(selectionLabels()).toEqual(['index.html', 'dump.sql', 'site.zip'])
    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.databaseDump')
    expect(continueButton().disabled).toBe(true)

    removeButtons()[1]?.click()
    await flushPromises()
    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.archiveAlone')
    expect(continueButton().disabled).toBe(true)

    removeButtons()[0]?.click()
    await flushPromises()
    expect(errorKey(m)).toBeNull()
    expect(continueButton().disabled).toBe(false)
  })

  it('a drop of too many folders beside chosen files blocks continue too', async () => {
    const m = await mountModal()
    pick([file('index.html')])
    await flushPromises()

    dropOn(['a', 'b', 'c', 'd', 'e', 'f'].map(name => directoryEntry(name, [])))
    await flushPromises()

    expect(selectionLabels()).toEqual(['index.html'])
    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.maxSelections')
    expect(continueButton().disabled).toBe(true)
  })

  it('takes up to five files and folders, then refuses a sixth', async () => {
    const m = await mountModal()

    pick([file('a.txt'), file('b.txt'), file('c.txt')])
    await flushPromises()
    expect(document.querySelector('.drop-zone__add-more')).not.toBeNull()
    pick([file('d.txt'), file('e.txt')])
    await flushPromises()

    expect(selectionLabels()).toEqual(['a.txt', 'b.txt', 'c.txt', 'd.txt', 'e.txt'])
    expect(document.querySelector('.drop-zone__add-more')).toBeNull()
    expect(document.querySelector('.what-can-upload')).toBeNull()
    expect(errorKey(m)).toBeNull()
  })

  it('a picked database dump is refused with the database error and adds nothing', async () => {
    const m = await mountModal()

    for (const name of ['dump.sql', 'dump.sql.gz', 'data.sqlite', 'data.db']) {
      pick([file(name)])
      await flushPromises()

      expect(selectionLabels()).toEqual([])
      expect(errorBox()).not.toBeNull()
      expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.databaseDump')
    }
    expect(continueButton().disabled).toBe(true)
  })

  it('a batch of two archives is refused and adds nothing', async () => {
    const m = await mountModal()

    pick([file('a.zip'), file('b.zip')])
    await flushPromises()

    expect(selectionLabels()).toEqual([])
    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.archiveAlone')
  })

  it('a dropped folder is read: one row with its name and file count, and its files go on with their paths', async () => {
    recordTranslations()
    const m = await mountModal()

    dropOn([directoryEntry('site', [fileEntry('index.php'), fileEntry('app.css')])])
    await flushPromises()

    expect(errorKey(m)).toBeNull()
    expect(selectionLabels()).toEqual(['heading.onboarding.zipDeploy.selection.folderSummary'])
    expect(translationOptions('heading.onboarding.zipDeploy.selection.folderSummary')).toEqual({ name: 'site', count: 2 })

    continueButton().click()
    await flushPromises()
    const payload = m.emitted('next')?.[0]?.[0] as { uploadItems: File[] }
    expect(payload.uploadItems.map(item => item.webkitRelativePath)).toEqual(['site/index.php', 'site/app.css'])
  })

  it('a folder pick is one row for the folder', async () => {
    recordTranslations()
    const m = await mountModal()

    pick([file('index.php', 'shop/index.php'), file('a.css', 'shop/css/a.css')], 'onboarding-deploy-zip-folder-input')
    await flushPromises()

    expect(errorKey(m)).toBeNull()
    expect(selectionLabels()).toHaveLength(1)
    expect(translationOptions('heading.onboarding.zipDeploy.selection.folderSummary')).toEqual({ name: 'shop', count: 2 })
  })

  it('an empty dropped folder is refused', async () => {
    const m = await mountModal()

    dropOn([directoryEntry('empty', [])])
    await flushPromises()

    expect(errorKey(m)).toBe('heading.onboarding.zipDeploy.file.emptyFolder')
    expect(selectionLabels()).toEqual([])
  })

  it('emits the one archive', async () => {
    const m = await mountModal()

    pick([file('site.zip')])
    await flushPromises()
    continueButton().click()
    await flushPromises()

    const payload = m.emitted('next')?.[0]?.[0] as { uploadItems: File[] }
    expect(payload.uploadItems.map(item => item.name)).toEqual(['site.zip'])
    expect(payload.uploadItems.every(item => item instanceof File)).toBe(true)
  })

  it('removing the selection empties the list and disables continue', async () => {
    const m = await mountModal()

    pick([file('a.zip')])
    await flushPromises()
    removeButtons()[0]?.click()
    await flushPromises()

    expect(selectionLabels()).toEqual([])
    expect(continueButton().disabled).toBe(true)
    expect(m.emitted('next')).toBeUndefined()
  })

  it('highlights the zone while a drag is over it, across child nodes', async () => {
    await mountModal()

    dragEvent('dragenter')
    dragEvent('dragenter')
    dragEvent('dragleave')
    await flushPromises()
    expect(zoneElement().classList.contains('drop-zone--active')).toBe(true)

    dragEvent('dragleave')
    await flushPromises()
    expect(zoneElement().classList.contains('drop-zone--active')).toBe(false)
  })

  it('loading: the empty zone is disabled and ignores clicks, drags and drops', async () => {
    await mountModal({ loading: true })
    const click = vi.spyOn(inputElement(), 'click').mockReturnValue(undefined)

    expect(zoneElement().classList.contains('drop-zone--disabled')).toBe(true)
    zoneElement().click()
    dragEvent('dragenter')
    dropOn([fileEntry('site.zip')])
    await flushPromises()

    expect(click).not.toHaveBeenCalled()
    expect(zoneElement().classList.contains('drop-zone--active')).toBe(false)
    expect(selectionLabels()).toEqual([])
  })

  it('loading with files: the remove button waits', async () => {
    const m = await mountModal()
    pick([file('a.zip')])
    await flushPromises()
    await m.setProps({ loading: true })

    expect(removeButtons().length).toBeGreaterThan(0)
    expect(removeButtons().every(button => button.disabled)).toBe(true)
  })

  it('reading a drop: the spinner and the reading class stay until the entries are read', async () => {
    await mountModal()
    const pending = pendingFileEntry('site.zip')

    dropOn([pending.entry])
    await flushPromises()
    expect(zoneElement().classList.contains('drop-zone--reading')).toBe(true)
    expect(zoneElement().querySelector('.v-progress-circular')).not.toBeNull()

    pending.release()
    await flushPromises()
    expect(zoneElement().classList.contains('drop-zone--reading')).toBe(false)
    expect(selectionLabels()).toEqual(['site.zip'])
  })
})
