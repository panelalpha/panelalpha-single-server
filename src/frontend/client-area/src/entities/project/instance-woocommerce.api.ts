import { api } from '@/shared/api/client'

// The WooCommerce calls of the General screen (Installation card): `PUT .../wordpress/plugins/woocommerce/update` (update, no body) and
// `POST .../wordpress/plugins/new/woocommerce/install` (install with `{activate: true}`).
// Paths start at `/instances/` so the client rewrites them to `/projects` (every edition).

/** `PUT /instances/{id}/wordpress/plugins/woocommerce/update`. */
export async function updateWoocommerce (id: number): Promise<void> {
  await api.put(`/instances/${id}/wordpress/plugins/woocommerce/update`)
}

/**
 * `POST /instances/{id}/wordpress/plugins/new/woocommerce/install`. The panel queues the install
 * in a job and answers `202 {"success":true}` with no plugin list; the finished job notifies the page, which reads the project again.
 * `activate` turns WooCommerce on after the install (WooCommerce then creates its shop pages), so the one click gives a working shop;
 * the old panel sent no body and left it inactive.
 */
export async function installWoocommerce (id: number): Promise<void> {
  await api.post(`/instances/${id}/wordpress/plugins/new/woocommerce/install`, { activate: true })
}
