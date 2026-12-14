import { useTranslation } from 'i18next-vue'
import { ref } from 'vue'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { type DatabaseTransferResult, downloadDatabase, importDatabaseFile, transferErrorMessage, transferFolderOf } from './wp-database-transfer'

// The database download and the SQL import with their alerts. One chain runs at a time (`busy`). The chain itself never throws, and a file it
// could not delete, or kept because the server may still use it, is named in an alert so that the user can remove it in the file manager.
export function useDatabaseTransfer () {
  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const busy = ref(false)

  function report (result: DatabaseTransferResult, successKey: string): boolean {
    if (result.failedStep === null) {
      alerts.addAlert({ success: true, successMessage: t(successKey) })
    } else {
      alerts.addAlert({ success: false, errorMessage: transferErrorMessage(result, key => t(key)) })
    }
    if (result.leftover !== null) {
      // A file kept on purpose (the tool may still write or read it) needs other words than a delete that failed.
      const key = result.leftoverInUse ? 'message.instance.databaseTransfer.leftoverInUse' : 'message.instance.databaseTransfer.leftover'
      alerts.addAlert({ success: false, errorMessage: t(key, { path: result.leftover }) })
    }
    return result.failedStep === null
  }

  async function run (start: () => Promise<DatabaseTransferResult>, successKey: string): Promise<boolean> {
    if (busy.value) {
      return false
    }
    busy.value = true
    try {
      return report(await start(), successKey)
    } finally {
      busy.value = false
    }
  }

  // `folder` is the domain's; the folder the project has now (after a domain change, the old one) is looked up first (`transferFolderOf`).

  /** Exports, downloads and deletes the dump in the project's domain folder. True when the file was saved. */
  function download (instanceId: number | string, folder: string): Promise<boolean> {
    return run(async () => downloadDatabase(instanceId, await transferFolderOf(instanceId, folder)), 'message.instance.databaseTransfer.downloaded')
  }

  /** Uploads, imports and deletes the SQL file in the project's domain folder. True when the import worked. */
  function importFile (instanceId: number | string, folder: string, file: Blob): Promise<boolean> {
    return run(async () => importDatabaseFile(instanceId, await transferFolderOf(instanceId, folder), file), 'message.instance.databaseTransfer.imported')
  }

  return { busy, download, importFile }
}
