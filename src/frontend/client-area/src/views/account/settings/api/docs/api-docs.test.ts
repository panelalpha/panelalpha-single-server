import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { scalarConfiguration, scalarCustomCss } from './api-docs-config'
import { apiDocsFailure, getUserApiDocs, hasOperations, type OpenApiDocument } from './api-docs.api'

vi.mock('@/shared/api/client', () => ({ api: { get: vi.fn() } }))

const DOCUMENT: OpenApiDocument = { openapi: '3.0.0', info: { title: 'PanelAlpha REST API', version: '2.4.0' }, paths: { '/projects': {} } }

describe('api-docs.api', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads the document of the user API', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: DOCUMENT })

    await expect(getUserApiDocs()).resolves.toEqual(DOCUMENT)
    expect(api.get).toHaveBeenCalledExactlyOnceWith('/user-api/openapi.json')
  })

  it('names a 404 "too old", a 503 "unreachable" and anything else "failed"', () => {
    expect(apiDocsFailure({ isAxiosError: true, response: { status: 404 } })).toBe('too-old')
    expect(apiDocsFailure({ isAxiosError: true, response: { status: 503 } })).toBe('unreachable')
    expect(apiDocsFailure({ isAxiosError: true, response: { status: 500 } })).toBe('failed')
    expect(apiDocsFailure({ isAxiosError: true })).toBe('failed')
    expect(apiDocsFailure(new Error('x'))).toBe('failed')
  })

  it('tells a document with operations from an empty one', () => {
    expect(hasOperations(DOCUMENT)).toBe(true)
    expect(hasOperations({ ...DOCUMENT, paths: {} })).toBe(false)
  })
})

describe('Scalar configuration', () => {
  it('hands Scalar the document in the modern layout, forces the panel\'s mode and turns off its toggle, telemetry, fonts and extras', () => {
    expect(scalarConfiguration(DOCUMENT, true)).toMatchObject({
      content: DOCUMENT,
      layout: 'modern',
      darkMode: true,
      forceDarkModeState: 'dark',
      hideDarkModeToggle: true,
      withDefaultFonts: false,
      telemetry: false,
      showDeveloperTools: 'never',
      showToolbar: 'never',
      mcp: { disabled: true },
      agent: { disabled: true },
    })
    expect(scalarConfiguration(DOCUMENT, false)).toMatchObject({ darkMode: false, forceDarkModeState: 'light' })
    expect(scalarConfiguration(DOCUMENT, false)).not.toHaveProperty('url')
  })

  it('takes the panel accent and starts the sticky sidebar under the navbar', () => {
    expect(scalarCustomCss()).toContain('--scalar-color-accent: var(--v-primary-base);')
    expect(scalarCustomCss()).toContain('--scalar-custom-header-height: var(--v-layout-top, 0px);')
  })
})
