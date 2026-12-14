/** A project without `type` is WordPress, only `custom` is not. */
export function isWordpressProject (type: string | undefined): boolean {
  return (type || 'wordpress') !== 'custom'
}
