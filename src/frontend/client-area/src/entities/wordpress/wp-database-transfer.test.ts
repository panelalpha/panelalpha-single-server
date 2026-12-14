import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { databaseTransferFolder, downloadDatabase, FileStepError, importDatabaseFile, temporaryFilePath, transferErrorMessage, transferFolderOf } from './wp-database-transfer'

vi.mock('@/shared/api/client', () => ({ api: { get: vi.fn(), post: vi.fn() } }))

/** The main domain folder of the project: `<home>/<domain>` is the account's (the home itself belongs to root). */
const FOLDER = 'shop.example'
const FILE = /^shop\.example\/panelalpha-db-(export|import)-\d+\.sql$/

/** The URLs of the calls so far, in order. */
function calls (): string[] {
  return [...vi.mocked(api.get).mock.invocationCallOrder.map((order, index) => ({ order, url: String(vi.mocked(api.get).mock.calls[index]![0]) })),
    ...vi.mocked(api.post).mock.invocationCallOrder.map((order, index) => ({ order, url: String(vi.mocked(api.post).mock.calls[index]![0]) }))]
    .toSorted((a, b) => a.order - b.order)
    .map(call => call.url)
}

function deleteBody (): { disk: string, items: Array<{ type: string, path: string }> } {
  const call = vi.mocked(api.post).mock.calls.find(([url]) => String(url).startsWith('/file-manager/delete/'))
  return call![1] as never
}

describe('databaseTransferFolder', () => {
  it('is the main domain itself: the domain folder of the home', () => {
    expect(databaseTransferFolder('shop.example')).toBe('shop.example')
  })

  it.each([
    ['no domain', undefined],
    ['a null domain', null],
    ['an empty domain', ''],
    ['a dot', '.'],
    ['two dots', '..'],
    ['a name with a slash', 'shop.example/public_html'],
    ['a name with a backslash', String.raw`shop\example`],
  ])('is null for %s, so the transfer is not offered', (_name, domain) => {
    expect(databaseTransferFolder(domain)).toBeNull()
  })
})

describe('transferFolderOf', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
  })

  // A domain change keeps `<old domain>/public_html` as the document root: the folder is the old name's, not the domain's.
  it('is the top folder of the main domain\'s document root', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: [
      { type: 'addon', document_root: '/other.example/public_html' },
      { type: 'main', document_root: '/old.example/public_html' },
    ] } })

    await expect(transferFolderOf(7, 'shop.example')).resolves.toBe('old.example')
    expect(api.get).toHaveBeenCalledWith('/server-accounts/7/domains')
  })

  it.each([
    ['no main domain', { data: { data: [{ type: 'addon', document_root: '/old.example/public_html' }] } }],
    ['a main domain without a document root', { data: { data: [{ type: 'main', document_root: null }] } }],
    ['a document root of one folder (it is served)', { data: { data: [{ type: 'main', document_root: '/public_html' }] } }],
  ])('is the domain folder for %s', async (_name, response) => {
    vi.mocked(api.get).mockResolvedValue(response)

    await expect(transferFolderOf(7, 'shop.example')).resolves.toBe('shop.example')
  })

  it('is the domain folder when the list can not be read', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 403 } })

    await expect(transferFolderOf(7, 'shop.example')).resolves.toBe('shop.example')
  })
})

describe('temporaryFilePath', () => {
  it('is home-relative, in the domain folder (not in the document root), with no leading slash', () => {
    expect(temporaryFilePath(FOLDER, 'export', 5)).toBe('shop.example/panelalpha-db-export-5.sql')
    expect(temporaryFilePath(FOLDER, 'import', 5)).toBe('shop.example/panelalpha-db-import-5.sql')
    expect(temporaryFilePath(FOLDER, 'import', 5).startsWith('/')).toBe(false)
  })
})

describe('downloadDatabase', () => {
  const click = vi.fn()

  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    vi.mocked(api.post).mockReset()
    click.mockReset()
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(click)
    URL.createObjectURL = vi.fn(() => 'blob:dump')
    URL.revokeObjectURL = vi.fn()
    vi.mocked(api.post).mockResolvedValue({ data: { result: { status: 'success', message: 'deleted' } } })
    vi.mocked(api.get).mockResolvedValue({ data: new Blob(['select 1']), headers: { 'content-type': 'application/octet-stream' } })
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('exports, downloads as a blob, saves it, then deletes the file, with one path in all three calls', async () => {
    const result = await downloadDatabase(7, FOLDER)

    expect(result).toEqual({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    expect(calls()).toEqual(['/instances/7/wp/database/export', '/file-manager/download/7', '/file-manager/delete/7'])
    const exportPath = (vi.mocked(api.post).mock.calls[0]![1] as { file: string }).file
    expect(exportPath).toMatch(FILE)
    expect(vi.mocked(api.get).mock.calls[0]![1]).toMatchObject({ params: { disk: 'local', path: exportPath }, responseType: 'blob' })
    expect(deleteBody()).toEqual({ disk: 'local', items: [{ type: 'file', path: exportPath }] })
    expect(URL.createObjectURL).toHaveBeenCalledTimes(1)
    expect(click).toHaveBeenCalledTimes(1)
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:dump')
  })

  it('deletes the file after a failed download and reports the download step', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 500 } })

    const result = await downloadDatabase(7, FOLDER)

    expect(result).toMatchObject({ failedStep: 'download', leftover: null })
    expect(calls()).toEqual(['/instances/7/wp/database/export', '/file-manager/download/7', '/file-manager/delete/7'])
    expect(click).not.toHaveBeenCalled()
  })

  it('treats an HTTP 200 JSON refusal as a failed download, never saves it, and still deletes', async () => {
    const body = new Blob([JSON.stringify({ result: { status: 'error', message: 'File not found.' } })], { type: 'application/json' })
    vi.mocked(api.get).mockResolvedValue({ data: body, headers: { 'content-type': 'application/json' } })

    const result = await downloadDatabase(7, FOLDER)

    expect(result.failedStep).toBe('download')
    expect(result.error).toBeInstanceOf(FileStepError)
    expect(transferErrorMessage(result, key => key)).toBe('File not found.')
    expect(click).not.toHaveBeenCalled()
    expect(calls().at(-1)).toBe('/file-manager/delete/7')
  })

  it.each([
    ['a 504', { isAxiosError: true, response: { status: 504 } }],
    ['a 503', { isAxiosError: true, response: { status: 503 } }],
    ['no answer', { isAxiosError: true }],
  ])('after an export with %s, downloads and deletes nothing but names the path: the dump may still appear', async (_name, error) => {
    vi.mocked(api.post).mockRejectedValue(error)

    const result = await downloadDatabase(7, FOLDER)

    expect(result.failedStep).toBe('export')
    expect(calls()).toEqual(['/instances/7/wp/database/export'])
    const exportPath = (vi.mocked(api.post).mock.calls[0]![1] as { file: string }).file
    expect(result.leftover).toBe(exportPath)
    expect(result.leftoverInUse).toBe(true)
    expect(transferErrorMessage(result, key => key)).toBe('message.longCallMayStillRun')
  })

  it('after a refused export (422), downloads and deletes nothing and names no file: no dump was written', async () => {
    vi.mocked(api.post).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: { message: 'Error establishing a database connection' } } })

    const result = await downloadDatabase(7, FOLDER)

    expect(result).toMatchObject({ failedStep: 'export', leftover: null, leftoverInUse: false })
    expect(calls()).toEqual(['/instances/7/wp/database/export'])
    expect(transferErrorMessage(result, key => key)).toBe('Error establishing a database connection')
  })

  it('names the file when the delete fails after a good download', async () => {
    vi.mocked(api.post)
      .mockResolvedValueOnce({ data: {} })
      .mockResolvedValueOnce({ data: { result: { status: 'error', message: 'Not allowed' } } })

    const result = await downloadDatabase(7, FOLDER)

    expect(result.failedStep).toBeNull()
    expect(result.leftover).toMatch(FILE)
    expect(result.leftoverInUse).toBe(false)
    expect(click).toHaveBeenCalledTimes(1)
  })

  it('names the file when the delete request itself fails after a failed download', async () => {
    vi.mocked(api.get).mockRejectedValue(new Error('boom'))
    vi.mocked(api.post).mockResolvedValueOnce({ data: {} }).mockRejectedValueOnce(new Error('down'))

    const result = await downloadDatabase(7, FOLDER)

    expect(result.failedStep).toBe('download')
    expect(result.leftover).toMatch(FILE)
  })
})

describe('importDatabaseFile', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    vi.mocked(api.post).mockReset()
    vi.mocked(api.post).mockResolvedValue({ data: { result: { status: 'success', message: 'ok' } } })
  })

  it('uploads into the folder, imports the same path, then deletes it', async () => {
    const result = await importDatabaseFile(7, FOLDER, new Blob(['select 1']))

    expect(result).toEqual({ failedStep: null, error: null, leftover: null, leftoverInUse: false })
    expect(calls()).toEqual(['/file-manager/upload/7', '/instances/7/wp/database/import', '/file-manager/delete/7'])
    const form = vi.mocked(api.post).mock.calls[0]![1] as FormData
    const importPath = (vi.mocked(api.post).mock.calls[1]![1] as { file: string }).file
    expect(importPath).toMatch(FILE)
    expect(form.get('path')).toBe(FOLDER)
    expect(form.get('names[]')).toBe(importPath.slice(importPath.lastIndexOf('/') + 1))
    expect(form.get('disk')).toBe('local')
    expect(deleteBody().items).toEqual([{ type: 'file', path: importPath }])
  })

  it('deletes the uploaded file after a failed import and reports the import step', async () => {
    vi.mocked(api.post)
      .mockResolvedValueOnce({ data: { result: { status: 'success' } } })
      .mockRejectedValueOnce({ isAxiosError: true, response: { status: 422, data: { message: 'ERROR 1064 at line 3' } } })
      .mockResolvedValueOnce({ data: { result: { status: 'success' } } })

    const result = await importDatabaseFile(7, FOLDER, new Blob(['x']))

    expect(result).toMatchObject({ failedStep: 'import', leftover: null, leftoverInUse: false })
    expect(calls()).toEqual(['/file-manager/upload/7', '/instances/7/wp/database/import', '/file-manager/delete/7'])
    expect(transferErrorMessage(result, key => key)).toBe('ERROR 1064 at line 3')
  })

  it('does not import or delete when the upload is refused (also a warning)', async () => {
    vi.mocked(api.post).mockResolvedValueOnce({ data: { result: { status: 'warning', message: 'notAllUploaded' } } })

    const result = await importDatabaseFile(7, FOLDER, new Blob(['x']))

    expect(result.failedStep).toBe('upload')
    expect(calls()).toEqual(['/file-manager/upload/7'])
  })

  it('names the file when the delete fails after the import', async () => {
    vi.mocked(api.post)
      .mockResolvedValueOnce({ data: { result: { status: 'success' } } })
      .mockResolvedValueOnce({ data: {} })
      .mockRejectedValueOnce(new Error('down'))

    const result = await importDatabaseFile(7, FOLDER, new Blob(['x']))

    expect(result.failedStep).toBeNull()
    expect(result.leftover).toMatch(FILE)
  })

  it.each([
    ['no answer', { isAxiosError: true }],
    ['a 503', { isAxiosError: true, response: { status: 503 } }],
    ['a 504', { isAxiosError: true, response: { status: 504 } }],
  ])('after an import with %s, keeps the file (the import may still read it) and names its path', async (_name, error) => {
    vi.mocked(api.post)
      .mockResolvedValueOnce({ data: { result: { status: 'success' } } })
      .mockRejectedValueOnce(error)
      .mockResolvedValueOnce({ data: {} })

    const result = await importDatabaseFile(7, FOLDER, new Blob(['x']))

    expect(calls()).toEqual(['/file-manager/upload/7', '/instances/7/wp/database/import'])
    const importPath = (vi.mocked(api.post).mock.calls[1]![1] as { file: string }).file
    expect(result).toMatchObject({ failedStep: 'import', leftover: importPath, leftoverInUse: true })
    expect(transferErrorMessage(result, key => key)).toBe('message.longCallMayStillRun')
  })
})
