import { describe, expect, it } from 'vitest'
import {
  archivePathOf,
  checkSelections,
  dataTransferHasFiles,
  deployUploadFile,
  DROP_ERROR_KEYS,
  flattenSelections,
  getFileExtension,
  getUploadContentType,
  getUploadFilename,
  groupFiles,
  isAllowedStandaloneFile,
  isDatabaseDump,
  isSingleArchive,
  MAX_FILE_SELECTIONS,
  normalizePayloadFiles,
  packedArchiveName,
  selectionsFromDataTransfer,
  selectionsFromEntries,
  selectionsFromFileList,
} from './drop-files'
import { zipSize } from './zip-pack'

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
      // two batches, then an empty one (the legacy reader loops until it gets an empty batch)
      const batches = [children.slice(0, 1), children.slice(1), []]
      return { readEntries: (callback: (batch: FileSystemEntry[]) => void) => callback(batches.shift() ?? []) }
    },
  } as unknown as FileSystemEntry
}

function dataTransfer (entries: FileSystemEntry[] | null, files: File[] = [], types: string[] = ['Files']): DataTransfer {
  return {
    types,
    files,
    items: entries === null ? [] : entries.map(entry => ({ webkitGetAsEntry: () => entry })),
  } as unknown as DataTransfer
}

describe('getFileExtension / isAllowedStandaloneFile', () => {
  it('knows the extensions, compound ones first, case-insensitive', () => {
    expect(getFileExtension('Site.ZIP')).toBe('zip')
    expect(getFileExtension('a.tar.gz')).toBe('tar.gz')
    // The short name of a .tar.gz, which the Engine unpacks the same way.
    expect(getFileExtension('Site.TGZ')).toBe('tar.gz')
    expect(getFileExtension('readme.txt')).toBeNull()
    expect(getFileExtension('')).toBeNull()
    expect(getFileExtension(undefined)).toBeNull()
  })

  it('knows .zip and .tar.gz (also .tgz) as the archives deployed as they are', () => {
    for (const name of ['a.zip', 'A.TAR.GZ', 'a.tgz']) {
      expect(isAllowedStandaloneFile({ name })).toBe(true)
    }
    for (const name of ['a.sql', 'a.sql.gz', 'a.sqlite', 'a.db', 'a.gz', 'a.rar']) {
      expect(isAllowedStandaloneFile({ name })).toBe(false)
    }
  })
})

function sized (name: string, size: number, relativePath?: string): File {
  const created = file(name, relativePath)
  Object.defineProperty(created, 'size', { value: size })
  return created
}

describe('selectionsFromFileList', () => {
  it('turns one archive into one selection', () => {
    const result = selectionsFromFileList([file('a.zip')])
    expect(result.errorKey).toBeNull()
    expect(result.selections.map(selection => [selection.kind, selection.label])).toEqual([['file', 'a.zip']])
    expect(flattenSelections(result.selections).map(item => item.name)).toEqual(['a.zip'])
  })

  it('takes files of any type, up to five picks, and refuses a sixth', () => {
    const result = selectionsFromFileList([file('index.html'), file('style.css'), file('app.js')])
    expect(result.errorKey).toBeNull()
    expect(result.selections.map(selection => [selection.kind, selection.label])).toEqual([
      ['file', 'index.html'],
      ['file', 'style.css'],
      ['file', 'app.js'],
    ])
    expect(MAX_FILE_SELECTIONS).toBe(5)
    expect(selectionsFromFileList([file('d.txt'), file('e.txt'), file('f.txt')], result.selections)).toMatchObject({
      selections: [],
      errorKey: DROP_ERROR_KEYS.maxSelections,
      errorParams: { count: 5 },
    })
    expect(selectionsFromFileList([file('d.txt'), file('e.txt')], result.selections).errorKey).toBeNull()
  })

  it('groups a folder pick by its folder: one selection with every file below it', () => {
    const result = selectionsFromFileList([
      file('index.php', 'site/index.php'),
      file('app.css', 'site/assets/app.css'),
    ])
    expect(result.errorKey).toBeNull()
    expect(result.selections).toHaveLength(1)
    expect(result.selections[0]).toMatchObject({ kind: 'directory', label: 'site' })
    expect(result.selections[0]!.files.map(item => item.webkitRelativePath)).toEqual(['site/index.php', 'site/assets/app.css'])
  })

  it('refuses a database dump: a deploy imports no database', () => {
    for (const name of ['dump.sql', 'dump.SQL.gz', 'data.sqlite', 'app.db']) {
      expect(selectionsFromFileList([file(name)])).toMatchObject({ selections: [], errorKey: DROP_ERROR_KEYS.databaseDump })
    }
    // Inside a folder it is a file of the project like any other.
    expect(selectionsFromFileList([file('seed.sql', 'site/db/seed.sql')]).errorKey).toBeNull()
  })

  it('refuses an archive the Engine cannot unpack picked on its own: packed into a zip it would be deployed still packed (PA-683)', () => {
    for (const name of ['site.tar', 'site.tar.bz2', 'site.tbz2', 'site.tar.xz', 'site.txz', 'site.tar.zst', 'site.rar', 'Site.7Z']) {
      expect(selectionsFromFileList([file(name)])).toMatchObject({
        selections: [],
        errorKey: DROP_ERROR_KEYS.unsupportedArchive,
        errorParams: { name },
      })
    }
    expect(selectionsFromFileList([file('readme.md'), file('old.rar')]).errorKey).toBe(DROP_ERROR_KEYS.unsupportedArchive)
    // Inside a folder it is a file of the project like any other.
    expect(selectionsFromFileList([file('old.tar', 'site/old.tar')]).errorKey).toBeNull()
  })

  it('takes an archive only on its own', () => {
    expect(selectionsFromFileList([file('a.zip'), file('b.zip')])).toMatchObject({ selections: [], errorKey: DROP_ERROR_KEYS.archiveAlone })
    expect(selectionsFromFileList([file('a.zip'), file('readme.md')])).toMatchObject({ selections: [], errorKey: DROP_ERROR_KEYS.archiveAlone })
    const archive = selectionsFromFileList([file('a.tar.gz')]).selections
    expect(selectionsFromFileList([file('readme.md')], archive).errorKey).toBe(DROP_ERROR_KEYS.archiveAlone)
    const loose = selectionsFromFileList([file('readme.md')]).selections
    expect(selectionsFromFileList([file('a.zip')], loose).errorKey).toBe(DROP_ERROR_KEYS.archiveAlone)
  })

  it('refuses two files that would share one path in the archive', () => {
    const first = selectionsFromFileList([file('index.html')]).selections
    expect(selectionsFromFileList([file('index.html')], first)).toMatchObject({
      selections: [],
      errorKey: DROP_ERROR_KEYS.duplicateName,
      errorParams: { name: 'index.html' },
    })
  })

  it('checks the upload against the panel limit: an archive by its size, packed files by the zip they become', () => {
    expect(selectionsFromFileList([sized('big.zip', 5_242_881)], [], 5_242_880)).toMatchObject({
      selections: [],
      errorKey: DROP_ERROR_KEYS.tooLarge,
      errorParams: { size: '5 MB' },
    })
    expect(selectionsFromFileList([sized('ok.zip', 5_242_880)], [], 5_242_880).errorKey).toBeNull()
    // Stored zip: 30 + 46 bytes of headers and the name twice per file, and the 22-byte end record.
    const exact = zipSize([{ path: 'a.txt', size: 1000 }])
    expect(exact).toBe(1000 + 30 + 46 + 2 * 5 + 22)
    expect(selectionsFromFileList([sized('a.txt', 1000)], [], exact).errorKey).toBeNull()
    expect(selectionsFromFileList([sized('a.txt', 1000)], [], exact - 1).errorKey).toBe(DROP_ERROR_KEYS.tooLarge)
    // The picks already chosen count too.
    const chosen = selectionsFromFileList([sized('a.txt', 600)]).selections
    expect(selectionsFromFileList([sized('b.txt', 600)], chosen, 1000).errorKey).toBe(DROP_ERROR_KEYS.tooLarge)
    // No limit given: the rule stays out of the way (the flow checks it too).
    expect(selectionsFromFileList([sized('big.zip', 5_242_881)]).errorKey).toBeNull()
  })

  it('refuses a 0-byte archive by its name and keeps an empty file among packed files (PA-975 #3)', () => {
    expect(selectionsFromFileList([sized('zero.zip', 0)])).toMatchObject({
      selections: [],
      errorKey: DROP_ERROR_KEYS.emptyArchive,
      errorParams: { name: 'zero.zip' },
    })
    expect(selectionsFromFileList([sized('zero.tar.gz', 0)]).errorKey).toBe(DROP_ERROR_KEYS.emptyArchive)
    // An empty file of a folder (a .gitkeep) is packed as it is.
    expect(selectionsFromFileList([sized('.gitkeep', 0, 'site/.gitkeep'), file('index.html', 'site/index.html')]).errorKey).toBeNull()
  })

  it('answers an empty list without an error (the zone reports file.empty)', () => {
    expect(selectionsFromFileList([])).toEqual({ selections: [], errorKey: null })
  })
})

describe('selectionsFromEntries', () => {
  it('reads a dropped folder: every file below it, with its path from the folder name', async () => {
    const tree = directoryEntry('site', [fileEntry('index.php'), directoryEntry('assets', [fileEntry('app.css')])])
    const result = await selectionsFromEntries([tree])
    expect(result.errorKey).toBeNull()
    expect(result.selections).toHaveLength(1)
    expect(result.selections[0]).toMatchObject({ kind: 'directory', label: 'site' })
    expect(result.selections[0]!.files.map(item => getUploadFilename(item))).toEqual(['site/index.php', 'site/assets/app.css'])
  })

  it('takes folders and files together, in the order of the drop', async () => {
    const result = await selectionsFromEntries([directoryEntry('api', [fileEntry('main.go')]), fileEntry('README.md')])
    expect(result.selections.map(selection => [selection.kind, selection.label])).toEqual([['directory', 'api'], ['file', 'README.md']])
  })

  it('refuses an empty folder, a database dump and too many entries (before reading any folder)', async () => {
    expect(await selectionsFromEntries([directoryEntry('empty', [])])).toMatchObject({ selections: [], errorKey: DROP_ERROR_KEYS.emptyFolder })
    expect(await selectionsFromEntries([fileEntry('dump.sql')])).toMatchObject({ selections: [], errorKey: DROP_ERROR_KEYS.databaseDump })
    const unread = { isFile: false, isDirectory: true, name: 'x', createReader: () => {
      throw new Error('must not be read')
    } } as unknown as FileSystemEntry
    const six = [unread, fileEntry('a'), fileEntry('b'), fileEntry('c'), fileEntry('d'), fileEntry('e')]
    expect(await selectionsFromEntries(six)).toEqual({ selections: [], errorKey: DROP_ERROR_KEYS.maxSelections, errorParams: { count: 5 } })
  })

  it('takes one archive', async () => {
    const result = await selectionsFromEntries([fileEntry('a.tar.gz')])
    expect(result.errorKey).toBeNull()
    expect(result.selections.map(selection => selection.label)).toEqual(['a.tar.gz'])
  })
})

describe('the upload of the deploy', () => {
  it('uploads one archive as it is', async () => {
    const archive = file('site.zip')
    expect(isSingleArchive(groupFiles([archive]))).toBe(true)
    expect(await deployUploadFile([archive])).toBe(archive)
  })

  it('uploads a .tgz as it is, not packed into a zip of one file the Engine finds no application in (PA-683)', async () => {
    const archive = file('qa658wp.tgz')
    expect(isSingleArchive(groupFiles([archive]))).toBe(true)
    const upload = await deployUploadFile([archive])
    expect(upload).toBe(archive)
    expect(upload.name).toBe('qa658wp.tgz')
    expect(getUploadContentType(getFileExtension(upload.name), { type: '' })).toBe('application/gzip')
  })

  it('packs folders and files into one zip named after the first pick', async () => {
    const files = [new File(['<?php'], 'index.php'), new File(['body{}'], 'app.css')]
    Object.defineProperty(files[0], 'webkitRelativePath', { value: 'site/index.php' })
    Object.defineProperty(files[1], 'webkitRelativePath', { value: 'site/assets/app.css' })
    const upload = await deployUploadFile([...files, new File(['# hi'], 'README.md')])
    expect(upload.name).toBe('site.zip')
    expect(upload.type).toBe('application/zip')
    expect(upload.size).toBe(zipSize([
      { path: 'site/index.php', size: 5 },
      { path: 'site/assets/app.css', size: 6 },
      { path: 'README.md', size: 4 },
    ]))
  })

  it('names the archive after a file without its extension, and falls back to project', () => {
    expect(packedArchiveName(groupFiles([file('index.html'), file('a.css')]))).toBe('index.zip')
    expect(packedArchiveName(groupFiles([file('x', 'my:app/x')]))).toBe('my-app.zip')
    expect(packedArchiveName([])).toBe('project.zip')
  })

  it('checks the picks together as the zone does', () => {
    expect(checkSelections(groupFiles([file('a.zip')]))).toBeNull()
    expect(checkSelections(groupFiles([file('a.zip'), file('b.txt')]))).toEqual({ errorKey: DROP_ERROR_KEYS.archiveAlone })
    expect(checkSelections(groupFiles([file('a', 's/a'), file('a', 's/a')]))).toEqual({ errorKey: DROP_ERROR_KEYS.duplicateName, errorParams: { name: 's/a' } })
    expect(archivePathOf(file('a', String.raw`/s\b/./a`))).toBe('s/b/a')
  })

  it('knows the database dumps', () => {
    expect(['a.sql', 'a.sql.gz', 'a.sqlite', 'a.db'].every(name => isDatabaseDump({ name }))).toBe(true)
    expect(isDatabaseDump({ name: 'a.zip' })).toBe(false)
  })
})

describe('selectionsFromDataTransfer', () => {
  it('uses the entries when the browser gives them, the plain file list otherwise', async () => {
    const withEntries = await selectionsFromDataTransfer(dataTransfer([fileEntry('a.zip')]))
    expect(withEntries.selections.map(selection => selection.label)).toEqual(['a.zip'])

    const plain = await selectionsFromDataTransfer(dataTransfer(null, [file('b.zip')]))
    expect(plain.selections.map(selection => selection.label)).toEqual(['b.zip'])
  })

  it('answers readFailed when reading throws', async () => {
    const broken = { items: [{ webkitGetAsEntry: () => {
      throw new Error('boom')
    } }], files: [], types: ['Files'] } as unknown as DataTransfer
    expect(await selectionsFromDataTransfer(broken)).toEqual({ selections: [], errorKey: DROP_ERROR_KEYS.readFailed })
  })
})

describe('helpers', () => {
  it('dataTransferHasFiles looks for the Files type', () => {
    expect(dataTransferHasFiles(dataTransfer([], [], ['Files']))).toBe(true)
    expect(dataTransferHasFiles(dataTransfer([], [], ['text/plain']))).toBe(false)
    expect(dataTransferHasFiles(null)).toBe(false)
  })
})

describe('getUploadContentType / getUploadFilename / normalizePayloadFiles (legacy upload helpers)', () => {
  it('keeps the browser type of the file when it has one', () => {
    expect(getUploadContentType('zip', { type: 'application/x-zip-compressed' })).toBe('application/x-zip-compressed')
  })

  it('falls back to the type of the extension, with octet-stream for the rest', () => {
    expect(getUploadContentType('zip', { type: '' })).toBe('application/zip')
    expect(getUploadContentType('tar.gz', { type: '' })).toBe('application/gzip')
    expect(getUploadContentType(null, { type: '' })).toBe('application/octet-stream')
  })

  it('names an upload by its folder path when it has one, else by its file name', () => {
    expect(getUploadFilename(file('index.html', 'site/index.html'))).toBe('site/index.html')
    expect(getUploadFilename(file('dump.sql'))).toBe('dump.sql')
  })

  it('takes the first payload list that has files: uploadItems, files, file, then nothing', () => {
    const a = file('a.zip')
    const b = file('b.zip')
    const c = file('c.zip')

    expect(normalizePayloadFiles({ uploadItems: [a], files: [b], file: c })).toEqual([a])
    expect(normalizePayloadFiles({ uploadItems: [], files: [b] })).toEqual([b])
    expect(normalizePayloadFiles({ file: c })).toEqual([c])
    expect(normalizePayloadFiles({ uploadItems: [] })).toEqual([])
    expect(normalizePayloadFiles(null)).toEqual([])
  })
})
