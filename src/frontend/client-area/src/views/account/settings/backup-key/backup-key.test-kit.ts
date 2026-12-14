import { flushPromises } from '@vue/test-utils'

// Helpers of the Backup key tests: the dialogs are teleported to the body.

export function q<T extends HTMLElement = HTMLElement> (selector: string): T | null {
  return document.querySelector<T>(selector)
}

export function byTestId<T extends HTMLElement = HTMLElement> (id: string): T | null {
  return q<T>(`[data-testid="${id}"]`)
}

export async function click (id: string): Promise<void> {
  byTestId(id)!.click()
  await flushPromises()
}

/** Types into the first field of the given kind inside an element. */
export async function type (container: string, selector: string, value: string): Promise<void> {
  const field = q<HTMLInputElement | HTMLTextAreaElement>(`[data-testid="${container}"] ${selector}`)!
  field.value = value
  field.dispatchEvent(new Event('input', { bubbles: true }))
  await flushPromises()
}

/** A refusal as the API client hands it over. */
export function refusal (status: number, message: string, code?: string, errors?: Record<string, string[]>): unknown {
  return { response: { status, data: { message, ...(code ? { code } : {}), ...(errors ? { errors } : {}) } } }
}
