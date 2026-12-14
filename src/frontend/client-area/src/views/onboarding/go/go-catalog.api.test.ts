import { afterEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { getGoApp, getGoApps, getGoCategories, getGoStatus, GO_APPS_PER_PAGE } from './go-catalog.api'

// The catalog's requests go to `/api/go/*` in every edition (paired with the Hub or with a licence key), never the Community-only
// `/api/community/go/*`.

afterEach(() => {
  vi.restoreAllMocks()
})

describe('PanelAlpha Go catalog requests', () => {
  it('getGoStatus reads GET /go', async () => {
    const spy = vi.spyOn(api, 'get').mockResolvedValue({ data: { connected: true, available: true } })

    await expect(getGoStatus()).resolves.toEqual({ connected: true, available: true })
    expect(spy).toHaveBeenCalledWith('/go')
  })

  it('getGoCategories reads GET /go/categories', async () => {
    const spy = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [{ name: 'Notes', apps: 2 }] } })

    await expect(getGoCategories()).resolves.toEqual([{ name: 'Notes', apps: 2 }])
    expect(spy).toHaveBeenCalledWith('/go/categories')
  })

  it('getGoApps reads GET /go/apps with the page, and the search, category and sort only when given', async () => {
    const page = { data: [], meta: { total: 0 } }
    const spy = vi.spyOn(api, 'get').mockResolvedValue({ data: page })

    await expect(getGoApps({})).resolves.toEqual(page)
    expect(spy).toHaveBeenLastCalledWith('/go/apps', { params: { page: 1, per_page: GO_APPS_PER_PAGE } })

    await getGoApps({ q: 'notes', category: 'Notes', sort: 'stars', page: 3 })
    expect(spy).toHaveBeenLastCalledWith('/go/apps', { params: { page: 3, per_page: GO_APPS_PER_PAGE, q: 'notes', category: 'Notes', sort: 'stars' } })
  })

  it('getGoApp reads GET /go/apps/{slug} with the slug encoded', async () => {
    const spy = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { slug: 'memos', name: 'Memos' } } })

    await expect(getGoApp('memos')).resolves.toEqual({ slug: 'memos', name: 'Memos' })
    expect(spy).toHaveBeenLastCalledWith('/go/apps/memos')

    await getGoApp('a/b c')
    expect(spy).toHaveBeenLastCalledWith('/go/apps/a%2Fb%20c')
  })
})
