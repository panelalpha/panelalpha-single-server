import { api } from '@/shared/api/client'
import { isApiError } from '@/shared/api/error-message'

/** The OpenAPI 3 document of the REST API as the panel serves it: every operation of the Engine, the panel as the server. */
export interface OpenApiDocument {
  [key: string]: unknown
  openapi: string
  info: { title: string, version: string }
  paths: Record<string, unknown>
}

/** Why the document is not shown: `too-old` an Engine that cannot describe its API (404), `unreachable` no answer from it (503). */
export type ApiDocsFailure = 'too-old' | 'unreachable' | 'failed'

/** The reference of `<panel>/api`: the operations a user REST key can call (404 and 503 as below). */
export async function getUserApiDocs (): Promise<OpenApiDocument> {
  const { data } = await api.get<OpenApiDocument>('/user-api/openapi.json')
  return data
}

export function apiDocsFailure (error: unknown): ApiDocsFailure {
  const status = isApiError(error) ? error.response?.status : undefined
  if (status === 404) {
    return 'too-old'
  }
  return status === 503 ? 'unreachable' : 'failed'
}

/** A document without an operation: the Engine describes nothing. */
export function hasOperations (document: OpenApiDocument): boolean {
  return Object.keys(document.paths ?? {}).length > 0
}
