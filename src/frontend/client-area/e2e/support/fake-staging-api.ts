import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { installationStatus, instancePageRaw, stagingCopy } from '../../parity/states/instance'
import { backupsHandlers, instanceBackupsHome } from '../../parity/states/instance-backups.parity'

// Fake of the API for the General page of a live project with a failed staging copy (`/projects/1/general`,
// `e2e/project-staging-failed.spec.ts`): copy 41 failed, Try again re-creates it as copy 42, Cancel deletes it. The frame and the shell come from
// the parity handlers (`backupsHandlers`, the single-server `/projects` routes). Each test gets its own fake. A request nobody answers is listed
// in `unhandled`; the fixture fails the test with it.

const FIXTURES = new URL('../../parity/fixtures/lite/', import.meta.url)

export interface FakeStagingBackend {
  /** Requests no handler answers. The fixture fails the test with these. */
  readonly unhandled: string[]
  /** The writes the page sent (`PUT`, `POST`, `DELETE`), in order, with their JSON bodies. */
  readonly writes: Array<{ key: string, body: unknown }>
  /** The status the `DELETE` of the failed copy answers; a test sets an error before it clicks. */
  deleteStatus: number
}

/** The failed copy 41 on the live page. */
const FAILED_COPY = stagingCopy({ async_status: installationStatus('failed') })

/** The answer of `retry-staging`: the copy created again, its clone running. */
export const RETRIED_COPY = stagingCopy({ id: 42, async_status: installationStatus('in_progress') })

function readFixture (name: string): any {
  return JSON.parse(readFileSync(new URL(name, FIXTURES), 'utf8'))
}

export async function installFakeStagingBackend (page: Page): Promise<FakeStagingBackend> {
  const translation = readFixture('translation.en.json')
  const unhandled: string[] = []
  const writes: Array<{ key: string, body: unknown }> = []
  const backend: FakeStagingBackend = { unhandled, writes, deleteStatus: 200 }
  const handlers = backupsHandlers({
    'GET /projects/1': { json: { data: instancePageRaw(1, { staging_apps: [FAILED_COPY] }) } },
    // The frame reads the live core version of a WordPress project on load.
    'GET /projects/1/wordpress/updates': { json: { data: { wp_version: '6.9', available_updates: [] } } },
    'GET /projects/1/staging/pre-check-disk-usage': { json: { data: { uploads_dir_usage: 0, wordpress_db_usage: 0 } } },
    'PUT /projects/1/retry-staging/41': { json: { data: RETRIED_COPY } },
  }) as Record<string, any>

  const json = (route: Route, status: number, body: unknown) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^.*?\/api(?=\/)/, '')
    const key = `${request.method()} ${path}`

    if (['PUT', 'POST', 'DELETE'].includes(request.method())) {
      writes.push({ key, body: request.postDataJSON() })
    }
    if (key === 'GET /home') {
      await json(route, 200, instanceBackupsHome)
      return
    }
    if (request.method() === 'GET' && /^\/[A-Za-z_-]+\/translation\.json$/.test(path)) {
      await json(route, 200, translation)
      return
    }
    if (key === 'GET /csrf-cookie') {
      await route.fulfill({ status: 204, body: '' })
      return
    }
    if (key === 'DELETE /projects/41') {
      await (backend.deleteStatus === 200
        ? json(route, 200, { success: true })
        : json(route, backend.deleteStatus, { message: 'The Engine did not answer.' }))
      return
    }
    const spec = handlers[key]
    if (spec === undefined || typeof spec !== 'object' || Array.isArray(spec)) {
      unhandled.push(key)
      await route.abort('failed')
      return
    }
    if (spec.json === undefined) {
      await route.fulfill({ status: spec.status ?? 200, body: spec.body ?? '' })
      return
    }
    await json(route, spec.status ?? 200, spec.json)
  })

  return backend
}
