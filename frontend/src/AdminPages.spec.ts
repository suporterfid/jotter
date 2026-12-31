import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockConfirm } from './testing/confirm'
import { defineComponent, h, ref } from 'vue'
import { RouterView } from 'vue-router'
import { SESSION_KEY, createSessionContext } from './composables/session'
import type { AuthUser } from './services/types'
import { currentTestRouter, PAGE_LOAD_WAIT } from './testing/router'

const apiGet = vi.fn()
const apiPost = vi.fn()
const apiPut = vi.fn()
const apiDelete = vi.fn()
const adminResetPassword = vi.fn()

vi.mock('./services/api', () => ({
  api: {
    get: (...args: unknown[]) => apiGet(...args),
    post: (...args: unknown[]) => apiPost(...args),
    put: (...args: unknown[]) => apiPut(...args),
    delete: (...args: unknown[]) => apiDelete(...args),
  },
  getTenants: vi.fn().mockResolvedValue([
    { id: 1, slug: 'acme', name: 'Acme' },
    { id: 2, slug: 'other', name: 'Other Co' },
  ]),
  adminResetPassword: (...args: unknown[]) => adminResetPassword(...args),
}))

type Responses = Record<string, unknown>
function routeGets(responses: Responses) {
  apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url in responses ? responses[url] : [] } }))
}

const Root = defineComponent({ render: () => h(RouterView) })

async function mountAt(url: string, { admin = true } = {}) {
  window.history.replaceState({}, '', url)
  const user = ref<AuthUser | null>({ subject_id: 's-1', name: 'Admin', email: 'admin@acme.test', is_admin: admin, locale: 'en' })
  const refreshWorkspaces = vi.fn()
  const wrapper = mount(Root, {
    attachTo: document.body,
    global: { provide: { [SESSION_KEY as symbol]: createSessionContext(user, ref('local'), refreshWorkspaces) } },
  })
  const router = currentTestRouter()
  await router.isReady()
  await vi.waitFor(() => expect(router.currentRoute.value.matched.length).toBeGreaterThan(0), PAGE_LOAD_WAIT)
  await flushPromises()
  await flushPromises()
  return { wrapper, router, refreshWorkspaces }
}

describe('Administration pages (#482)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    routeGets({})
    apiPost.mockResolvedValue({ data: { data: {} } })
    apiPut.mockResolvedValue({ data: { data: {} } })
    apiDelete.mockResolvedValue({ data: {} })
    adminResetPassword.mockResolvedValue(undefined)
  })

  describe('page and navigation', () => {
    it('opens Workspaces for /admin and lists the sections, without Storage when no remote driver is on', async () => {
      routeGets({ '/admin/vault-stores/config': { enabled: false, drivers: [] } })
      const { wrapper, router } = await mountAt('/admin')

      expect(router.currentRoute.value.name).toBe('admin-workspaces')
      expect(wrapper.find('[data-testid="admin-workspaces"]').exists()).toBe(true)
      expect(wrapper.findAll('.page-section-link').map(link => link.text())).toEqual(['Workspaces', 'Members', 'Users', 'MCP tokens', 'Connected apps'])
    })

    it('shows Storage when a remote driver is enabled and keeps it on reload', async () => {
      routeGets({ '/admin/vault-stores/config': { enabled: true, drivers: ['local', 's3'] } })
      const { wrapper, router } = await mountAt('/admin/storage')

      expect(router.currentRoute.value.name).toBe('admin-storage')
      expect(wrapper.find('[data-testid="page-section-admin-storage"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="admin-storage-tab"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="vault-store-access-warning"]').text()).toContain('whole workspace')
    })

    it('leaves /admin/storage for Workspaces when storage is off', async () => {
      routeGets({ '/admin/vault-stores/config': { enabled: false, drivers: [] } })
      const { router } = await mountAt('/admin/storage')
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('admin-workspaces'), PAGE_LOAD_WAIT)
    })

    it('sends a person who is not an administrator back to the notes', async () => {
      const { wrapper, router } = await mountAt('/admin/users', { admin: false })

      expect(router.currentRoute.value.name).toBe('workspace')
      expect(wrapper.find('[data-testid="admin-panel"]').exists()).toBe(false)
      expect(apiGet).not.toHaveBeenCalledWith('/admin/users')
    })

    it('redirects the GitHub install return to Storage, keeping the query', async () => {
      routeGets({ '/admin/vault-stores/config': { enabled: true, drivers: ['local', 'github'] } })
      // Reading the router only: VaultStoresPanel consumes the query when it mounts.
      const router = currentTestRouterFor('/?storage=github&tenant=1&installation=55')
      const resolved = await router
      expect(resolved.name).toBe('admin-storage')
      expect(resolved.query).toEqual({ storage: 'github', tenant: '1', installation: '55' })
    })

    it('each section loads only its own data', async () => {
      routeGets({ '/admin/vault-stores/config': { enabled: false, drivers: [] } })
      await mountAt('/admin/connected-apps')

      const urls = apiGet.mock.calls.map(call => call[0])
      expect(urls).toContain('/admin/oauth-grants')
      expect(urls).not.toContain('/admin/machine-tokens')
      expect(urls).not.toContain('/workspaces')
    })
  })

  describe('workspaces', () => {
    it('auto-selects the only tenant and refreshes the switcher after creating a workspace', async () => {
      const getTenants = (await import('./services/api')).getTenants as ReturnType<typeof vi.fn>
      getTenants.mockResolvedValueOnce([{ id: 1, slug: 'acme', name: 'Acme' }])
      const { wrapper, refreshWorkspaces } = await mountAt('/admin/workspaces')

      await wrapper.find('[data-testid="admin-new-workspace-name"]').setValue('Test WS')
      await wrapper.find('[data-testid="admin-new-workspace-slug"]').setValue('test-ws')
      await wrapper.find('[data-testid="admin-new-workspace-vault-path"]').setValue('/vaults/test')
      await wrapper.find('[data-testid="admin-new-workspace-form"]').trigger('submit.prevent')
      await flushPromises()

      expect(apiPost).toHaveBeenCalledWith('/admin/workspaces', { tenant_id: 1, name: 'Test WS', slug: 'test-ws', vault_path: '/vaults/test' })
      expect(refreshWorkspaces).toHaveBeenCalledTimes(1)
    })

    it('blocks workspace creation without a selected tenant', async () => {
      const { wrapper } = await mountAt('/admin/workspaces')
      expect(wrapper.find('[data-testid="admin-new-workspace-tenant"]').findAll('option').map(o => o.text())).toEqual(['Select a tenant…', 'Acme', 'Other Co'])

      await wrapper.find('[data-testid="admin-new-workspace-name"]').setValue('Test WS')
      await wrapper.find('[data-testid="admin-new-workspace-form"]').trigger('submit.prevent')
      await flushPromises()

      expect(apiPost).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="admin-error"]').text()).toBe('Select a tenant.')
    })

    it('shows storage use and edits name, slug and quota (empty = default, 0 = unlimited)', async () => {
      routeGets({
        '/workspaces': [
          { id: 3, tenant_id: 1, slug: 'brain', name: 'Brain', storage: { used_bytes: 900 * 1024 * 1024, limit_bytes: 1024 * 1024 * 1024, percent: 87.9, quota_mb: null } },
        ],
      })
      const { wrapper, refreshWorkspaces } = await mountAt('/admin/workspaces')

      expect(wrapper.find('[data-testid="admin-ws-storage-3"]').text().replace(/\s+/g, ' ')).toContain('900.0 MB / 1.0 GB (88%)')

      await wrapper.find('[data-testid="admin-edit-workspace-btn"]').trigger('click')
      expect((wrapper.find('[data-testid="admin-edit-workspace-name"]').element as HTMLInputElement).value).toBe('Brain')
      await wrapper.find('[data-testid="admin-edit-workspace-slug"]').setValue('brain-2')
      await wrapper.find('[data-testid="admin-edit-workspace-quota"]').setValue('0')
      await wrapper.find('[data-testid="admin-edit-workspace-save"]').trigger('submit')
      await flushPromises()

      expect(apiPut).toHaveBeenCalledWith('/admin/workspaces/3', { name: 'Brain', slug: 'brain-2', storage_quota_mb: 0 })
      expect(wrapper.find('[data-testid="admin-edit-workspace-name"]').exists()).toBe(false)
      expect(refreshWorkspaces).toHaveBeenCalled()
    })

    it('keeps the edit form open with the server message when saving fails', async () => {
      routeGets({ '/workspaces': [{ id: 3, tenant_id: 1, slug: 'brain', name: 'Brain' }] })
      apiPut.mockRejectedValue({ response: { data: { message: 'The slug has already been taken.' } } })
      const { wrapper } = await mountAt('/admin/workspaces')

      await wrapper.find('[data-testid="admin-edit-workspace-btn"]').trigger('click')
      await wrapper.find('[data-testid="admin-edit-workspace-save"]').trigger('submit')
      await flushPromises()

      expect(wrapper.find('[data-testid="admin-error"]').text()).toContain('already been taken')
      expect(wrapper.find('[data-testid="admin-edit-workspace-name"]').exists()).toBe(true)
    })

    it('discards edits on Cancel', async () => {
      routeGets({ '/workspaces': [{ id: 3, tenant_id: 1, slug: 'brain', name: 'Brain' }] })
      const { wrapper } = await mountAt('/admin/workspaces')

      await wrapper.find('[data-testid="admin-edit-workspace-btn"]').trigger('click')
      await wrapper.find('[data-testid="admin-edit-workspace-name"]').setValue('Discarded')
      await wrapper.find('[data-testid="admin-edit-workspace-cancel"]').trigger('click')

      expect(wrapper.find('[data-testid="admin-edit-workspace-name"]').exists()).toBe(false)
      expect(apiPut).not.toHaveBeenCalled()
    })

    // Archive only wrote an audit row; Delete removes the workspace from Jotter
    // and never the files in its store (#564).
    it('deletes a workspace and its store after the slug is typed back', async () => {
      const plan = { workspace: 'brain', notes: 19, store: { id: 2, driver: 'github', name: 'brain-repo', deleted: true, reason: null }, refused: null }
      apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url === '/workspaces' ? [{ id: 3, tenant_id: 1, slug: 'brain', name: 'Brain' }] : url.endsWith('/deletion') ? plan : [] } }))
      const { wrapper, refreshWorkspaces } = await mountAt('/admin/workspaces')

      expect(wrapper.find('[data-testid^="admin-archive-workspace"]').exists()).toBe(false)
      await wrapper.find('[data-testid="admin-delete-workspace-3"]').trigger('click')
      await flushPromises()

      expect(apiGet).toHaveBeenCalledWith('/admin/workspaces/3/deletion', { params: { with_store: 1 } })
      expect(wrapper.find('[data-testid="admin-delete-workspace-summary"]').text()).toContain('19 note(s)')
      expect(wrapper.find('[data-testid="admin-delete-workspace-store"]').text()).toContain('The files there are not touched.')
      const submit = wrapper.find('[data-testid="admin-delete-workspace-submit"]')
      expect(submit.attributes('disabled')).toBeDefined()

      await wrapper.find('[data-testid="admin-delete-workspace-confirm"]').setValue('Brain')
      expect(submit.attributes('disabled')).toBeDefined()
      await wrapper.find('[data-testid="admin-delete-workspace-confirm"]').setValue('brain')
      expect(submit.attributes('disabled')).toBeUndefined()
      await submit.trigger('click')
      await flushPromises()

      expect(apiDelete).toHaveBeenCalledWith('/admin/workspaces/3', { data: { confirm_slug: 'brain', with_store: true } })
      expect(wrapper.find('[data-testid="admin-delete-workspace-dialog"]').exists()).toBe(false)
      expect(refreshWorkspaces).toHaveBeenCalled()
    })

    it('shows why a deletion is refused and does not offer the button', async () => {
      const plan = { workspace: 'notes', notes: 5, store: null, refused: 'This is the only workspace of its tenant; it is not deleted.' }
      apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url === '/workspaces' ? [{ id: 1, tenant_id: 1, slug: 'notes', name: 'Notes' }] : url.endsWith('/deletion') ? plan : [] } }))
      const { wrapper } = await mountAt('/admin/workspaces')

      await wrapper.find('[data-testid="admin-delete-workspace-1"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-testid="admin-delete-workspace-refused"]').text()).toContain('only workspace')
      expect(wrapper.find('[data-testid="admin-delete-workspace-confirm"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="admin-delete-workspace-submit"]').attributes('disabled')).toBeDefined()
      await wrapper.find('[data-testid="admin-delete-workspace-cancel"]').trigger('click')
      expect(wrapper.find('[data-testid="admin-delete-workspace-dialog"]').exists()).toBe(false)
      expect(apiDelete).not.toHaveBeenCalled()
    })
  })

  describe('users', () => {
    const bob = { id: 7, name: 'Bob', email: 'bob@example.com', is_active: true, signup_status: null }

    it('resets a password from a password field in the user row, never a prompt', async () => {
      routeGets({ '/admin/users': [bob] })
      const prompt = vi.spyOn(window, 'prompt')
      const { wrapper } = await mountAt('/admin/users')

      await wrapper.find('[data-testid="admin-reset-password-btn"]').trigger('click')
      const input = wrapper.find('[data-testid="admin-reset-password-input"]')
      expect(input.attributes('type')).toBe('password')
      expect(input.attributes('autocomplete')).toBe('new-password')
      expect(wrapper.find('label[for="admin-reset-password-7"]').text()).toContain('bob@example.com')

      await input.setValue('a-new-password')
      await wrapper.find('[data-testid="admin-reset-password-form-7"]').trigger('submit.prevent')
      await flushPromises()

      expect(prompt).not.toHaveBeenCalled()
      expect(adminResetPassword).toHaveBeenCalledWith(7, 'a-new-password')
      expect(wrapper.find('[data-testid="admin-reset-password-input"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="admin-notice"]').text()).toContain('bob@example.com')
    })

    it('does not reset a password when the inline form is cancelled', async () => {
      routeGets({ '/admin/users': [bob] })
      const { wrapper } = await mountAt('/admin/users')

      await wrapper.find('[data-testid="admin-reset-password-btn"]').trigger('click')
      await wrapper.find('[data-testid="admin-reset-password-input"]').setValue('typed')
      await wrapper.find('[data-testid="admin-reset-password-cancel"]').trigger('click')

      expect(adminResetPassword).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="admin-reset-password-input"]').exists()).toBe(false)
    })

    it('lists pending sign-up requests apart, with the count on the Users section, and approves one (#390)', async () => {
      type Row = { id: number; name: string; email: string; is_admin: boolean; is_active: boolean; signup_status: string | null; signup_requested_at?: string }
      let users: Row[] = [
        { id: 1, name: 'Admin', email: 'admin@acme.test', is_admin: true, is_active: true, signup_status: null },
        { id: 9, name: 'Maria', email: 'maria@example.com', is_admin: false, is_active: false, signup_status: 'pending', signup_requested_at: '2026-11-08T10:00:00Z' },
      ]
      apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url === '/admin/users' ? users : [] } }))
      apiPost.mockImplementation((url: string) => {
        if (url === '/admin/users/9/approve') users = users.map(u => (u.id === 9 ? { ...u, is_active: true, signup_status: 'approved' } : u))
        return Promise.resolve({ data: { data: {} } })
      })

      const { wrapper, router } = await mountAt('/admin/workspaces')
      expect(wrapper.find('[data-testid="page-section-badge-admin-users"]').text()).toBe('1')

      await router.push({ name: 'admin-users' })
      await vi.waitFor(() => expect(wrapper.find('[data-testid="admin-pending-9"]').exists()).toBe(true), PAGE_LOAD_WAIT)
      expect(wrapper.find('[data-testid="admin-pending-9"]').text()).toContain('maria@example.com')

      await wrapper.find('[data-testid="admin-approve-9"]').trigger('click')
      await flushPromises()
      expect(apiPost).toHaveBeenCalledWith('/admin/users/9/approve')
      expect(wrapper.find('[data-testid="admin-pending-signups"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="page-section-badge-admin-users"]').exists()).toBe(false)
    })

    it('deletes a user only after confirmation (#390 LGPD follow-up)', async () => {
      let users = [
        { id: 1, name: 'Admin', email: 'admin@acme.test', is_admin: true, is_active: true, signup_status: null },
        { id: 5, name: 'Joe', email: 'joe@acme.test', is_admin: false, is_active: true, signup_status: null },
      ]
      apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url === '/admin/users' ? users : [] } }))
      apiDelete.mockImplementation((url: string) => {
        if (url === '/admin/users/5') users = users.filter(u => u.id !== 5)
        return Promise.resolve({ data: {} })
      })
      const confirm = mockConfirm().mockReturnValueOnce(false).mockReturnValueOnce(true)
      const { wrapper } = await mountAt('/admin/users')

      await wrapper.find('[data-testid="admin-delete-user-5"]').trigger('click')
      expect(apiDelete).not.toHaveBeenCalled()

      await wrapper.find('[data-testid="admin-delete-user-5"]').trigger('click')
      await flushPromises()
      expect(confirm).toHaveBeenLastCalledWith(expect.stringContaining('joe@acme.test'), expect.objectContaining({ danger: true }))
      expect(apiDelete).toHaveBeenCalledWith('/admin/users/5')
      expect(wrapper.find('[data-testid="admin-delete-user-5"]').exists()).toBe(false)
    })

    it('renders users as a table with a column label on each cell for the small-screen cards', async () => {
      routeGets({ '/admin/users': [bob] })
      const { wrapper } = await mountAt('/admin/users')

      expect(wrapper.findAll('[data-testid="admin-users-table"] th').map(th => th.text())).toEqual(['Name', 'Status', 'Actions'])
      expect(wrapper.find('[data-testid="admin-user-7"] td').attributes('data-label')).toBe('Name')
    })
  })

  describe('MCP tokens', () => {
    it('issues a scoped token with workspaces, write paths and expiry, and asks before leaving it on screen', async () => {
      routeGets({
        '/workspaces': [
          { id: 10, tenant_id: 1, slug: 'brain', name: 'Brain' },
          { id: 11, tenant_id: 1, slug: 'brain-restrito', name: 'Restrito' },
          { id: 20, tenant_id: 2, slug: 'elsewhere', name: 'Elsewhere' },
        ],
        '/admin/machine-tokens': [
          { id: 7, name: 'Hermes VPS', tenant_slug: 'acme', user_email: 'joe@acme.test', scopes: ['mcp:read', 'mcp:write'], workspace_ids: [10], client_slug: 'hermes', created_at: null, expires_at: null, last_used_at: null, revoked_at: null },
        ],
        '/admin/users': [{ id: 3, name: 'Joe', email: 'joe@acme.test' }],
      })
      apiPost.mockResolvedValue({ data: { data: { token: 'jt_mkt_x', mcp_url: 'https://acme.test/api/mcp', tenant_slug: 'acme' } } })
      const { wrapper, router } = await mountAt('/admin/mcp-tokens')

      expect(wrapper.find('[data-testid="admin-mcp-token-scope-7"]').text().replace(/\s+/g, ' ')).toContain('mcp:read mcp:write · brain · hermes')

      await wrapper.find('[data-testid="admin-mcp-tenant"]').setValue(1)
      await wrapper.find('[data-testid="admin-mcp-user"]').setValue(3)
      await wrapper.find('[data-testid="admin-mcp-name"]').setValue('Hermes VPS')
      expect(wrapper.find('[data-testid="admin-mcp-ws-20"]').exists()).toBe(false)
      await wrapper.find('[data-testid="admin-mcp-ws-10"]').setValue(true)
      await wrapper.find('[data-testid="admin-mcp-scope-mcp:write"]').setValue(true)
      await flushPromises()
      expect((wrapper.find('[data-testid="admin-mcp-glob-0"]').element as HTMLInputElement).value).toBe('inbox/{client}/**')
      await wrapper.find('[data-testid="admin-mcp-client"]').setValue('hermes')
      await wrapper.find('[data-testid="admin-mcp-expires"]').setValue('180d')

      await wrapper.find('[data-testid="admin-mcp-form"]').trigger('submit.prevent')
      await flushPromises()

      expect(apiPost).toHaveBeenCalledWith('/admin/machine-tokens', {
        tenant_id: 1,
        user_id: 3,
        name: 'Hermes VPS',
        scopes: ['mcp:read', 'mcp:write'],
        workspace_ids: [10],
        write_paths: [
          { glob: 'inbox/{client}/**', ops: ['create', 'append', 'update'] },
          { glob: 'diario/**', ops: ['append'] },
        ],
        client_slug: 'hermes',
        expires: '180d',
      })
      expect(wrapper.find('[data-testid="admin-mcp-token-value"]').text()).toBe('jt_mkt_x')

      const confirm = mockConfirm().mockReturnValue(false)
      await router.push({ name: 'admin-users' })
      expect(confirm).toHaveBeenCalledWith(expect.stringContaining('token'), expect.anything())
      expect(router.currentRoute.value.name).toBe('admin-mcp-tokens')

      await wrapper.find('[data-testid="admin-mcp-issued-done"]').trigger('click')
      confirm.mockClear()
      await router.push({ name: 'admin-users' })
      expect(confirm).not.toHaveBeenCalled()
      expect(router.currentRoute.value.name).toBe('admin-users')
    })
  })

  describe('connected apps', () => {
    it('lists every OAuth connection and revokes one', async () => {
      const grants = [
        { id: 4, client_name: 'Claude', redirect_hosts: ['claude.ai'], user_email: 'joe@acme.test', workspaces: ['brain'], scopes: ['mcp:read', 'mcp:write'], client_slug: 'claude', expires_at: null, last_used_at: null },
        { id: 5, client_name: null, redirect_hosts: ['chatgpt.com'], user_email: null, workspaces: ['brain'], scopes: ['mcp:read'], client_slug: null, expires_at: null, last_used_at: null },
      ]
      apiGet.mockImplementation((url: string) => Promise.resolve({ data: { data: url === '/admin/oauth-grants' ? grants : [] } }))
      const confirm = mockConfirm().mockReturnValue(true)
      const { wrapper } = await mountAt('/admin/connected-apps')

      expect(wrapper.find('[data-testid="admin-app-4"]').text()).toContain('Claude')
      expect(wrapper.find('[data-testid="admin-app-4"]').text()).toContain('joe@acme.test')
      expect(wrapper.find('[data-testid="admin-app-detail-4"]').text().replace(/\s+/g, ' ')).toContain('claude.ai · brain · mcp:read mcp:write · claude')
      expect(wrapper.find('[data-testid="admin-app-5"]').text()).toContain('Unnamed app')
      expect(wrapper.find('[data-testid="admin-app-5"]').text()).toContain('unknown user')

      grants.splice(0, 1)
      await wrapper.find('[data-testid="admin-app-revoke-4"]').trigger('click')
      await flushPromises()

      expect(confirm).toHaveBeenCalledWith(expect.stringContaining('joe@acme.test'), expect.anything())
      expect(apiDelete).toHaveBeenCalledWith('/admin/oauth-grants/4')
      expect(wrapper.find('[data-testid="admin-app-4"]').exists()).toBe(false)
    })

    it('shows an empty state when nobody connected an app', async () => {
      const { wrapper } = await mountAt('/admin/connected-apps')
      expect(wrapper.find('[data-testid="admin-apps-empty"]').text()).toBe('No connected apps.')
    })
  })
})

/** Resolve a URL through the app's routes (redirects and guards included). */
async function currentTestRouterFor(url: string) {
  window.history.replaceState({}, '', '/')
  mount(Root)
  const router = currentTestRouter()
  await router.isReady()
  await router.push(url).catch(() => {})
  return router.currentRoute.value
}
