import type { RouteRecordRaw } from 'vue-router'
import { withDeviceIcons } from '@/shared/ui/icons/lazy-devices'

/** Addresses people guess or keep from other panels for My Account (neither has a page of its own); they lead to it, in place. */
const ACCOUNT_ALIASES = ['/account', '/profile'] as const

export const accountRoutes: RouteRecordRaw[] = [
  {
    path: '/my-account',
    name: 'my-account',
    // The devices table draws the browser and system logos: their chunk loads with the view (`lazy-devices.ts`).
    component: () => withDeviceIcons(import('@/views/account/profile/MyAccountView.vue')),
    // At 375 px the Add Project button sits on the Language select; the account form has no use for it.
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, title: 'my-account' },
  },
  ...ACCOUNT_ALIASES.map((path): RouteRecordRaw => ({ path, redirect: '/my-account' })),
]
