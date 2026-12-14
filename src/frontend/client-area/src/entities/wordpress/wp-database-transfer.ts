import { getBlobDownload } from '@/shared/api/blob-download'
import { api } from '@/shared/api/client'
import { getErrorMessage, getLongCallErrorMessage, isLongCallFailure } from '@/shared/api/error-message'
import { exportDatabase, importDatabase } from './wp-tools.api'

// Database download and SQL import of a WordPress project on PHP hosting. Both go through a temporary SQL file in the project home:
// the Engine tools read and write a file, and the file manager moves it to and from the browser. The file is deleted when the work is done,
// whether it worked or not. The file manager calls are here and not imported from the hosting views: entities do not import view code.
//
// The file goes into the folder of the project's main domain (`<home>/<domain>`). The project home belongs to root, so the account can not
// create a folder there, and the Engine tools do not create one. The Engine creates the domain folder for the account (mode 0755) and keeps
// the document root one level below it (`<domain>/public_html`), so a file there is writable by the tools and not served on the web.

/**
 * The home-relative folder of the temporary files for a project's main domain, or null when the project has none (or the name is not one
 * plain folder name). Without it there is no folder to use, so the transfer is not offered.
 */
export function databaseTransferFolder (domain: string | null | undefined): string | null {
  if (typeof domain !== 'string' || domain === '' || domain === '.' || domain === '..' || domain.includes('/') || domain.includes('\\')) {
    return null
  }
  return domain
}

/**
 * The folder of the temporary files as the project has it now: the top folder of the main domain's document root, read from the domains
 * list. A domain change keeps the folder of the old name (`<old domain>/public_html` stays the document root), so a folder named after the
 * current domain does not exist and the export failed. `fallback` (the `databaseTransferFolder` of the domain) is used when the list can
 * not be read (the user may lack the privilege) or the root is one folder only: a file in the document root itself is served on the web.
 */
export async function transferFolderOf (instanceId: number | string, fallback: string): Promise<string> {
  try {
    const { data } = await api.get<{ data?: Array<{ type?: string, document_root?: string | null }> }>(`/server-accounts/${instanceId}/domains`)
    const root = data.data?.find(row => row.type === 'main')?.document_root
    const segments = typeof root === 'string' ? root.split('/').filter(segment => segment !== '') : []
    return segments.length >= 2 ? (databaseTransferFolder(segments[0]) ?? fallback) : fallback
  } catch {
    return fallback
  }
}

/** The disk of every file manager call. */
const FM_DISK = 'local'

export type DatabaseTransferStep = 'export' | 'download' | 'upload' | 'import'

export interface DatabaseTransferResult {
  /** The step that failed, `null` when the whole chain worked. */
  failedStep: DatabaseTransferStep | null
  /** What the failed step threw. */
  error: unknown
  /** The home-relative path of a temporary file that may be left behind (the user has to remove it), else `null`. */
  leftover: string | null
  /**
   * True when the file was kept on purpose: the export or import may still be running on the server (`isLongCallFailure`), so the file
   * may still appear or still be read. False when a delete was tried and failed.
   */
  leftoverInUse: boolean
}

/** A file manager call that answered HTTP 200 with a refusal (`{ result: { status: 'error', message } }`). */
export class FileStepError extends Error {}

/**
 * A home-relative file path (no leading `/`) in the domain folder: the one string the Engine tool and the file manager both read.
 * `folder` is the answer of `databaseTransferFolder`.
 */
export function temporaryFilePath (folder: string, kind: 'export' | 'import', now: number = Date.now()): string {
  return `${folder}/panelalpha-db-${kind}-${now}.sql`
}

function baseName (path: string): string {
  return path.slice(path.lastIndexOf('/') + 1)
}

function refusal (body: unknown): string | null {
  const result = (body as { result?: { status?: unknown, message?: unknown } | null } | null | undefined)?.result
  if (!result || typeof result !== 'object') {
    return null
  }
  if (result.status === 'success') {
    return null
  }
  return typeof result.message === 'string' && result.message !== '' ? result.message : 'error'
}

/** The refusal in a JSON body text, or null when the text is no refusal (or no JSON). */
function refusalOfText (text: string): string | null {
  try {
    return refusal(JSON.parse(text))
  } catch {
    return null
  }
}

/** `GET /file-manager/download/{id}` as a Blob. A refusal arrives as HTTP 200 JSON and is thrown, so it is never saved as the file. */
export async function downloadTemporaryFile (accountId: number | string, path: string): Promise<Blob> {
  const { blob, jsonText } = await getBlobDownload(`/file-manager/download/${accountId}`, { disk: FM_DISK, path })
  const message = jsonText === null ? null : refusalOfText(jsonText)
  if (message !== null) {
    throw new FileStepError(message)
  }
  return blob
}

/** `POST /file-manager/upload/{id}`: `file` goes into `folder` under `name`. Throws on a refusal (also a warning, "not all uploaded"). */
export async function uploadTemporaryFile (accountId: number | string, folder: string, name: string, file: Blob): Promise<void> {
  const form = new FormData()
  form.append('disk', FM_DISK)
  form.append('path', folder)
  form.append('overwrite', '0')
  form.append('files[]', file, name)
  form.append('names[]', name)
  const { data } = await api.post<unknown>(`/file-manager/upload/${accountId}`, form)
  const message = refusal(data)
  if (message !== null) {
    throw new FileStepError(message)
  }
}

/** `POST /file-manager/delete/{id}` of one file. Throws on a failed request and on a refusal. */
export async function deleteTemporaryFile (accountId: number | string, path: string): Promise<void> {
  const { data } = await api.post<unknown>(`/file-manager/delete/${accountId}`, { disk: FM_DISK, items: [{ type: 'file', path }] })
  const message = refusal(data)
  if (message !== null) {
    throw new FileStepError(message)
  }
}

/** Saves a Blob as a file of the browser: a temporary object URL and a click on a download link. */
export function saveBlob (blob: Blob, name: string): void {
  const url = URL.createObjectURL(blob)
  try {
    const link = document.createElement('a')
    link.href = url
    link.download = name
    document.body.append(link)
    link.click()
    link.remove()
  } finally {
    URL.revokeObjectURL(url)
  }
}

/** Deletes the temporary file; the path comes back when that fails, so the user can be told to remove it. */
async function cleanUp (accountId: number | string, path: string): Promise<string | null> {
  try {
    await deleteTemporaryFile(accountId, path)
    return null
  } catch {
    return path
  }
}

/** The result of a failed slow tool that may still run on the server: nothing is deleted, the path is named. */
function stillRunning (failedStep: 'export' | 'import', error: unknown, path: string): DatabaseTransferResult {
  return { failedStep, error, leftover: path, leftoverInUse: true }
}

/**
 * Exports the database into `folder` (the answer of `databaseTransferFolder`), downloads the dump, then deletes it. The delete runs after
 * the download has finished, whether it worked or not. A refused export leaves no file to delete. An export with no answer, a 503 or a 504
 * may still be running and write the dump later, so nothing is deleted and the path comes back. Never throws: the result says which step
 * failed.
 */
export async function downloadDatabase (instanceId: number | string, folder: string): Promise<DatabaseTransferResult> {
  const path = temporaryFilePath(folder, 'export')
  try {
    await exportDatabase(instanceId, path)
  } catch (error) {
    return isLongCallFailure(error)
      ? stillRunning('export', error, path)
      : { failedStep: 'export', error, leftover: null, leftoverInUse: false }
  }
  let failure: { error: unknown } | null = null
  try {
    saveBlob(await downloadTemporaryFile(instanceId, path), baseName(path))
  } catch (error) {
    failure = { error }
  }
  const leftover = await cleanUp(instanceId, path)
  return failure
    ? { failedStep: 'download', error: failure.error, leftover, leftoverInUse: false }
    : { failedStep: null, error: null, leftover, leftoverInUse: false }
}

/**
 * Uploads the SQL file into `folder` (the answer of `databaseTransferFolder`), imports it, then deletes the uploaded copy. The delete runs
 * after the import has finished, whether it worked or not. A failed upload leaves no file to delete. An import with no answer, a 503 or a
 * 504 may still be reading the file, so it is not deleted and the path comes back. Never throws: the result says which step failed.
 */
export async function importDatabaseFile (instanceId: number | string, folder: string, file: Blob): Promise<DatabaseTransferResult> {
  const path = temporaryFilePath(folder, 'import')
  try {
    await uploadTemporaryFile(instanceId, folder, baseName(path), file)
  } catch (error) {
    return { failedStep: 'upload', error, leftover: null, leftoverInUse: false }
  }
  let failure: { error: unknown } | null = null
  try {
    await importDatabase(instanceId, path)
  } catch (error) {
    if (isLongCallFailure(error)) {
      return stillRunning('import', error, path)
    }
    failure = { error }
  }
  const leftover = await cleanUp(instanceId, path)
  return failure
    ? { failedStep: 'import', error: failure.error, leftover, leftoverInUse: false }
    : { failedStep: null, error: null, leftover, leftoverInUse: false }
}

/**
 * The error text of a failed step. Export and import are slow tools: no answer, 503 and 504 read as "it may still be running". The file
 * manager steps are not, so they show the usual text (or the refusal text of the file manager).
 */
export function transferErrorMessage (result: DatabaseTransferResult, t: (key: string) => string): string {
  if (result.failedStep === 'export' || result.failedStep === 'import') {
    return getLongCallErrorMessage(result.error, t)
  }
  if (result.error instanceof FileStepError && result.error.message !== 'error') {
    return result.error.message
  }
  return getErrorMessage(result.error)
}
