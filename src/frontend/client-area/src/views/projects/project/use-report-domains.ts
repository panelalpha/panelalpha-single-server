import { computed, ref } from 'vue'
import { getReportingDomains } from '@/entities/project/instance-reporting.api'

/** One option of the domain select: the name is both its label and its value. */
export interface ReportDomainOption {
  text: string
  value: string
}

/**
 * The domain the Statistics page and the General page's analytics report on. A project can serve several domains
 * (addon domains, subdomains, aliases), and each has its own statistics. The list comes from the backend with the
 * project's own domain first; the select shows only when there is more than one.
 *
 * `requestDomain` is what the reports send as `?domain=`: null for the project's own domain, so its requests stay as
 * they were. A list that cannot be read is no list: the select stays hidden and the reports are the project's own.
 */
export function useReportDomains (projectId: () => number) {
  const domains = ref<string[]>([])
  const selected = ref<string | null>(null)

  const options = computed<ReportDomainOption[]>(() => domains.value.map(domain => ({ text: domain, value: domain })))
  const showSelect = computed(() => domains.value.length > 1)
  const requestDomain = computed(() => (selected.value !== null && selected.value !== domains.value[0] ? selected.value : null))

  async function loadDomains (): Promise<void> {
    try {
      domains.value = await getReportingDomains(projectId())
    } catch {
      domains.value = []
    }
    selected.value = domains.value[0] ?? null
  }

  /** Takes a pick of the select; false when it changes nothing (the select emits twice, or the name is not listed). */
  function pickDomain (picked: unknown): boolean {
    if (typeof picked !== 'string' || picked === selected.value || !domains.value.includes(picked)) {
      return false
    }
    selected.value = picked
    return true
  }

  return { domains, selected, options, showSelect, requestDomain, loadDomains, pickDomain }
}
