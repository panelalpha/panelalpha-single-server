import { api } from './client'

/** A file asked for as a Blob. `jsonText` is the body text when the server answered JSON instead of the file, else `null`. */
export interface BlobDownload {
  blob: Blob
  jsonText: string | null
  headers: unknown
}

/**
 * `GET url` as a Blob. Some download routes send a refusal as HTTP 200 JSON, so the body text is read out when the answer is JSON; the
 * caller decides whether that text is a refusal. A failed request throws as usual.
 */
export async function getBlobDownload (url: string, params: Record<string, unknown>): Promise<BlobDownload> {
  const { data, headers } = await api.get<Blob>(url, { params, responseType: 'blob' })
  const isJson = String((headers as Record<string, unknown> | undefined)?.['content-type'] ?? '').includes('application/json')
  const jsonText = isJson ? (data instanceof Blob ? await data.text() : String(data)) : null
  return { blob: data, jsonText, headers }
}
