import { describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick } from 'vue'
import { onChangeDomainRequested, requestChangeDomain } from './change-domain-request'

describe('change-domain-request', () => {
  it('opens Change Domain of the named project only, once per request', async () => {
    const scope = effectScope()
    const mine = vi.fn()
    const other = vi.fn()
    scope.run(() => {
      onChangeDomainRequested(() => 1, mine)
      onChangeDomainRequested(() => 2, other)
    })

    requestChangeDomain(1)
    await nextTick()
    expect(mine).toHaveBeenCalledTimes(1)
    expect(other).not.toHaveBeenCalled()

    requestChangeDomain(1)
    await nextTick()
    expect(mine).toHaveBeenCalledTimes(2)
    scope.stop()

    requestChangeDomain(1)
    await nextTick()
    expect(mine).toHaveBeenCalledTimes(2)
  })
})
