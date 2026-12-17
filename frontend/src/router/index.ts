import {
  createRouter,
  createWebHistory,
  type RouteLocationNormalized,
  type RouteLocationNormalizedLoaded,
  type RouteLocationRaw,
  type RouteRecordRaw,
  type Router,
  type RouterHistory,
} from 'vue-router'
import EmptyRoute from './EmptyRoute.vue'

declare module 'vue-router' {
  interface RouteMeta {
    /** A full page in the main area. The workspace view stays mounted, hidden. */
    page?: boolean
    /** Only shown to administrators; the API still authorizes every call. */
    admin?: boolean
    /** Only exists when the auth provider is `local`. */
    localAuth?: boolean
  }
}

/**
 * Route table. `/` is the workspace (editor, search, graph and the other
 * views in App.vue). Pages come from the modals-to-pages PRs (#481–#483):
 * each one lists its path here and in the server's prefix list
 * (`routes/web.php`: admin, settings, workspaces).
 */
export const pageRoutes: RouteRecordRaw[] = [
  {
    path: '/settings',
    component: () => import('../pages/settings/SettingsPage.vue'),
    meta: { page: true },
    children: [
      { path: '', redirect: { name: 'settings-notifications' } },
      { path: 'profile', name: 'settings-profile', meta: { localAuth: true }, component: () => import('../pages/settings/ProfileSettings.vue') },
      { path: 'security', name: 'settings-security', meta: { localAuth: true }, component: () => import('../pages/settings/SecuritySettings.vue') },
      { path: 'connected-apps', name: 'settings-connected-apps', component: () => import('../pages/settings/ConnectedAppsSettings.vue') },
      { path: 'notifications', name: 'settings-notifications', component: () => import('../pages/settings/NotificationSettings.vue') },
    ],
  },
  {
    path: '/admin',
    component: () => import('../pages/admin/AdminPage.vue'),
    meta: { page: true, admin: true },
    children: [
      { path: '', redirect: { name: 'admin-workspaces' } },
      { path: 'workspaces', name: 'admin-workspaces', component: () => import('../pages/admin/AdminWorkspaces.vue') },
      { path: 'members', name: 'admin-members', component: () => import('../pages/admin/AdminMembers.vue') },
      { path: 'users', name: 'admin-users', component: () => import('../pages/admin/AdminUsers.vue') },
      { path: 'mcp-tokens', name: 'admin-mcp-tokens', component: () => import('../pages/admin/AdminMcpTokens.vue') },
      { path: 'connected-apps', name: 'admin-connected-apps', component: () => import('../pages/admin/AdminConnectedApps.vue') },
      { path: 'storage', name: 'admin-storage', component: () => import('../pages/admin/AdminStorage.vue') },
    ],
  },
  {
    path: '/workspaces/:workspaceId(\\d+)/notes/:noteId(\\d+)/history',
    name: 'note-history',
    component: () => import('../pages/history/HistoryPage.vue'),
    meta: { page: true },
  },
  {
    path: '/workspaces/:workspaceId(\\d+)/import',
    name: 'workspace-import',
    component: () => import('../pages/import/ImportPage.vue'),
    meta: { page: true },
  },
]

/**
 * Links sent before the pages existed keep working (plan §5). They are
 * redirected here, on the client, so e-mails already delivered stay valid:
 * `/?notification-preferences=1[&unsubscribe=<type>]` → /settings/notifications;
 * `/?storage=github…` and `/?storage=github-app…` (GitHub install return,
 * GitHubConnectController) → /admin/storage, query kept for the panels.
 */
export function legacyLinkRedirect(to: RouteLocationNormalizedLoaded | RouteLocationNormalized): RouteLocationRaw | undefined {
  if (to.path !== '/') return undefined
  if (to.query['notification-preferences'] === '1') {
    const query = { ...to.query }
    delete query['notification-preferences']
    return { name: 'settings-notifications', query, hash: to.hash, replace: true }
  }
  if (to.query.storage === 'github' || to.query.storage === 'github-app') {
    return { name: 'admin-storage', query: to.query, hash: to.hash, replace: true }
  }
  return undefined
}

export function buildRoutes(extraPages: RouteRecordRaw[] = []): RouteRecordRaw[] {
  return [
    { path: '/', name: 'workspace', component: EmptyRoute },
    ...pageRoutes,
    ...extraPages,
    // Unknown client paths (including server prefixes whose page has not
    // shipped yet) fall back to the workspace, keeping the query.
    { path: '/:pathMatch(.*)*', redirect: to => ({ path: '/', query: to.query, hash: to.hash }) },
  ]
}

export function createJotterRouter(history: RouterHistory = createWebHistory(), extraPages: RouteRecordRaw[] = []): Router {
  const router = createRouter({ history, routes: buildRoutes(extraPages) })
  router.beforeEach(to => legacyLinkRedirect(to) ?? true)
  return router
}

export function isPageRoute(route: Pick<RouteLocationNormalizedLoaded, 'meta'>): boolean {
  return route.meta.page === true
}

/**
 * Remove query keys from the current URL without adding a history entry.
 * Unlike `history.replaceState(null, …)`, this keeps vue-router's own state.
 */
export async function replaceQueryWithout(router: Router, keys: string[] | 'all'): Promise<void> {
  const current = router.currentRoute.value
  const query = { ...current.query }
  if (keys === 'all') {
    for (const key of Object.keys(query)) delete query[key]
  } else {
    for (const key of keys) delete query[key]
  }
  await router.replace({ path: current.path, query, hash: current.hash })
}
