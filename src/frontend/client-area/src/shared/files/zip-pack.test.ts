import { describe, expect, it } from 'vitest'
import { crc32, dosDateTime, packZip, zipSize, ZipTooLargeError } from './zip-pack'

interface ReadEntry {
  name: string
  crc: number
  size: number
  flags: number
  method: number
  mode: number
  contents: string
}

/** A reader of the stored zips `packZip` writes: the end record, the central directory, then each local header and its data. */
async function readZip (blob: Blob): Promise<ReadEntry[]> {
  const bytes = new Uint8Array(await blob.arrayBuffer())
  const view = new DataView(bytes.buffer)
  const end = bytes.length - 22
  expect(view.getUint32(end, true)).toBe(0x06_05_4B_50)
  const count = view.getUint16(end + 10, true)
  const centralSize = view.getUint32(end + 12, true)
  let at = view.getUint32(end + 16, true)
  expect(at + centralSize).toBe(end)

  const decoder = new TextDecoder()
  const entries: ReadEntry[] = []
  for (let index = 0; index < count; index++) {
    expect(view.getUint32(at, true)).toBe(0x02_01_4B_50)
    const nameLength = view.getUint16(at + 28, true)
    const offset = view.getUint32(at + 42, true)
    const name = decoder.decode(bytes.subarray(at + 46, at + 46 + nameLength))
    const size = view.getUint32(at + 24, true)

    expect(view.getUint32(offset, true)).toBe(0x04_03_4B_50)
    expect(view.getUint32(offset + 14, true)).toBe(view.getUint32(at + 16, true))
    const localName = view.getUint16(offset + 26, true)
    const dataStart = offset + 30 + localName + view.getUint16(offset + 28, true)
    entries.push({
      name,
      crc: view.getUint32(at + 16, true),
      size,
      flags: view.getUint16(at + 8, true),
      method: view.getUint16(at + 10, true),
      mode: view.getUint32(at + 38, true) >>> 16,
      contents: decoder.decode(bytes.subarray(dataStart, dataStart + size)),
    })
    at += 46 + nameLength
  }
  return entries
}

describe('crc32', () => {
  it('is the zip CRC-32, also when it continues over chunks', () => {
    const text = new TextEncoder().encode('123456789')
    expect(crc32(text)).toBe(0xCB_F4_39_26)
    expect(crc32(text.subarray(4), crc32(text.subarray(0, 4)))).toBe(0xCB_F4_39_26)
    expect(crc32(new Uint8Array())).toBe(0)
  })
})

describe('packZip', () => {
  it('stores every file at its path, with its CRC, as a regular file, UTF-8 names', async () => {
    const archive = await packZip([
      { path: 'site/index.php', file: new File(['<?php echo 1;'], 'index.php') },
      { path: 'site/zażółć.txt', file: new File(['ąę'], 'zażółć.txt') },
      { path: 'empty.txt', file: new File([], 'empty.txt') },
    ])
    expect(archive.type).toBe('application/zip')

    const entries = await readZip(archive)
    expect(entries.map(entry => [entry.name, entry.contents])).toEqual([
      ['site/index.php', '<?php echo 1;'],
      ['site/zażółć.txt', 'ąę'],
      ['empty.txt', ''],
    ])
    expect(entries[0]!.crc).toBe(crc32(new TextEncoder().encode('<?php echo 1;')))
    for (const entry of entries) {
      expect(entry.method).toBe(0)
      expect(entry.flags & 0x08_00).toBe(0x08_00)
      expect(entry.mode).toBe(0o10_0644)
    }
  })

  it('is exactly as large as zipSize says', async () => {
    const files = [
      { path: 'a/b.txt', file: new File(['hello'], 'b.txt') },
      { path: 'ł.txt', file: new File(['x'], 'ł.txt') },
    ]
    const archive = await packZip(files)
    expect(archive.size).toBe(zipSize(files.map(entry => ({ path: entry.path, size: entry.file.size }))))
  })

  it('an empty list is the end record alone', async () => {
    const archive = await packZip([])
    expect(archive.size).toBe(22)
    expect(await readZip(archive)).toEqual([])
  })

  it('refuses an archive that would need ZIP64, before reading anything', async () => {
    const huge = { size: 2 ** 32, slice: () => {
      throw new Error('must not be read')
    } } as unknown as Blob
    await expect(packZip([{ path: 'big.bin', file: huge }])).rejects.toBeInstanceOf(ZipTooLargeError)
  })
})

describe('dosDateTime', () => {
  it('packs the local time in two-second steps, 1980 at the earliest', () => {
    const moment = new Date(2026, 10, 29, 13, 45, 31).getTime()
    expect(dosDateTime(moment)).toEqual({
      time: (13 << 11) | (45 << 5) | 15,
      date: ((2026 - 1980) << 9) | (11 << 5) | 29,
    })
    expect(dosDateTime(new Date(1970, 0, 2).getTime()).date >> 9).toBe(0)
  })
})
