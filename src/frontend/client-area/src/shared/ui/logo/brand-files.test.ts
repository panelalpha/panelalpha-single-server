import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const brandDir = resolve(__dirname, '../assets/brand')

function readBrand (name: string) {
  return readFileSync(resolve(brandDir, name), 'utf8')
}

function pathData (svg: string) {
  return [...svg.matchAll(/<path [^>]*?\sd="([^"]+)"/g)].map(match => match[1])
}

describe('brand files', () => {
  it('keeps the black and white logos identical except for the wordmark fill', () => {
    const black = readBrand('panelalpha-logo-black.svg')
    const white = readBrand('panelalpha-logo-white.svg')
    expect(black).toContain('viewBox="0 0 213 48"')
    expect(white).toContain('viewBox="0 0 213 48"')
    expect(black).toContain('fill="#000000"')
    expect(black).not.toContain('fill="#ffffff"')
    expect(white).toContain('fill="#ffffff"')
    expect(white).not.toContain('fill="#000000"')
    expect(black.replaceAll('#000000', '#ffffff')).toBe(white)
  })

  it('builds the mark from the first two paths of the logo', () => {
    const logoPaths = pathData(readBrand('panelalpha-logo-black.svg'))
    const markPaths = pathData(readBrand('panelalpha-mark.svg'))
    expect(markPaths).toHaveLength(2)
    expect(markPaths).toEqual(logoPaths.slice(0, 2))
  })

  it('keeps the mark square', () => {
    expect(readBrand('panelalpha-mark.svg')).toContain('viewBox="-0.42 -1.02 50 50"')
  })
})
