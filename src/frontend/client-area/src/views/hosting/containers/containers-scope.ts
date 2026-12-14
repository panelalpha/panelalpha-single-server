import type { ContainerGroup } from './containers.api'

// Client-side scoping of the service-level containers response to a single project.

/** Keeps only the groups that belong to the given hosting (project) id; ids are compared as strings. */
export function scopeGroups (groups: ContainerGroup[] | null | undefined, hostingId: unknown): ContainerGroup[] {
  return (groups || []).filter(group => String(group?.account?.id) === String(hostingId))
}
