import 'vue-router'

declare module 'vue-router' {
  interface RouteMeta {
    /** Read by `document-title.ts`; routes without a legacy page title leave it unset. */
    title?: string
    /** Read by `auth-guard.ts`: the route (or a parent) needs a signed-in user. */
    requiresAuth?: boolean
    /** Read by `App.vue`: show the navbar around the route. */
    displayNavbar?: boolean
    /** Read by `App.vue`: no mobile Add Project button on this page (a form whose fields it would cover). */
    hideFloatingButton?: boolean
    /** Read by `setup-guard.ts`: the page needs this capability of `/home` (`OfferedPage`), and leads to / without it. */
    capability?: 'setup_wizard' | 'settings' | 'tasks_page' | 'services_page' | 'connect_ai' | 'connect_ai_oauth' | 'upgrade'
    /** Read by `ai-console-guard.ts`: an AI Console page, led to / where `/home` does not turn the console on. */
    aiConsole?: boolean
    /** An area only some panels have: where `/home` does not offer it, My Projects on a paid panel and the not-found page elsewhere (`offered-area-guard.ts`). */
    offeredArea?: 'reseller-area' | 'admin-area' | 'api-access-rest'
    /** Read by `theme-sync.ts`: the route is always light, whatever the stored dark mode says (the wizard). */
    forceLightTheme?: boolean
    /** Read by `App.vue` and `auth-guard.ts`: page rendered without the app frame. */
    standalone?: boolean
    /** Read by `document-title.ts`: instance page, title uses the instance name. */
    instancePage?: boolean
    /** Read by `AdvancedView.vue`: which advanced hosting section the route shows. */
    advancedHostingSection?: 'domains' | 'ftp' | 'file-manager' | 'cron' | 'databases' | 'sftp' | 'containers'
  }
}
