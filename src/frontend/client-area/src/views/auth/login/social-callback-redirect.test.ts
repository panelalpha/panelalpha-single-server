import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import {
  resolveSocialCallbackDestination,
  resolveSocialCallbackFailure,
} from './social-callback-redirect'

describe('resolveSocialCallbackDestination', () => {
  it('routes password_change_required to my-account when admin is undefined', () => {
    expect(resolveSocialCallbackDestination({
      user: { email: 'a@b.c', password_change_required: true },
    })).toEqual({
      path: '/my-account',
      query: { change_password_required: 'true' },
    })
  })

  it('routes two_factor_auth_required to my-account when admin is undefined', () => {
    expect(resolveSocialCallbackDestination({
      user: { email: 'a@b.c', two_factor_auth_required: true },
    })).toEqual({
      path: '/my-account',
      query: { two_factor_auth_required: 'true' },
    })
  })

  // /projects in every edition, Multi included.
  it('defaults to /projects without redirect_to or query honor, in every edition', () => {
    for (const edition of ['single-server-community', 'single-server-pro', 'multi-server-business', 'multi']) {
      expect(resolveSocialCallbackDestination({
        app: { name: 'PanelAlpha', edition },
        user: { email: 'a@b.c' },
      })).toEqual({ path: '/projects' })
    }

    expect(resolveSocialCallbackDestination({
      user: { email: 'a@b.c' },
    })).toEqual({ path: '/projects' })
  })

  it('keeps forced my-account redirect ahead of /projects', () => {
    expect(resolveSocialCallbackDestination({
      app: { name: 'PanelAlpha', ...editionApp('single-server-pro') },
      user: { email: 'a@b.c', password_change_required: true },
    })).toEqual({
      path: '/my-account',
      query: { change_password_required: 'true' },
    })
  })

  it('skips forced flags when admin payload is present (parity with login-redirect)', () => {
    expect(resolveSocialCallbackDestination({
      admin: { id: 1 },
      user: { email: 'a@b.c', password_change_required: true },
    })).toEqual({ path: '/projects' })

    expect(resolveSocialCallbackDestination({
      admin: { id: 1 },
      user: { email: 'a@b.c', two_factor_auth_required: true },
    })).toEqual({ path: '/projects' })
  })
})

describe('resolveSocialCallbackFailure', () => {
  it('maps account_already_exists to login query', () => {
    expect(resolveSocialCallbackFailure({
      response: { data: { error_type: 'account_already_exists' } },
    })).toEqual({
      path: '/login',
      query: { account_already_exists: 'true' },
    })
  })

  it.each(['registration_closed', 'no_email', 'two_factor_enabled'])('maps %s to its login query flag', errorType => {
    expect(resolveSocialCallbackFailure({
      response: { data: { error_type: errorType } },
    })).toEqual({
      path: '/login',
      query: { [errorType]: 'true' },
    })
  })

  it('maps generic response errors to plain /login', () => {
    expect(resolveSocialCallbackFailure({
      response: { data: { error_type: 'other' }, status: 500 },
    })).toEqual({ path: '/login' })

    expect(resolveSocialCallbackFailure({
      response: { data: {}, status: 422 },
    })).toEqual({ path: '/login' })
  })

  it('is null-safe when response is missing', () => {
    expect(resolveSocialCallbackFailure(new Error('network'))).toEqual({ path: '/login' })
    expect(resolveSocialCallbackFailure({ response: null })).toEqual({ path: '/login' })
    expect(resolveSocialCallbackFailure({ response: undefined })).toEqual({ path: '/login' })
    expect(resolveSocialCallbackFailure(null)).toEqual({ path: '/login' })
    expect(resolveSocialCallbackFailure(undefined)).toEqual({ path: '/login' })
  })
})
