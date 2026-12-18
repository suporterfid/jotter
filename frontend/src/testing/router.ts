import type { App, Plugin } from 'vue'
import { createWebHistory, type RouteRecordRaw, type Router } from 'vue-router'
import { createJotterRouter } from '../router'

let lastRouter: Router | null = null
let extraPages: RouteRecordRaw[] = []

/**
 * Installed once in test-setup.ts: a fresh router per mounted app, on the
 * jsdom URL, so components that call useRoute/useRouter mount without each
 * spec wiring one (#480).
 */
export const testRouterPlugin: Plugin = {
  install(app: App) {
    lastRouter = createJotterRouter(createWebHistory(), extraPages)
    app.use(lastRouter)
  },
}

/** Add page routes to the routers of the following mounts in this test. */
export function withTestPageRoutes(pages: RouteRecordRaw[]): void {
  extraPages = pages
}

/** The router installed by the most recent mount. */
export function currentTestRouter(): Router {
  if (!lastRouter) throw new Error('No router installed yet')
  return lastRouter
}

export function resetTestRouter(): void {
  extraPages = []
  lastRouter = null
}

/**
 * vi.waitFor options for anything that waits on a lazily loaded page: the
 * default 1 s is too short on a loaded CI host (seen on `jt ci`, 2026-12-17).
 */
export const PAGE_LOAD_WAIT = { timeout: 5000 }
