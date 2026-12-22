import axios from 'axios'
import { sanitizeInternalPath } from '@/shared/session/login-redirect'
import { currentPageUser, PAGE_USER_CHANGED, PAGE_USER_HEADER } from '@/shared/session/page-user'
import { clearLoggedInFlag } from '@/shared/session/session.gate'
import { socialCallbackPathPattern } from '@/shared/session/social-callback-path'
import { rewriteResourcePath } from './resource-paths'

export const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || '/api',
  withCredentials: true,
  withXSRFToken: true,
})

/** The API base URL without a trailing slash, for URLs the browser loads itself (screenshots). */
export function apiBaseUrl (): string {
  const base = api.defaults.baseURL
  return typeof base === 'string' && base.length > 0 ? base.replace(/\/$/, '') : '/api'
}

// The `instances` segment of every request path reads `projects`: the v1 backend serves the Client Area under `/projects/...` in
// every edition, Multi included.
api.interceptors.request.use(config => {
  if (config.url) {
    config.url = rewriteResourcePath(config.url)
  }
  const pageUser = currentPageUser()
  if (pageUser !== null) {
    config.headers.set(PAGE_USER_HEADER, String(pageUser))
  }
  return config
})

/**
 * Paths where a 401 goes to a bare `/login`, without `?redirect=`: /sso-login, /hub-login, and the OAuth
 * callback, where a ?redirect= back would replay a spent code.
 */
export function isBareLoginRedirectPath (pathname: string): boolean {
  return /^\/(?:sso-login|hub-login)\/?$/.test(pathname) || socialCallbackPathPattern.test(pathname)
}

// Several requests failing with 401 at once (a list, the bell, the modes) lead to one full-page redirect, not one per request.
// The page does not always unload after it ("Stay on page" of a `beforeunload` prompt, a page back
// from the bfcache), so the mark only covers one burst: it clears after a few seconds and on `pageshow`.
const REDIRECT_BURST_MS = 3000
let redirectingAfter401 = false

/** For tests: forget the redirect of an earlier 401. */
export function resetUnauthorizedRedirect (): void {
  redirectingAfter401 = false
}

/**
 * Whether the page is leaving for the sign-in page after a 401. A `beforeunload` guard ("a request is still running") must not
 * ask then: the session is over, so staying keeps a page that can do nothing (the wizard's prompt would keep a half-cleared
 * page and no redirect).
 */
export function isRedirectingAfterUnauthorized (): boolean {
  return redirectingAfter401
}

if (typeof window !== 'undefined') {
  window.addEventListener('pageshow', resetUnauthorizedRedirect)
}

function assignOnce (url: string): void {
  if (redirectingAfter401) {
    return
  }
  redirectingAfter401 = true
  setTimeout(resetUnauthorizedRedirect, REDIRECT_BURST_MS)
  window.location.assign(url)
}

api.interceptors.response.use(
  response => response,
  error => {
    if (error.response?.status === 401) {
      clearLoggedInFlag()

      void import('@/shared/session/session.store').then(({ useSessionStore }) => {
        try {
          useSessionStore().clearSession()
        } catch {
          // Pinia may not be active (e.g. early boot / unit tests).
        }
      })

      if (isBareLoginRedirectPath(window.location.pathname)) {
        assignOnce('/login')
      } else if (!window.location.pathname.startsWith('/login')) {
        const fullPath = `${window.location.pathname}${window.location.search}`
        const sanitized = sanitizeInternalPath(fullPath)
        const safePath = sanitized
          ? `${sanitized.path}${sanitized.query ? `?${new URLSearchParams(sanitized.query).toString()}` : ''}`
          : '/'
        assignOnce(`/login?redirect=${encodeURIComponent(safePath)}`)
      }
    }

    if (error.response?.status === 409 && error.response.data?.code === PAGE_USER_CHANGED) {
      // The path may name the previous user's project, so the page starts over at the root.
      assignOnce('/')
    }

    return Promise.reject(error)
  },
)
