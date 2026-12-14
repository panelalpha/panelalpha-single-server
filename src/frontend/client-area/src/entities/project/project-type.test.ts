import { describe, expect, it } from 'vitest'
import { isWordpressProject } from './project-type'

describe('isWordpressProject', () => {
  it('treats a missing type as WordPress and only custom as not', () => {
    expect(isWordpressProject(undefined)).toBe(true)
    expect(isWordpressProject('wordpress')).toBe(true)
    expect(isWordpressProject('custom')).toBe(false)
  })
})
