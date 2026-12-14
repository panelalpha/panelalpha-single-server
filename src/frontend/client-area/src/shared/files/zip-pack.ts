// A zip writer for the files deploy: a dropped folder, or several files, become one archive in the browser, because the Engine deploys
// one `.zip` or `.tar.gz` (`deploy-archive`). The entries are stored, not compressed: the archive streams the picked files as they are
// (a `Blob` of the headers and the files themselves), and its size is known before anything is read, so the upload limit is checked
// exactly. No ZIP64: an archive over 4 GiB or 65 535 entries is refused (`ZipTooLargeError`), far above any panel upload limit.

/** One file of the archive: its path inside the archive (`/` separated, no leading `/`) and its contents. */
export interface ZipEntry {
  path: string
  file: Blob & { lastModified?: number }
}

/** The archive would need ZIP64 (over 4 GiB, or more than 65 535 entries). */
export class ZipTooLargeError extends Error {
  constructor () {
    super('The archive is too large to pack.')
    this.name = 'ZipTooLargeError'
  }
}

const LOCAL_HEADER = 30
const CENTRAL_HEADER = 46
const END_RECORD = 22
const MAX_UINT32 = 0xFF_FF_FF_FF
/** The largest archive and the most entries a zip without ZIP64 holds. */
export const MAX_ZIP_BYTES = MAX_UINT32
export const MAX_ZIP_ENTRIES = 0xFF_FF
/** General purpose flag bit 11: the names are UTF-8. */
const UTF8_NAMES = 0x08_00
/** Made by Unix (3), spec 2.0, so the external attributes carry the mode. */
const MADE_BY_UNIX = (3 << 8) | 20
const VERSION_NEEDED = 20
/** A regular file, rw-r--r--, in the high half of the external attributes. */
const REGULAR_FILE_MODE = 0o10_0644 * 0x1_00_00
const READ_CHUNK = 4 * 1024 * 1024

const encoder = new TextEncoder()

let crcTable: Uint32Array | null = null

function table (): Uint32Array {
  if (crcTable) {
    return crcTable
  }
  crcTable = new Uint32Array(256)
  for (let n = 0; n < 256; n++) {
    let c = n
    for (let k = 0; k < 8; k++) {
      c = c & 1 ? 0xED_B8_83_20 ^ (c >>> 1) : c >>> 1
    }
    crcTable[n] = c >>> 0
  }
  return crcTable
}

/** CRC-32 (the zip polynomial) of `bytes`, continuing from `crc` (the value of the bytes before them). */
export function crc32 (bytes: Uint8Array, crc = 0): number {
  const lookup = table()
  let c = (crc ^ MAX_UINT32) >>> 0
  for (const byte of bytes) {
    c = lookup[(c ^ byte) & 0xFF]! ^ (c >>> 8)
  }
  return (c ^ MAX_UINT32) >>> 0
}

/** The CRC-32 of a file, read in chunks so a large one is never held whole. */
async function fileCrc32 (file: Blob): Promise<number> {
  let crc = 0
  for (let offset = 0; offset < file.size; offset += READ_CHUNK) {
    crc = crc32(new Uint8Array(await file.slice(offset, offset + READ_CHUNK).arrayBuffer()), crc)
  }
  return crc
}

/** The MS-DOS time and date of a timestamp (local time, two-second steps, 1980 at the earliest). */
export function dosDateTime (timestamp: number | undefined): { time: number, date: number } {
  const moment = new Date(timestamp === undefined || Number.isNaN(timestamp) ? Date.now() : timestamp)
  const year = Math.max(1980, moment.getFullYear())
  return {
    time: (moment.getHours() << 11) | (moment.getMinutes() << 5) | Math.floor(moment.getSeconds() / 2),
    date: ((year - 1980) << 9) | ((moment.getMonth() + 1) << 5) | moment.getDate(),
  }
}

/** The size of the stored archive of these entries, before anything is read. */
export function zipSize (entries: readonly { path: string, size: number }[]): number {
  let size = END_RECORD
  for (const entry of entries) {
    const name = encoder.encode(entry.path).length
    size += LOCAL_HEADER + name + entry.size + CENTRAL_HEADER + name
  }
  return size
}

interface PreparedEntry {
  name: Uint8Array
  file: Blob
  crc: number
  time: number
  date: number
  offset: number
}

function localHeader (entry: PreparedEntry): Uint8Array {
  const header = new Uint8Array(LOCAL_HEADER + entry.name.length)
  const view = new DataView(header.buffer)
  view.setUint32(0, 0x04_03_4B_50, true)
  view.setUint16(4, VERSION_NEEDED, true)
  view.setUint16(6, UTF8_NAMES, true)
  view.setUint16(8, 0, true)
  view.setUint16(10, entry.time, true)
  view.setUint16(12, entry.date, true)
  view.setUint32(14, entry.crc, true)
  view.setUint32(18, entry.file.size, true)
  view.setUint32(22, entry.file.size, true)
  view.setUint16(26, entry.name.length, true)
  view.setUint16(28, 0, true)
  header.set(entry.name, LOCAL_HEADER)
  return header
}

function centralHeader (entry: PreparedEntry): Uint8Array {
  const header = new Uint8Array(CENTRAL_HEADER + entry.name.length)
  const view = new DataView(header.buffer)
  view.setUint32(0, 0x02_01_4B_50, true)
  view.setUint16(4, MADE_BY_UNIX, true)
  view.setUint16(6, VERSION_NEEDED, true)
  view.setUint16(8, UTF8_NAMES, true)
  view.setUint16(10, 0, true)
  view.setUint16(12, entry.time, true)
  view.setUint16(14, entry.date, true)
  view.setUint32(16, entry.crc, true)
  view.setUint32(20, entry.file.size, true)
  view.setUint32(24, entry.file.size, true)
  view.setUint16(28, entry.name.length, true)
  // Extra field, comment, disk number and internal attributes: none.
  view.setUint32(38, REGULAR_FILE_MODE >>> 0, true)
  view.setUint32(42, entry.offset, true)
  header.set(entry.name, CENTRAL_HEADER)
  return header
}

function endRecord (count: number, centralSize: number, centralOffset: number): Uint8Array {
  const record = new Uint8Array(END_RECORD)
  const view = new DataView(record.buffer)
  view.setUint32(0, 0x06_05_4B_50, true)
  view.setUint16(8, count, true)
  view.setUint16(10, count, true)
  view.setUint32(12, centralSize, true)
  view.setUint32(16, centralOffset, true)
  return record
}

/**
 * The stored zip of `entries`, in their order. The files are read once, for their CRC-32; the archive itself is a `Blob` over the
 * headers and the files, so nothing is copied. Throws `ZipTooLargeError` when the archive would need ZIP64.
 */
export async function packZip (entries: readonly ZipEntry[]): Promise<Blob> {
  if (entries.length > MAX_ZIP_ENTRIES || zipSize(entries.map(entry => ({ path: entry.path, size: entry.file.size }))) > MAX_UINT32) {
    throw new ZipTooLargeError()
  }

  const parts: BlobPart[] = []
  const prepared: PreparedEntry[] = []
  let offset = 0
  for (const entry of entries) {
    const { time, date } = dosDateTime(entry.file.lastModified)
    const item: PreparedEntry = {
      name: encoder.encode(entry.path),
      file: entry.file,
      crc: await fileCrc32(entry.file),
      time,
      date,
      offset,
    }
    const header = localHeader(item)
    parts.push(header as BlobPart, entry.file)
    prepared.push(item)
    offset += header.length + entry.file.size
  }

  let centralSize = 0
  for (const item of prepared) {
    const header = centralHeader(item)
    parts.push(header as BlobPart)
    centralSize += header.length
  }
  parts.push(endRecord(prepared.length, centralSize, offset) as BlobPart)

  return new Blob(parts, { type: 'application/zip' })
}
