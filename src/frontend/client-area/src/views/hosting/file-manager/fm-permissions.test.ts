import { describe, expect, it } from 'vitest'
import { filenameFromUrl, isHttpUrl, isValidMode } from './fm-permissions'

describe('isValidMode', () => {
  it.each(['644', '0755', '600', '0000', ' 755 '])('accepts %j', mode => {
    expect(isValidMode(mode)).toBe(true)
  })

  it.each(['', '64', '07555', '888', '6a4', '-644', '64.4'])('refuses %j', mode => {
    expect(isValidMode(mode)).toBe(false)
  })
})

describe('isHttpUrl', () => {
  it('accepts http and https only', () => {
    expect(isHttpUrl('https://example.com/a.zip')).toBe(true)
    expect(isHttpUrl(['http', '://example.com'].join(''))).toBe(true)
    expect(isHttpUrl('ftp://example.com/a.zip')).toBe(false)
    expect(isHttpUrl('example.com/a.zip')).toBe(false)
    expect(isHttpUrl('')).toBe(false)
  })
})

describe('filenameFromUrl', () => {
  it('takes the last segment of the path', () => {
    expect(filenameFromUrl('https://example.com/files/plugin.zip?x=1#top')).toBe('plugin.zip')
    expect(filenameFromUrl('https://example.com/a%20b.txt')).toBe('a b.txt')
  })

  it('is empty without a segment or with a bad URL', () => {
    expect(filenameFromUrl('https://example.com/')).toBe('')
    expect(filenameFromUrl('nonsense')).toBe('')
  })
})
