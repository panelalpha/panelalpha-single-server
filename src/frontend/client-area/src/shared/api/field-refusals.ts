import { rebrandResourceCopy } from '@/shared/api/resource-paths'

/** The field types `BasicModalField` passes `errorMessages` to. */
const MARKABLE_TYPES = new Set(['text', 'text-select', 'domain-input', 'generatePassword', 'password'])

interface RefusableField {
  type: string
  name?: string
  textName?: string
  inputs?: Array<{ name: string, error?: boolean }>
  hidden?: boolean
  errorMessages?: string[]
}

function fieldName (field: RefusableField): string {
  return (field.type === 'text-select' ? field.textName : field.name) ?? ''
}

/**
 * A 422 of a form dialog's submit, held under the fields it names: `fields` carries each visible field's messages, `rest`
 * the messages no visible field can show (they go to the toast). Null for any other failure, or a 422 without an `errors` bag.
 */
export function placeFieldRefusals<F extends RefusableField> (fields: F[], error: unknown): { fields: F[], rest: string[] } | null {
  const response = (error as { response?: { status?: number, data?: { errors?: unknown } | null } } | null | undefined)?.response
  const bag = response?.data?.errors
  if (response?.status !== 422 || !bag || typeof bag !== 'object' || Array.isArray(bag)) {
    return null
  }
  const placed = new Set<string>()
  const marked = fields.map(field => {
    if (field.type === 'multiText' && field.inputs && field.hidden !== true) {
      return markMultiText(field, bag as Record<string, unknown>, placed)
    }
    const name = fieldName(field)
    const messages = (bag as Record<string, unknown>)[name]
    if (!name || messages === undefined || field.hidden === true || !MARKABLE_TYPES.has(field.type)) {
      return field
    }
    placed.add(name)
    return { ...field, errorMessages: messagesOf(messages) }
  })
  const rest = Object.entries(bag as Record<string, unknown>)
    .filter(([name]) => !placed.has(name))
    .flatMap(([, messages]) => messagesOf(messages))
  return { fields: marked, rest: [...new Set(rest)] }
}

function messagesOf (messages: unknown): string[] {
  return (Array.isArray(messages) ? messages : [messages]).map(message => rebrandResourceCopy(String(message)))
}

/** A row of inputs (the cron schedule) holds the messages of every input it has under the row, and marks the inputs they name. */
function markMultiText<F extends RefusableField> (field: F, bag: Record<string, unknown>, placed: Set<string>): F {
  const inputs = field.inputs ?? []
  const refused = inputs.filter(input => bag[input.name] !== undefined).map(input => input.name)
  if (refused.length === 0) {
    return field
  }
  for (const name of refused) {
    placed.add(name)
  }
  return {
    ...field,
    inputs: inputs.map(input => ({ ...input, error: refused.includes(input.name) })),
    errorMessages: [...new Set(refused.flatMap(name => messagesOf(bag[name])))],
  }
}

/** The fields without the held message of the field `name` (the user changed its value); the same array when it holds none. */
export function withoutFieldRefusal<F extends RefusableField> (fields: F[], name: string): F[] {
  if (!fields.some(field => fieldName(field) === name && field.errorMessages?.length)) {
    return fields
  }
  return fields.map(field => (fieldName(field) === name ? { ...field, errorMessages: [] } : field))
}
