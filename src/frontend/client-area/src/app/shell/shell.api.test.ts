import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { postAdminAreaSignIn, putUserDarkMode } from './shell.api'

vi.mock('@/shared/api/client', () => ({
  api: { put: vi.fn(), post: vi.fn() },
}))

describe('shell.api', () => {
  beforeEach(() => {
    vi.mocked(api.put).mockReset()
  })

  it('putUserDarkMode sends PUT /user/dark-mode with dark_mode', async () => {
    vi.mocked(api.put).mockResolvedValueOnce({ data: {} })

    await putUserDarkMode(true)
    await putUserDarkMode(false)

    expect(api.put).toHaveBeenNthCalledWith(1, '/user/dark-mode', { dark_mode: true })
    expect(api.put).toHaveBeenNthCalledWith(2, '/user/dark-mode', { dark_mode: false })
  })

  it('postAdminAreaSignIn sends POST /admin-area/sign-in and answers the address', async () => {
    vi.mocked(api.post).mockResolvedValueOnce({ data: { data: { url: 'https://panel.example.com:8443', signed_in: true } } })

    await expect(postAdminAreaSignIn()).resolves.toEqual({ url: 'https://panel.example.com:8443', signedIn: true })

    expect(api.post).toHaveBeenCalledWith('/admin-area/sign-in')
  })
})
