import { describe, expect, it } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { createJotterRouter, isPageRoute, replaceQueryWithout } from './index'

const Page = { template: '<div />' }

describe('Jotter router (#480)', () => {
  it('sends unknown paths to the workspace and keeps their query', async () => {
    const router = createJotterRouter(createMemoryHistory())
    await router.push('/settings/not-shipped-yet?unsubscribe=reply')
    expect(router.currentRoute.value.name).toBe('workspace')
    expect(router.currentRoute.value.query).toEqual({ unsubscribe: 'reply' })
  })

  it('marks only page routes as pages', async () => {
    const router = createJotterRouter(createMemoryHistory(), [{ path: '/settings/x', name: 'x', component: Page, meta: { page: true } }])
    await router.push('/')
    expect(isPageRoute(router.currentRoute.value)).toBe(false)
    await router.push('/settings/x')
    expect(isPageRoute(router.currentRoute.value)).toBe(true)
  })

  it('removes the given query keys, or all of them, without leaving the route', async () => {
    const router = createJotterRouter(createMemoryHistory())
    await router.push('/?workspace=1&note=2&keep=yes')
    await replaceQueryWithout(router, ['workspace', 'note'])
    expect(router.currentRoute.value.fullPath).toBe('/?keep=yes')
    await replaceQueryWithout(router, 'all')
    expect(router.currentRoute.value.fullPath).toBe('/')
  })
})
