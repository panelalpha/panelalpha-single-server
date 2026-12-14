import { describe, expect, it } from 'vitest'
import { placeFieldRefusals, withoutFieldRefusal } from './field-refusals'

const fields = [
  { type: 'text', name: 'user' },
  { type: 'generatePassword', name: 'password' },
  { type: 'text', name: 'quota', hidden: true },
  { type: 'checkbox', name: 'unlimited_quota' },
]

function refusal (errors: unknown, status = 422) {
  return { response: { status, data: { message: 'refused', errors } } }
}

describe('placeFieldRefusals', () => {
  it('puts each message under the visible field it names and returns the rest for the toast (PA-998 #2)', () => {
    const placed = placeFieldRefusals(fields, refusal({
      user: ['Username can only contain letters and numbers.'],
      quota: ['The quota field must be at least 0.'],
      unlimited_quota: ['The unlimited quota field must be true or false.'],
    }))

    expect(placed?.fields.map(field => (field as { errorMessages?: string[] }).errorMessages)).toEqual([
      ['Username can only contain letters and numbers.'],
      undefined,
      undefined,
      undefined,
    ])
    expect(placed?.rest).toEqual(['The quota field must be at least 0.', 'The unlimited quota field must be true or false.'])
  })

  it('puts the message of a text-select under it by its text part, as on the multi-domain FTP form (PA-1041 F2)', () => {
    const multiDomain = [
      { type: 'text-select', textName: 'user' },
      { type: 'generatePassword', name: 'password' },
    ]
    const placed = placeFieldRefusals(multiDomain, refusal({
      user: ['Username can only contain letters and numbers.'],
      domain: ['The selected domain is invalid.'],
    }))

    expect(placed?.fields.map(field => (field as { errorMessages?: string[] }).errorMessages)).toEqual([
      ['Username can only contain letters and numbers.'],
      undefined,
    ])
    expect(placed?.rest).toEqual(['The selected domain is invalid.'])
  })

  it('holds the messages of the inputs of a multiText field under that field and marks the refused inputs', () => {
    const schedule = [
      { type: 'multiText', inputs: [{ name: 'minute' }, { name: 'hour' }] },
      { type: 'text', name: 'command' },
    ]
    const placed = placeFieldRefusals(schedule, refusal({
      minute: ['Value 999 out of bounds (0-59)'],
      service: ['The service field is required.'],
    }))

    const field = placed?.fields[0] as { errorMessages?: string[], inputs: Array<{ name: string, error?: boolean }> }
    expect(field.errorMessages).toEqual(['Value 999 out of bounds (0-59)'])
    expect(field.inputs.map(input => input.error === true)).toEqual([true, false])
    expect(placed?.rest).toEqual(['The service field is required.'])
  })

  it('leaves a failure that is not a 422 with an errors map to the toast', () => {
    expect(placeFieldRefusals(fields, refusal({ user: ['x'] }, 500))).toBeNull()
    expect(placeFieldRefusals(fields, refusal([['x']]))).toBeNull()
    expect(placeFieldRefusals(fields, { response: { status: 422, data: { message: 'refused' } } })).toBeNull()
    expect(placeFieldRefusals(fields, new Error('network'))).toBeNull()
  })
})

describe('withoutFieldRefusal', () => {
  it('clears the held message of the changed field only, and keeps the array when there is none', () => {
    const marked = placeFieldRefusals(fields, refusal({ user: ['bad'], password: ['weak'] }))!.fields

    const cleared = withoutFieldRefusal(marked, 'user')

    expect(cleared.map(field => (field as { errorMessages?: string[] }).errorMessages)).toEqual([[], ['weak'], undefined, undefined])
    expect(withoutFieldRefusal(cleared, 'user')).toBe(cleared)
  })
})
