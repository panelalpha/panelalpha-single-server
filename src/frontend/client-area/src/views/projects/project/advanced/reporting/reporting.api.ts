import { api } from '@/shared/api/client'

// The report provider's tracking tag of an instance (legacy app `Instances.js:413-417`). The `instances` / `projects` segment
// is rewritten by the shared client, so the path stays as legacy writes it.

/** `PUT /instances/{id}/reporting/tag` with `{ report_provider_tag_disabled }`; the answer is not read (legacy keeps its own value). */
export async function updateReportProviderTag (instanceId: number | string, disabled: boolean): Promise<void> {
  await api.put(`/instances/${instanceId}/reporting/tag`, { report_provider_tag_disabled: disabled })
}
