import type { Translate } from '@/shared/i18n/translate'
import type { ActionModal as KitActionModal } from '@/shared/ui/modal/action-modal'
import type { ModalField } from '@/shared/ui/modal/basic-modal.types'
import { escapeHtml } from '@/shared/format/escape-html'
import { cancelButton, MODAL_WIDTH } from '@/shared/ui/modal/action-modal'

// The legacy mixin kept one mutable `modalOptions` bag that `BasicModal` read; here every builder returns
// the kit `BasicModal` props (`props`), the fields its default slot renders (`fields`) and the width the view sets on the card.
// The API calls and the alerts stay with the caller (`MassActionDeps`), so the builders and the runners are plain functions.

// `clear-cache`, `update`, `copy`, `copy-options`, `push-loading`, `push` and `push-staging` are single actions (`@/entities/project/instance-row-actions`);
// `push-staging` is the push to the staging copy (the same loading state as push to live, its own form). A single delete reuses `mass-delete` with one item;
// `cancel-staging` is the same staging delete dialog for the failed copy in the instance page's sub-instance bar.
// `install-woocommerce` is the General screen's WooCommerce install (`@/entities/project/instance-woocommerce`).
// `backup-restore` and `backup-delete` are the Backups screen's row actions (`@/views/projects/project/backups/backup-actions`).
// `git-disconnect`, `git-branch`, `git-token`, `git-pull-dirty`, `git-push-first` and `git-discard` are the Git page's dialogs (`@/views/projects/project/advanced/git/git-actions`).
// `theme-*` are the Themes page's dialogs (`@/views/projects/project/advanced/themes/theme-actions`).
export type ProjectModalType
  = 'mass-clear-cache' | 'mass-delete' | 'cancel-staging' | 'suspend' | 'clear-cache' | 'update' | 'copy' | 'copy-options' | 'push-loading' | 'push' | 'push-staging' | 'install-woocommerce'
    | 'plugin-activate' | 'plugin-deactivate' | 'plugin-update' | 'plugin-delete' | 'plugin-install' | 'plugin-mass-activate' | 'plugin-mass-deactivate' | 'plugin-mass-update' | 'plugin-mass-delete'
    | 'theme-install' | 'theme-activate' | 'theme-update' | 'theme-delete' | 'theme-mass-update' | 'theme-mass-delete'
    | 'backup-restore' | 'backup-delete' | 'backup-mass-delete' | 'backup-download' | 'git-disconnect' | 'git-branch' | 'git-token' | 'git-pull-dirty' | 'git-push-first'
    | 'git-discard' | 'git-deploy-key-delete' | 'git-deploy-key-rotate'
  // `wordpress-mcp-disable` is the WordPress MCP page's disable confirmation (`@/views/projects/project/advanced/wordpress-mcp/wordpress-mcp-modal`).
    | 'wordpress-mcp-disable'

export type ActionModal = KitActionModal<ProjectModalType>

export const SUSPEND_MODAL_WIDTH = '360px'

/** How many of the selected projects the bulk Delete dialog names; the rest are counted. */
const MASS_DELETE_NAMES_SHOWN = 10

type MassDeleteDialogItem = { id: number, hostingServerType?: string, type?: string, name?: string | null, domain?: string | null }

/**
 * The selected projects' names under the bulk Delete message: the selection survives search, sort and page changes, so
 * the count alone would not show which projects go.
 */
function massDeleteNames (items: ReadonlyArray<MassDeleteDialogItem>): string {
  const names = items
    .map(item => item.name || item.domain)
    .filter((name): name is string => typeof name === 'string' && name.trim() !== '')
  if (items.length < 2 || names.length === 0) {
    return ''
  }
  const shown = names.slice(0, MASS_DELETE_NAMES_SHOWN).map(name => escapeHtml(name)).join(', ')
  const rest = items.length - Math.min(names.length, MASS_DELETE_NAMES_SHOWN)
  return `<br>${shown}${rest > 0 ? ` (+${rest})` : ''}`
}

export function buildMassDeleteModal (
  items: ReadonlyArray<MassDeleteDialogItem>,
  t: Translate,
): ActionModal {
  const count = items.length
  const wpCloudCount = items.filter(item => item.hostingServerType === 'wp-cloud').length

  // The delete always removes the files and the databases (the Engine has no keep option), so both are required
  // acknowledgements of what is lost, whatever the project type.
  const fields: ModalField[] = [
    { label: t(count === 1 ? 'form.confirmDelete.instanceFiles_one' : 'form.confirmDelete.instanceFiles_other'), name: 'remove_data', type: 'checkbox', required: true },
    { label: t(count === 1 ? 'form.confirmDelete.instanceDatabase_one' : 'form.confirmDelete.instanceDatabase_other'), name: 'remove_database', type: 'checkbox', required: true },
    {
      message: `<b>${t('message.confirmAction')}</b>`,
      label: t('form.confirmDelete.instance', { count: 1 }),
      name: 'confirm',
      type: 'checkbox',
      required: true,
    },
  ]

  return {
    type: 'mass-delete',
    props: {
      title: t('heading.instance.delete.title', { count }),
      message: t('heading.instance.delete.message', { count }) + massDeleteNames(items),
      icon: '$alertwarning',
      color: 'error',
      ...(wpCloudCount > 0 ? { alert: t('heading.instance.delete.wpCloud.alert') } : {}),
      buttons: [{ id: 'submit', label: t('button.deleteInstance', { count }), color: 'error' }, cancelButton(t)],
      confirmRequired: true,
    },
    fields,
    width: MODAL_WIDTH,
    persistent: false,
  }
}

/**
 * The open bulk Delete dialog relabelled for the projects still selected (title, message, button, acknowledgements, the
 * WP Cloud alert). After a delete where some projects went and one was refused the dialog stays open for the rest, so it
 * must not keep saying "Delete 2 projects" while 1 is selected. The dialog is changed in place: the ticked boxes
 * and the refusal it shows stay.
 */
export function relabelMassDeleteModal (
  modal: KitActionModal,
  items: ReadonlyArray<MassDeleteDialogItem>,
  t: Translate,
): void {
  const next = buildMassDeleteModal(items, t)
  // `next` has the WP Cloud alert only while a WP Cloud project is still selected.
  const { alert: _alert, ...props } = modal.props
  modal.props = {
    ...props,
    ...next.props,
    // The buttons keep their state; only the text follows the count.
    buttons: modal.props.buttons.map((button, index) => ({ ...button, label: next.props.buttons[index]?.label ?? button.label })),
  }
  for (const [index, field] of modal.fields.entries()) {
    const nextField = next.fields[index]
    if (nextField && 'label' in nextField && 'label' in field) {
      field.label = nextField.label
    }
  }
}

/** The bulk Clear cache of the selection: the single dialog's title and button, the plural message and the `$restore` icon. */
export function buildMassClearCacheModal (count: number, t: Translate): ActionModal {
  return {
    type: 'mass-clear-cache',
    props: {
      title: t('heading.instance.clearCache.title'),
      message: t('heading.instance.clearCache.message', { count }),
      icon: '$restore',
      buttons: [{ id: 'submit', label: t('button.clearCache'), color: 'primary' }, cancelButton(t)],
      confirmRequired: false,
    },
    fields: [],
    width: MODAL_WIDTH,
    persistent: false,
  }
}

export interface MassActionDeps {
  clearInstanceCache: (id: number) => Promise<unknown>
  deleteInstance: (id: number, body: Record<string, unknown>) => Promise<unknown>
  /** Refresh `/home` (instance counts, services). Fire and forget. */
  refreshHome: () => Promise<unknown>
  addSuccessAlert: (message: string) => void
  addErrorAlert: (message: string) => void
  /** Keeps the refusal in the dialog too (legacy `submittingError`); not every screen has a dialog to put it in. */
  setDialogError?: (message: string) => void
  /** The projects a bulk delete finished with, so the screen drops them from the selection (the failed ones stay). */
  onDeleted?: (ids: number[]) => void
  getErrorMessage: (error: unknown) => string
  t: Translate
}

export type MassDeleteOutcome = 'deleted' | 'error'

/** A project of a bulk delete: its id, and the name the dialog shows when it cannot delete it. */
export interface MassDeleteItem {
  id: number
  name?: string | null
  title?: string | null
}

/** The project as the dialog names it: its title, else its name, else its id. */
function itemName (item: MassDeleteItem): string {
  return item.title || item.name || String(item.id)
}

/**
 * The DELETE body: deleting a project always removes its files and databases, so both acknowledgements go to the request
 * as `true` (the dialog submits only when every box is ticked).
 */
export function deleteBody (values: Record<string, unknown>): Record<string, unknown> {
  return { ...values, remove_data: true, remove_database: true, confirm: true }
}

/**
 * The panel refuses to delete a live project that still has a staging copy (`422 Cannot remove instance with
 * existing staging instance.`; the Client Area's rebrand reads `project`): the dialog then says what to do about it
 * instead of repeating the API's wording.
 */
export function stagingDeleteRefusal (reason: string): boolean {
  return /existing staging (?:instance|project)/i.test(reason)
}

/**
 * One DELETE per project, all in parallel with the dialog values as the body (`remove_data`, `remove_database`, `confirm`,
 * all `true`). Each answer counts on its own: a 404 is a project another attempt already deleted and counts as done, so the
 * second press of a dialog that was left open finishes the rest instead of failing on the one that went through. The finished
 * projects leave the selection (`onDeleted`) and a refusal keeps the dialog open naming the project and why (with
 * two selected, a WordPress one with a staging copy answers 422; a silent refusal would leave a dialog that never finishes).
 */
export async function runMassDelete (
  items: ReadonlyArray<MassDeleteItem>,
  values: Record<string, unknown>,
  deps: MassActionDeps,
): Promise<MassDeleteOutcome> {
  const body = deleteBody(values)
  const settled = await Promise.allSettled(items.map(item => deps.deleteInstance(item.id, body)))

  const deleted: number[] = []
  const refused: string[] = []

  for (const [index, result] of settled.entries()) {
    const item = items[index]!
    if (result.status === 'fulfilled' || (result.reason as { response?: { status?: number } }).response?.status === 404) {
      deleted.push(item.id)
      continue
    }
    const reason = deps.getErrorMessage(result.reason)
    const why = stagingDeleteRefusal(reason) ? deps.t('message.instance.delete.stagingFirst') : reason
    // A selection names the project it could not delete; a single project is the dialog's own.
    refused.push(items.length > 1 ? `${itemName(item)}: ${why}` : why)
  }

  if (deleted.length > 0) {
    void deps.refreshHome().catch(() => undefined)
    deps.onDeleted?.(deleted)
  }

  if (refused.length === 0) {
    deps.addSuccessAlert(deps.t('notification.instance.modal.delete.success', { count: deleted.length }))
    return 'deleted'
  }

  const message = refused.join('\n')
  deps.addErrorAlert(message)
  deps.setDialogError?.(message)
  return 'error'
}

/**
 * One PUT per project in parallel, then one success alert, or the error alert of the first refusal. The dialog closes
 * whatever the outcome, so the caller closes it after this resolves.
 */
export async function runMassClearCache (items: ReadonlyArray<{ id: number }>, deps: MassActionDeps): Promise<'success' | 'error'> {
  try {
    await Promise.all(items.map(item => deps.clearInstanceCache(item.id)))
  } catch (error) {
    deps.addErrorAlert(deps.getErrorMessage(error))
    return 'error'
  }
  deps.addSuccessAlert(deps.t('notification.instance.modal.clearCache.success'))
  return 'success'
}
