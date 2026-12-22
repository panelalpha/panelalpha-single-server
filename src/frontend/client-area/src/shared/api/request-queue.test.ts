import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { createRequestQueue } from './request-queue'

/** Requests that answer when the test says so. */
function requests () {
  const started: number[] = []
  const answer = new Map<number, (fails?: boolean) => void>()
  const request = (id: number) => () => {
    started.push(id)
    return new Promise<number>((resolve, reject) => {
      answer.set(id, fails => fails ? reject(new Error('refused')) : resolve(id))
    })
  }
  return { started, answer, request }
}

describe('createRequestQueue', () => {
  it('runs no more than the limit at once and starts the next one when one ends', async () => {
    const { started, answer, request } = requests()
    const queue = createRequestQueue(2)
    const results = [1, 2, 3, 4].map(id => queue.add(request(id)))
    await flushPromises()
    expect(started).toEqual([1, 2])

    answer.get(2)?.()
    await flushPromises()
    expect(started).toEqual([1, 2, 3])

    answer.get(1)?.()
    answer.get(3)?.()
    await flushPromises()
    answer.get(4)?.()
    await expect(Promise.all(results)).resolves.toEqual([1, 2, 3, 4])
  })

  it('a refused request frees its place', async () => {
    const { started, answer, request } = requests()
    const queue = createRequestQueue(1)
    const refused = queue.add(request(1))
    const second = queue.add(request(2))
    await flushPromises()
    answer.get(1)?.(true)
    await expect(refused).rejects.toThrow('refused')
    await flushPromises()
    expect(started).toEqual([1, 2])
    answer.get(2)?.()
    await expect(second).resolves.toBe(2)
  })

  it('skips the requests nobody waits for any more', async () => {
    const { started, answer, request } = requests()
    const queue = createRequestQueue(1)
    const first = queue.add(request(1))
    let mounted = true
    const gone = [2, 3].map(id => queue.add(request(id), () => mounted))
    const last = queue.add(request(4))
    mounted = false
    await flushPromises()
    answer.get(1)?.()
    await first
    await expect(Promise.all(gone)).resolves.toEqual([undefined, undefined])
    await flushPromises()
    expect(started).toEqual([1, 4])
    answer.get(4)?.()
    await expect(last).resolves.toBe(4)
  })
})
