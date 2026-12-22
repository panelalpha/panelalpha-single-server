import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { AxiosError } from 'axios'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { getErrorCode, getErrorMessage, getErrorMessages, getLongCallErrorMessage, isApiError, isLongCallFailure, LONG_CALL_MESSAGE_KEY } from './error-message'

function responseError (data: unknown, status = 422) {
  return { response: { status, data } }
}

describe('getErrorMessages', () => {
  it('returns the generic message when there is no response', () => {
    expect(getErrorMessages(new Error('Network Error'))).toEqual([
      'Something went wrong. Please try again.',
    ])
    expect(getErrorMessages(undefined)).toEqual(['Something went wrong. Please try again.'])
  })

  it('lists the messages of the error bag without a field-name prefix (ID-48; legacy wrote `email: …`)', () => {
    const error = responseError({ errors: { email: ['Invalid email.', 'Taken.'], password: ['Too short.'] } })
    expect(getErrorMessages(error)).toEqual([
      'Invalid email.',
      'Taken.',
      'Too short.',
    ])
  })

  it('does not prefix numeric keys and keeps dots', () => {
    const error = responseError({ errors: [['First.'], ['Second.']] })
    expect(getErrorMessages(error)).toEqual(['First.', 'Second.'])
  })

  it('gives the generic message, not the request error text, when the body is a web server page (502, 414)', () => {
    const badGateway = Object.assign(new Error('Request failed with status code 502'), {
      response: { status: 502, data: '<html><body>502 Bad Gateway</body></html>' },
    })
    expect(getErrorMessages(badGateway)).toEqual(['Something went wrong. Please try again.'])

    const uriTooLong = new AxiosError('Request failed with status code 414', 'ERR_BAD_REQUEST')
    uriTooLong.response = { status: 414, data: '<html><head><title>414 Request-URI Too Large</title></head></html>' } as never
    expect(getErrorMessage(uriTooLong)).toBe('Something went wrong. Please try again.')
  })

  it('uses the message field when there is no error bag', () => {
    expect(getErrorMessages(responseError({ message: 'Too many attempts.' }, 429))).toEqual([
      'Too many attempts.',
    ])
  })

  it('uses the error field when there is no message', () => {
    expect(getErrorMessages(responseError({ error: 'Forbidden' }, 403))).toEqual(['Forbidden'])
  })

  it('gives the generic message for a body without a message', () => {
    expect(getErrorMessages(responseError({}))).toEqual(['Something went wrong. Please try again.'])
    expect(getErrorMessages(responseError(null, 500))).toEqual(['Something went wrong. Please try again.'])
  })
})

describe('getErrorMessage', () => {
  it('joins messages with a space', () => {
    const error = responseError({ errors: { email: ['A.'], name: ['B.'] } })
    expect(getErrorMessage(error)).toBe('A. B.')
  })

  it('shows a sentence two fields share once (PA-482 B-C: the import refusal under url and login_url)', () => {
    const refusal = 'Source WordPress URL must lead to a public address: this Engine\'s own addresses are refused.'
    const error = responseError({ message: `${refusal} (and 1 more error)`, errors: { url: [refusal], login_url: [refusal] } })
    expect(getErrorMessage(error)).toBe(refusal)
    expect(getErrorMessages(responseError({ errors: { a: ['A.'], b: ['B.', 'A.'] } }))).toEqual(['A.', 'B.'])
  })
})

describe('getErrorCode', () => {
  it('returns the error_code of the response body', () => {
    expect(getErrorCode(responseError({ error_code: 'git_working_tree_dirty', message: 'Dirty.' }))).toBe('git_working_tree_dirty')
  })

  it('returns undefined when there is no response (network error)', () => {
    expect(getErrorCode(new Error('Network Error'))).toBeUndefined()
    expect(getErrorCode(undefined)).toBeUndefined()
  })

  it('returns undefined when the body carries no error_code', () => {
    expect(getErrorCode(responseError({ message: 'Too many attempts.' }, 429))).toBeUndefined()
  })
})

describe('getErrorMessages rebrands the copy in every edition', () => {
  function home (active: boolean) {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome({ app: { ...editionApp(active ? 'single-server-pro' : 'multi-server-business'), single_server: { active } }, user: {} } as never)
  }

  it('rebrands instance copy to project copy (LITE/apis/Api.js:94-96)', () => {
    home(true)
    const error = responseError({ message: 'Instance limit reached for your instances.' })
    expect(getErrorMessages(error)).toEqual(['Project limit reached for your projects.'])
    expect(getErrorMessage(responseError({ errors: { name: ['The instance name is taken.'] } }))).toBe('The project name is taken.')
  })

  it('rebrands the copy on Multi too', () => {
    home(false)
    expect(getErrorMessages(responseError({ message: 'Instance limit reached.' }))).toEqual(['Project limit reached.'])
  })
})

describe('isApiError', () => {
  it('accepts an object flagged isAxiosError and a real AxiosError', () => {
    expect(isApiError({ isAxiosError: true, response: { status: 422 } })).toBe(true)
    expect(isApiError(new AxiosError('boom'))).toBe(true)
  })

  it('rejects everything else', () => {
    for (const value of [new Error('x'), null, undefined, 'error', 42, {}, { isAxiosError: 'true' }]) {
      expect(isApiError(value)).toBe(false)
    }
  })
})

describe('isLongCallFailure', () => {
  it('is true for a request with no answer, a 503 and a 504: the call may still run on the server', () => {
    expect(isLongCallFailure({ isAxiosError: true })).toBe(true)
    expect(isLongCallFailure({ isAxiosError: true, response: { status: 503 } })).toBe(true)
    expect(isLongCallFailure({ isAxiosError: true, response: { status: 504 } })).toBe(true)
  })

  it('is false for an answer that says what went wrong', () => {
    expect(isLongCallFailure({ isAxiosError: true, response: { status: 422, data: { message: 'Bad SQL' } } })).toBe(false)
    expect(isLongCallFailure({ isAxiosError: true, response: { status: 500 } })).toBe(false)
  })

  it('is false for an error that is not a request error', () => {
    expect(isLongCallFailure(new Error('boom'))).toBe(false)
    expect(isLongCallFailure({ response: { status: 504 } })).toBe(false)
    expect(isLongCallFailure(undefined)).toBe(false)
  })
})

describe('getLongCallErrorMessage', () => {
  const t = (key: string) => `[${key}]`

  it('says the call may still be running for a request error without a response', () => {
    const timeout = Object.assign(new Error('timeout of 60000ms exceeded'), { isAxiosError: true })
    expect(getLongCallErrorMessage(timeout, t)).toBe(`[${LONG_CALL_MESSAGE_KEY}]`)
  })

  it('reads an error that is not a request error as usual, because it never reached the server', () => {
    expect(getLongCallErrorMessage(new TypeError('x is undefined'), t)).toBe('Something went wrong. Please try again.')
    expect(getLongCallErrorMessage(undefined, t)).toBe('Something went wrong. Please try again.')
  })

  it('says the same for a 503 and a 504', () => {
    const apiError = (data: unknown, status: number) => ({ isAxiosError: true, ...responseError(data, status) })
    expect(getLongCallErrorMessage(apiError({ message: 'The server cannot be reached right now.' }, 503), t)).toBe(`[${LONG_CALL_MESSAGE_KEY}]`)
    expect(getLongCallErrorMessage(apiError('<html>Gateway Time-out</html>', 504), t)).toBe(`[${LONG_CALL_MESSAGE_KEY}]`)
  })

  it('shows the usual message for any other error', () => {
    expect(getLongCallErrorMessage(responseError({ message: 'The language is not valid.' }, 422), t)).toBe('The language is not valid.')
    expect(getLongCallErrorMessage(responseError({ message: 'Forbidden' }, 403), t)).toBe('Forbidden')
  })

  it('has its text in both parity fixtures', () => {
    const here = dirname(fileURLToPath(import.meta.url))
    for (const file of ['translation.en.json', 'lite/translation.en.json']) {
      const texts = JSON.parse(readFileSync(join(here, '../../../parity/fixtures', file), 'utf8'))
      expect(typeof texts.message.longCallMayStillRun).toBe('string')
    }
  })
})
