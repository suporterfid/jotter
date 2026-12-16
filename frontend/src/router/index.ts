import {
  createRouter,
  createWebHistory,
  type RouteLocationNormalizedLoaded,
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
 * views in App.vue). Pages are added by the modals-to-pages PRs (#481–#483):
 * each one lists its path here and in the server's prefix list
 * (`routes/web.php`: admin, settings, workspaces).
 */
export const pageRoutes: RouteRecordRaw[] = []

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
  return createRouter({ history, routes: buildRoutes(extraPages) })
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
