import { api } from '@/shared/api/client'

/** Persists the dark-mode choice server-side. */
export async function putUserDarkMode (darkMode: boolean): Promise<void> {
  await api.put('/user/dark-mode', { dark_mode: darkMode })
}

/**
 * `POST /admin-area/sign-in`: the Admin Area's address for the panel's own user while no admin is signed in to the session, and
 * the admin signed in to it when the server finds the same person (after a Community panel's upgrade).
 */
export async function postAdminAreaSignIn (): Promise<{ url: string, signedIn: boolean }> {
  const { data } = await api.post<{ data: { url: string, signed_in: boolean } }>('/admin-area/sign-in')
  return { url: data.data.url, signedIn: data.data.signed_in }
}
