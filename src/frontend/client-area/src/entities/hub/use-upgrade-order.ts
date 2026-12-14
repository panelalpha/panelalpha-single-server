import { useTranslation } from 'i18next-vue'
import { onScopeDispose, ref } from 'vue'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { getErrorMessages } from '@/shared/api/error-message'
import { isHttpUrl } from './hub-connection'
import { startUpgrade } from './hub.api'

/**
 * The Community panel's "Upgrade": asks PanelAlpha for an order link and leaves for it. The plan, the payment and the paid version's
 * install command are all on PanelAlpha, so there is no return page.
 */
export function useUpgradeOrder () {
  const { t } = useTranslation()
  const alerts = useAlertsStore()

  // Stays on once the link is followed: the page is leaving, a second click must not ask for another link.
  const opening = ref(false)

  // The browser's Back can bring the page back as it was left.
  function onPageShow (event: PageTransitionEvent): void {
    if (event.persisted) {
      opening.value = false
    }
  }
  window.addEventListener('pageshow', onPageShow)
  onScopeDispose(() => window.removeEventListener('pageshow', onPageShow))

  function fail (messages: string[]): void {
    for (const errorMessage of messages) {
      alerts.addAlert({ success: false, errorMessage })
    }
    opening.value = false
  }

  /** The panel checks the link is on PanelAlpha; the browser still follows only an http(s) address. */
  async function openOrder (): Promise<void> {
    if (opening.value) {
      return
    }
    opening.value = true
    try {
      const { url } = await startUpgrade()
      if (!isHttpUrl(url)) {
        fail([t('upgrade.unexpectedLink')])
        return
      }
      window.location.assign(url)
    } catch (error) {
      fail(getErrorMessages(error))
    }
  }

  return { opening, openOrder }
}
