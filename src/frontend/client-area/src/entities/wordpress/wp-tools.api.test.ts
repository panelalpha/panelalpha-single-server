import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { exportDatabase, getSiteLanguage, getWordPressDatabaseName, importDatabase, replacementCount, runSearchReplace, setSiteLanguage } from './wp-tools.api'

vi.mock('@/shared/api/client', () => ({ api: { get: vi.fn(), put: vi.fn(), post: vi.fn() } }))

describe('wp-tools.api', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    vi.mocked(api.put).mockReset()
    vi.mocked(api.post).mockReset()
  })

  it('reads the WPLANG option as a code of the language list', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { option: 'WPLANG', value: 'pl_PL' } } })

    await expect(getSiteLanguage(5)).resolves.toBe('pl_PL')
    expect(api.get).toHaveBeenCalledWith('/instances/5/wp/options/WPLANG')
  })

  it('reads an empty value as English', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { option: 'WPLANG', value: '' } } })

    await expect(getSiteLanguage(5)).resolves.toBe('en')
  })

  it('reads a missing option (a 422 of WP-CLI) as English', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 422 } })

    await expect(getSiteLanguage(5)).resolves.toBe('en')
  })

  it('throws any other failure of the read', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 403 } })

    await expect(getSiteLanguage(5)).rejects.toMatchObject({ response: { status: 403 } })
  })

  it('puts the locale; English goes as en_US', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: {} })

    await setSiteLanguage(5, 'pl_PL')
    expect(api.put).toHaveBeenLastCalledWith('/instances/5/wp/language', { language: 'pl_PL' })

    await setSiteLanguage(5, 'en')
    expect(api.put).toHaveBeenLastCalledWith('/instances/5/wp/language', { language: 'en_US' })
  })

  it('sends --dry-run in args for a dry run and no args for a real run', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { message: 'Success: 3 replacements to be made.' } } })

    await expect(runSearchReplace(5, { search: 'a', replacement: 'b', dryRun: true })).resolves.toEqual({
      count: 3,
      message: 'Success: 3 replacements to be made.',
    })
    expect(api.post).toHaveBeenLastCalledWith('/instances/5/wp/search-replace', { search: 'a', replacement: 'b', args: ['--dry-run'] })

    await runSearchReplace(5, { search: 'a', replacement: '', dryRun: false })
    expect(api.post).toHaveBeenLastCalledWith('/instances/5/wp/search-replace', { search: 'a', replacement: '', args: [] })
  })

  it('has a null count when the text names no number', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { message: 'Done' } } })

    await expect(runSearchReplace(5, { search: 'a', replacement: 'b', dryRun: false })).resolves.toEqual({ count: null, message: 'Done' })
    expect(replacementCount('')).toBeNull()
  })

  it('reads the count of the closing line of WP-CLI', () => {
    expect(replacementCount('Success: Made 12 replacements.')).toBe(12)
    expect(replacementCount('Success: Made 1 replacement.')).toBe(1)
    expect(replacementCount('Success: 0 replacements to be made.')).toBe(0)
  })
})

describe('wp-tools.api database tools', () => {
  it('posts the file to the export and the import tool', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: {} })

    await exportDatabase(5, 'shop.example/a.sql')
    expect(api.post).toHaveBeenLastCalledWith('/instances/5/wp/database/export', { file: 'shop.example/a.sql' })

    await importDatabase(5, 'shop.example/b.sql')
    expect(api.post).toHaveBeenLastCalledWith('/instances/5/wp/database/import', { file: 'shop.example/b.sql' })
  })

  it('reads the database of the import from the installation details', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { data: { database_name: 'wpuser_shop', database_host: 'localhost' } } })

    await expect(getWordPressDatabaseName(5)).resolves.toBe('wpuser_shop')
    expect(api.get).toHaveBeenCalledWith('/instances/5/installation-details')
  })

  it.each([
    ['no name', { database_name: null }],
    ['an empty name', { database_name: '' }],
    ['a name that is no string', { database_name: 7 }],
    ['no data', null],
  ])('answers null for %s', async (_case, data) => {
    vi.mocked(api.get).mockResolvedValue({ data: { data } })

    await expect(getWordPressDatabaseName(5)).resolves.toBeNull()
  })

  it('throws a failed read of the installation details', async () => {
    vi.mocked(api.get).mockRejectedValue({ isAxiosError: true, response: { status: 503 } })

    await expect(getWordPressDatabaseName(5)).rejects.toMatchObject({ response: { status: 503 } })
  })
})
