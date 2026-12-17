import type { FmClipboard } from './file-manager.types'
import { fileTypeInfo } from './fm-file-type'
import { baseName } from './fm-path'

// The rows show the name of each item, with its icon and a button that removes it from the clipboard.

export interface FmClipboardRow {
  type: 'directories' | 'files'
  path: string
  name: string
  icon: string
}

/** The directory rows and the file rows, with the icons of the file kinds. */
export function clipboardRows (clipboard: FmClipboard | null): FmClipboardRow[] {
  if (clipboard === null) {
    return []
  }
  const directories = clipboard.directories.map((path): FmClipboardRow => ({
    type: 'directories',
    path,
    name: baseName(path),
    icon: fileTypeInfo({ type: 'dir' }).icon,
  }))
  const files = clipboard.files.map((path): FmClipboardRow => {
    const name = baseName(path)
    const extension = name.includes('.') ? (name.split('.').at(-1) ?? '') : ''
    return { type: 'files', path, name, icon: fileTypeInfo({ type: 'file', extension }).icon }
  })
  return [...directories, ...files]
}

/** The icon of the clipboard type and the key of its summary text ("Copied: N items"). */
export function clipboardTypeInfo (type: FmClipboard['type']): { icon: string, summary: string } {
  return type === 'copy'
    ? { icon: '$copy', summary: 'message.fileManager.clipboard.copied' }
    : { icon: '$cut', summary: 'message.fileManager.clipboard.cut' }
}

/** The header of the clipboard dialog: the type icon, the summary key and the number of items. Null when empty. */
export function clipboardSummary (clipboard: FmClipboard | null): { icon: string, key: string, count: number } | null {
  if (clipboard === null) {
    return null
  }
  const count = clipboardRows(clipboard).length
  if (count === 0) {
    return null
  }
  const info = clipboardTypeInfo(clipboard.type)
  return { icon: info.icon, key: info.summary, count }
}
