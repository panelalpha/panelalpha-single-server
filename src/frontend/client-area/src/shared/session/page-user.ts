// The user this page was loaded for. Every tab of a browser shares one session, so a sign-in in another tab changes the user under
// this page; the API client sends this id with each call and the backend refuses one made for another user.
let pageUserId: number | null = null

export const PAGE_USER_HEADER = 'X-Page-User'

/** The `code` of the 409 the backend answers when another user is signed in now. */
export const PAGE_USER_CHANGED = 'signed_in_user_changed'

/** Keeps the first user a page loads: a later `/home` of someone else does not make its forms theirs. */
export function claimPageUser (id: number | undefined): void {
  pageUserId ??= id ?? null
}

/** This page signs a user in, or out: the next loaded user is its own. */
export function forgetPageUser (): void {
  pageUserId = null
}

export function currentPageUser (): number | null {
  return pageUserId
}
