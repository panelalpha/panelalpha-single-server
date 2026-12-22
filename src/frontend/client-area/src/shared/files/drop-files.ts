// What a drop of files on the project list may contain. Pure module, shared by the project list drop zone (`views/projects`)
// and the onboarding that receives the files (`views/onboarding`). The error keys are the legacy ones.
//
// The Engine deploys one archive (`.zip` or `.tar.gz`, also named `.tgz`). One archive picked on its own is uploaded as it is; folders and
// other files (up to `MAX_FILE_SELECTIONS` picks, as the old panel took) are packed into one zip in the browser first (`deployUploadFile`).
// A database dump is refused: a deploy imports no database, and packed into the project it would only be served as a file. So is an
// archive of a format the Engine does not unpack (`.tar`, `.rar`, …) picked on its own: packed into a zip it would be deployed still
// packed, a project of one file the Engine finds no application in.

import { formatBytes } from '@/shared/format/format-bytes'
import { MAX_ZIP_BYTES, MAX_ZIP_ENTRIES, packZip, zipSize } from './zip-pack'

export const MAX_FILE_SELECTIONS = 5

const ALLOWED_STANDALONE_EXTENSIONS = new Set(['zip', 'tar.gz'])

/** Database dumps the old panel offered to import with a deploy; the Engine's deploy imports none. */
const DATABASE_DUMP_SUFFIXES = ['.sql', '.sql.gz', '.sqlite', '.db'] as const

/** Archives the Engine does not unpack. Picked on their own they are refused rather than packed into a zip as a plain file. */
const UNSUPPORTED_ARCHIVE_SUFFIXES = [
  '.tar', '.tar.bz2', '.tbz', '.tbz2', '.tar.xz', '.txz', '.tar.zst', '.tzst', '.tar.lz', '.tar.lzma', '.rar', '.7z',
] as const

export const DROP_ERROR_KEYS = {
  empty: 'heading.onboarding.zipDeploy.file.empty',
  emptyFolder: 'heading.onboarding.zipDeploy.file.emptyFolder',
  readFailed: 'heading.onboarding.zipDeploy.file.readFailed',
  maxSelections: 'heading.onboarding.zipDeploy.file.maxSelections',
  databaseDump: 'heading.onboarding.zipDeploy.file.databaseDump',
  unsupportedArchive: 'heading.onboarding.zipDeploy.file.unsupportedArchive',
  archiveAlone: 'heading.onboarding.zipDeploy.file.archiveAlone',
  duplicateName: 'heading.onboarding.zipDeploy.file.duplicateName',
  tooLarge: 'heading.onboarding.zipDeploy.file.tooLarge',
  emptyArchive: 'heading.onboarding.zipDeploy.file.emptyArchive',
} as const

export interface DropSelection {
  /** A file picked on its own, or a folder with every file below it. */
  kind: 'file' | 'directory'
  label: string
  files: File[]
}

export interface DropSelectionsResult {
  selections: DropSelection[]
  errorKey: string | null
  /** Values of the message's placeholders (the size limit for `tooLarge`, the name for `duplicateName`). */
  errorParams?: Record<string, unknown>
  /** The picks the rules refused, for a host that lists them so the user can see what to remove. */
  refused?: DropSelection[]
}

/** A refusal of the files, as the selection rules answer it. */
export interface DropRefusal {
  errorKey: string
  errorParams?: Record<string, unknown>
}

type FileLike = Pick<File, 'name'> & { webkitRelativePath?: string }

/** The archive type of a name: `zip`, or `tar.gz` for `.tar.gz` and its short form `.tgz` (the Engine unpacks both); null for any other. */
export function getFileExtension (name: string | null | undefined): string | null {
  const lower = (name || '').toLowerCase()
  if (lower.endsWith('.tar.gz') || lower.endsWith('.tgz')) {
    return 'tar.gz'
  }
  if (lower.endsWith('.zip')) {
    return 'zip'
  }
  return null
}

/** An archive the Engine deploys as it is: `.zip` or `.tar.gz` (`.tgz`). */
export function isAllowedStandaloneFile (file: Pick<File, 'name'>): boolean {
  const extension = getFileExtension(file.name)
  return extension !== null && ALLOWED_STANDALONE_EXTENSIONS.has(extension)
}

export function isDatabaseDump (file: Pick<File, 'name'>): boolean {
  const lower = (file.name || '').toLowerCase()
  return DATABASE_DUMP_SUFFIXES.some(suffix => lower.endsWith(suffix))
}

/** An archive the Engine cannot unpack (`.tar`, `.tar.bz2`, `.rar`, …). */
export function isUnsupportedArchive (file: Pick<File, 'name'>): boolean {
  const lower = (file.name || '').toLowerCase()
  return UNSUPPORTED_ARCHIVE_SUFFIXES.some(suffix => lower.endsWith(suffix))
}

export function flattenSelections (selections: readonly DropSelection[]): File[] {
  return selections.flatMap(selection => selection.files)
}

/** The name an upload is stored under: the path below the dropped folder for a file picked from a folder, else the file name. */
export function getUploadFilename (file: FileLike): string {
  return file.webkitRelativePath || file.name || ''
}

/** The file's path inside the packed archive: its folder path, `\` as `/`, without a leading `/` or empty and `.` segments. */
export function archivePathOf (file: FileLike): string {
  return getUploadFilename(file)
    .replaceAll('\\', '/')
    .split('/')
    .filter(segment => segment !== '' && segment !== '.')
    .join('/')
}

/**
 * The picked files as selections: the files of one folder (by the first segment of their path) are one selection, any other file
 * is its own. The order is the order of the first file of each.
 */
export function groupFiles (files: readonly File[]): DropSelection[] {
  const selections: DropSelection[] = []
  const folders = new Map<string, DropSelection>()
  for (const file of files) {
    const path = archivePathOf(file)
    if (!file.webkitRelativePath || !path.includes('/')) {
      selections.push({ kind: 'file', label: file.name, files: [file] })
      continue
    }
    const root = path.split('/', 1)[0]!
    let folder = folders.get(root)
    if (!folder) {
      folder = { kind: 'directory', label: root, files: [] }
      folders.set(root, folder)
      selections.push(folder)
    }
    folder.files.push(file)
  }
  return selections
}

/** One archive picked on its own: uploaded as it is, nothing to pack. */
export function isSingleArchive (selections: readonly DropSelection[]): boolean {
  const only = selections.length === 1 ? selections[0] : undefined
  return only?.kind === 'file' && only.files.length === 1 && isAllowedStandaloneFile(only.files[0]!)
}

/** The bytes the upload will be: the archive itself, or the stored zip the files are packed into. */
export function uploadSize (selections: readonly DropSelection[]): number {
  if (isSingleArchive(selections)) {
    return selections[0]!.files[0]!.size
  }
  return zipSize(flattenSelections(selections).map(file => ({ path: archivePathOf(file), size: file.size })))
}

/**
 * The rules every upload of the files deploy meets, for the picks together: a database dump and an archive the Engine cannot unpack
 * are refused, an archive is uploaded only on its own, at most `MAX_FILE_SELECTIONS` picks, no empty folder, no two files of one path
 * in the packed archive, and the upload within the panel's limit (`maxBytes`). Null when the picks may be uploaded.
 */
export function checkSelections (selections: readonly DropSelection[], maxBytes = Number.POSITIVE_INFINITY): DropRefusal | null {
  const looseFiles = selections.filter(selection => selection.kind === 'file').flatMap(selection => selection.files)
  if (looseFiles.some(file => isDatabaseDump(file))) {
    return { errorKey: DROP_ERROR_KEYS.databaseDump }
  }
  const unsupported = looseFiles.find(file => isUnsupportedArchive(file))
  if (unsupported) {
    return { errorKey: DROP_ERROR_KEYS.unsupportedArchive, errorParams: { name: unsupported.name } }
  }
  if (selections.length > MAX_FILE_SELECTIONS) {
    return { errorKey: DROP_ERROR_KEYS.maxSelections, errorParams: { count: MAX_FILE_SELECTIONS } }
  }
  if (selections.length > 1 && looseFiles.some(file => isAllowedStandaloneFile(file))) {
    return { errorKey: DROP_ERROR_KEYS.archiveAlone }
  }
  if (selections.some(selection => selection.files.length === 0)) {
    return { errorKey: DROP_ERROR_KEYS.emptyFolder }
  }
  // A 0-byte archive holds nothing to deploy: the upload refuses it after the wizard has made the project, which would then wait for
  // its files for ever.
  const emptyArchive = isSingleArchive(selections) ? looseFiles.find(file => file.size === 0) : undefined
  if (emptyArchive) {
    return { errorKey: DROP_ERROR_KEYS.emptyArchive, errorParams: { name: emptyArchive.name } }
  }
  if (!isSingleArchive(selections)) {
    const seen = new Set<string>()
    for (const file of flattenSelections(selections)) {
      const path = archivePathOf(file)
      if (path === '' || seen.has(path)) {
        return { errorKey: DROP_ERROR_KEYS.duplicateName, errorParams: { name: path || file.name } }
      }
      seen.add(path)
    }
  }
  // A packed archive also stays within a zip without ZIP64.
  const limit = isSingleArchive(selections) ? maxBytes : Math.min(maxBytes, MAX_ZIP_BYTES)
  if (uploadSize(selections) > limit || flattenSelections(selections).length > MAX_ZIP_ENTRIES) {
    return { errorKey: DROP_ERROR_KEYS.tooLarge, errorParams: { size: formatBytes(limit, 0) } }
  }
  return null
}

/** The rules for picks added to the ones already chosen: a refused batch adds nothing. */
function addSelections (added: DropSelection[], existing: readonly DropSelection[], maxBytes?: number): DropSelectionsResult {
  if (added.length === 0) {
    return { selections: [], errorKey: null }
  }
  const refusal = checkSelections([...existing, ...added], maxBytes)
  if (refusal) {
    return { selections: [], ...refusal, refused: added }
  }
  return { selections: added, errorKey: null }
}

/** The picker's files (a folder pick carries `webkitRelativePath`), checked with the picks already chosen. */
export function selectionsFromFileList (
  files: File[],
  existing: readonly DropSelection[] = [],
  maxBytes = Number.POSITIVE_INFINITY,
): DropSelectionsResult {
  return addSelections(groupFiles(files), existing, maxBytes)
}

function getFileFromEntry (entry: FileSystemEntry): Promise<File> {
  return new Promise((resolve, reject) => {
    (entry as FileSystemFileEntry).file(resolve, reject)
  })
}

/** Every entry of a folder: the reader answers in batches until an empty one. */
function readAllDirectoryEntries (reader: FileSystemDirectoryReader): Promise<FileSystemEntry[]> {
  return new Promise((resolve, reject) => {
    const entries: FileSystemEntry[] = []
    const readBatch = (): void => {
      reader.readEntries(batch => {
        if (batch.length === 0) {
          resolve(entries)
          return
        }
        entries.push(...batch)
        readBatch()
      }, reject)
    }
    readBatch()
  })
}

/** A dropped file carries no folder path; the archive needs it, so it is set as a folder pick sets it. */
function withRelativePath (file: File, relativePath: string): File {
  try {
    Object.defineProperty(file, 'webkitRelativePath', { value: relativePath, configurable: true })
  } catch {
    // An environment that refuses the property: the file keeps its own (empty) path and lands at the top of the archive.
  }
  return file
}

/** The files below a dropped folder, each with its path from the folder's own name. */
async function collectFolderFiles (entry: FileSystemEntry, prefix: string): Promise<File[]> {
  if (entry.isFile) {
    const file = await getFileFromEntry(entry)
    return [withRelativePath(file, `${prefix}${file.name}`)]
  }
  if (!entry.isDirectory) {
    return []
  }
  const children = await readAllDirectoryEntries((entry as FileSystemDirectoryEntry).createReader())
  const files: File[] = []
  for (const child of children) {
    files.push(...await collectFolderFiles(child, `${prefix}${entry.name}/`))
  }
  return files
}

export async function selectionsFromEntries (
  entries: FileSystemEntry[],
  existing: readonly DropSelection[] = [],
  maxBytes?: number,
): Promise<DropSelectionsResult> {
  // The count first, so a drop of too many picks reads no folder.
  if (entries.length > MAX_FILE_SELECTIONS) {
    return { selections: [], errorKey: DROP_ERROR_KEYS.maxSelections, errorParams: { count: MAX_FILE_SELECTIONS } }
  }
  const added: DropSelection[] = []
  for (const entry of entries) {
    if (entry.isDirectory) {
      added.push({ kind: 'directory', label: entry.name, files: await collectFolderFiles(entry, '') })
    } else if (entry.isFile) {
      const file = await getFileFromEntry(entry)
      added.push({ kind: 'file', label: file.name, files: [file] })
    }
  }
  return addSelections(added, existing, maxBytes)
}

/** Entries (to read a folder) when the browser offers `webkitGetAsEntry`, otherwise the plain `files` list. */
export async function selectionsFromDataTransfer (
  dataTransfer: DataTransfer | null | undefined,
  options: { existing?: readonly DropSelection[], maxBytes?: number } = {},
): Promise<DropSelectionsResult> {
  const existing = options.existing ?? []
  try {
    const items = dataTransfer?.items
    const entries: FileSystemEntry[] = []
    if (items && items.length > 0) {
      for (const item of items) {
        const entry = item?.webkitGetAsEntry?.()
        if (entry) {
          entries.push(entry)
        }
      }
    }
    if (entries.length > 0) {
      return await selectionsFromEntries(entries, existing, options.maxBytes)
    }
    return selectionsFromFileList(Array.from(dataTransfer?.files ?? []), existing, options.maxBytes)
  } catch {
    return { selections: [], errorKey: DROP_ERROR_KEYS.readFailed }
  }
}

export function dataTransferHasFiles (dataTransfer: DataTransfer | null | undefined): boolean {
  if (!dataTransfer || !dataTransfer.types) {
    return false
  }
  return Array.from(dataTransfer.types).includes('Files')
}

/** The packed archive's name: the first folder's, or the first file's without its extension; `project` when nothing is left. */
export function packedArchiveName (selections: readonly DropSelection[]): string {
  const first = selections[0]
  const base = first?.kind === 'directory'
    ? first.label
    : (first?.label ?? '').replace(/\.[^.]*$/, '')
  const safe = base.replaceAll(/[\\/:*?"<>|]+/g, '-').trim()
  return `${safe === '' ? 'project' : safe}.zip`
}

/**
 * The one file the deploy uploads: one archive as it is, any other picks packed into a stored zip (each file at its folder path).
 * The caller checked the picks first (`checkSelections`), which also keeps a packed archive within what a zip without ZIP64 holds.
 */
export async function deployUploadFile (files: readonly File[]): Promise<File> {
  const selections = groupFiles(files)
  if (isSingleArchive(selections)) {
    return files[0]!
  }
  const archive = await packZip(files.map(file => ({ path: archivePathOf(file), file })))
  return new File([archive], packedArchiveName(selections), { type: 'application/zip', lastModified: Date.now() })
}

/**
 * The file's own type when the browser knows it, else the type
 * of its extension.
 */
export function getUploadContentType (ext: string | null, file: Pick<File, 'type'>): string {
  if (file.type) {
    return file.type
  }
  switch (ext) {
    case 'zip': {
      return 'application/zip'
    }
    case 'tar.gz': {
      return 'application/gzip'
    }
    default: {
      return 'application/octet-stream'
    }
  }
}

/** What an upload payload may carry: the drop's `uploadItems`, a `files` list or one `file`. */
export interface UploadPayload {
  uploadItems?: File[]
  files?: File[]
  file?: File | null
}

/** The first list that has files, else none. */
export function normalizePayloadFiles (payload: UploadPayload | null | undefined): File[] {
  if (payload?.uploadItems?.length) {
    return payload.uploadItems
  }
  if (payload?.files?.length) {
    return payload.files
  }
  if (payload?.file) {
    return [payload.file]
  }
  return []
}
