import type { UsageAccount, UsageService } from './hosting-account.types'
import type { SupportedMetrics, UsageData, UsageRow } from './plan-usage'
import type { RouteLocationRaw } from 'vue-router'
import type { ProjectResources } from '@/entities/project/instance-resource'
import { useTranslation } from 'i18next-vue'
import { computed, ref, watch } from 'vue'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { getErrorMessage } from '@/shared/api/error-message'
import { hostingPages } from '@/shared/session/home-access'
import { useSessionStore } from '@/shared/session/session.store'
import { sidebarItems } from './hosting-sidebar-items'
import { buildPlanUsage, isRowVisible } from './plan-usage'
import { getServerAccountUsage } from './plan-usage.api'

interface Options {
  /** Outside the My Server frame (My Plans): a Manage link opens the frame on this service. */
  openService?: boolean
}

/**
 * The plan usage of the selected hosting account of a service (`GET /server-accounts/{id}/usage`): the first account on start and
 * whenever the service changes, loaded again on every account change.
 */
export function usePlanUsage (service: () => UsageService, options: Options = {}) {
  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const session = useSessionStore()

  const selectedAccount = ref<UsageAccount | null>(null)
  const loading = ref(true)
  const usage = ref<UsageData>({})
  const supported = ref<SupportedMetrics>({})
  const resources = ref<ProjectResources | null>(null)
  /** Why the first load failed; a later failure keeps the last data. */
  const error = ref<string | null>(null)

  // A Manage link only to a page the frame menu lists for this service.
  const linkable = computed(() => sidebarItems(service(), { pages: hostingPages(session.home), emailRecordsDot: false }).map(item => item.to))
  const rows = computed<UsageRow[]>(() => buildPlanUsage(usage.value, supported.value, linkable.value).filter(row => isRowVisible(row, service())))

  // The frame selects the service of `history.state.instance.service_id` on its mount (`resolveRequestedService`).
  function manageTarget (url: string): RouteLocationRaw {
    return options.openService ? { path: url, state: { instance: { service_id: service().id } } } : url
  }

  // After a failed first load legacy never leaves the skeleton (its card throws on the empty usage); a later failure keeps the last data.
  async function reloadData (account: UsageAccount): Promise<void> {
    if (account.diagnostic_mode) {
      alerts.addAlert({ success: false, errorMessage: t('message.hostingAccountInDiagnosticMode') })
      return
    }
    loading.value = true
    error.value = null
    try {
      const response = await getServerAccountUsage(account.id)
      if (selectedAccount.value !== account) {
        return
      }
      usage.value = response.data
      supported.value = response.supported_metrics
      resources.value = response.resources ?? null
      loading.value = false
    } catch (error_) {
      if (selectedAccount.value !== account) {
        return
      }
      const message = getErrorMessage(error_)
      alerts.addAlert({ success: false, errorMessage: message })
      loading.value = Object.keys(usage.value).length === 0
      error.value = loading.value ? message : null
    }
  }

  watch(service, value => {
    selectedAccount.value = value.server_accounts[0] ?? null
  }, { immediate: true })

  watch(selectedAccount, account => {
    if (account) {
      void reloadData(account)
    }
  }, { immediate: true })

  return { selectedAccount, loading, error, usage, supported, resources, rows, manageTarget }
}
