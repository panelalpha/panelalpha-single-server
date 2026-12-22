export interface RequestQueue {
  /** Runs `request` when a place is free; `undefined` when `wanted` says no by then (its row is gone). */
  add: <T>(request: () => Promise<T>, wanted?: () => boolean) => Promise<T | undefined>
}

/** At most `limit` requests at once, the others in turn: a list whose rows each ask the server does not flood it. */
export function createRequestQueue (limit: number): RequestQueue {
  const waiting: (() => void)[] = []
  let running = 0

  /** A place goes straight to the next request, so none slips in between. */
  function release (): void {
    const next = waiting.shift()
    if (next) {
      next()
    } else {
      running--
    }
  }

  return {
    async add (request, wanted = () => true) {
      if (running < limit) {
        running++
      } else {
        await new Promise<void>(resolve => waiting.push(resolve))
      }
      try {
        return wanted() ? await request() : undefined
      } finally {
        release()
      }
    },
  }
}
