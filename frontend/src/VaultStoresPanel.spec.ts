import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import { mockConfirm } from './testing/confirm'
import VaultStoresPanel from './components/VaultStoresPanel.vue'

const apiGet = vi.fn()
const apiPost = vi.fn().mockResolvedValue({ data: { data: {} } })

vi.mock('./services/api', () => ({
  api: {
    get: (...args: unknown[]) => apiGet(...args),
    post: (...args: unknown[]) => apiPost(...args),
    put: vi.fn().mockResolvedValue({ data: { data: {} } }),
    delete: vi.fn().mockResolvedValue({ data: {} }),
  },
  getTenants: vi.fn().mockResolvedValue([{ id: 1, slug: 'acme', name: 'Acme' }]),
  adminResetPassword: vi.fn(),
}))

function routeGets(storage: { enabled: boolean; drivers: string[] }) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/admin/vault-stores/config') return Promise.resolve({ data: { data: storage } })
    if (url === '/admin/tenants/1/vault-stores') {
      return Promise.resolve({ data: { data: [{ id: 7, name: 'R2', driver: 's3', status: 'ok', last_error: null, workspaces: 0 }] } })
    }
    return Promise.resolve({ data: { data: [] } })
  })
}

describe('Vault stores (Storage tab)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    apiPost.mockResolvedValue({ data: { data: {} } })
  })

  it('keeps the Add and Move forms collapsed until asked for (#482)', async () => {
    routeGets({ enabled: true, drivers: ['local', 's3'] })
    const wrapper = mount(VaultStoresPanel, {
      attachTo: document.body,
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 's3'] },
    })
    await wrapper.find('[data-testid="vault-store-tenant"]').setValue(1)
    await flushPromises()

    expect(wrapper.find('[data-testid="vault-store-7"]').text()).toContain('R2')
    expect(wrapper.find('[data-testid="vault-store-form"]').isVisible()).toBe(false)
    expect(wrapper.find('[data-testid="vault-move-form"]').isVisible()).toBe(false)

    const toggle = wrapper.find('[data-testid="vault-store-add-toggle"]')
    expect(toggle.attributes('aria-expanded')).toBe('false')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-expanded')).toBe('true')
    expect(wrapper.find('[data-testid="vault-store-form"]').isVisible()).toBe(true)

    await wrapper.find('[data-testid="vault-move-toggle"]').trigger('click')
    expect(wrapper.find('[data-testid="vault-move-form"]').isVisible()).toBe(true)
  })

  it('creates an S3 store without echoing credentials back into the form', async () => {
    routeGets({ enabled: true, drivers: ['local', 's3'] })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 's3'] },
    })
    await flushPromises()

    const inputs = wrapper.findAll('[data-testid="vault-store-form"] input')
    await wrapper.find('[data-testid="vault-store-name"]').setValue('Bucket')
    await inputs[0].setValue('https://s3.example.com')
    await inputs[1].setValue('acme-vaults')
    await wrapper.find('[data-testid="vault-store-path-style"]').setValue(true)
    await inputs[5].setValue('AKIA')
    await inputs[6].setValue('secret')
    await wrapper.find('[data-testid="vault-store-form"]').trigger('submit')
    await flushPromises()

    expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/vault-stores', {
      name: 'Bucket',
      driver: 's3',
      settings: { endpoint: 'https://s3.example.com', bucket: 'acme-vaults', path_style: true },
      credentials: { access_key_id: 'AKIA', secret_access_key: 'secret' },
    })
    expect((wrapper.findAll('[data-testid="vault-store-form"] input')[6].element as HTMLInputElement).value).toBe('')
    expect(wrapper.find('[data-testid="vault-store-notice"]').text()).toContain('Saved "Bucket"')
  })

  it('shows the result of a connection test on the store itself', async () => {
    routeGets({ enabled: true, drivers: ['local', 's3'] })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 's3'] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="vault-store-status-7"]').classes()).toContain('store-status-ok')
    await wrapper.find('[data-testid="vault-store-test-7"]').trigger('click')
    await flushPromises()
    expect(apiPost).toHaveBeenCalledWith('/admin/vault-stores/7/test')
    expect(wrapper.find('[data-testid="vault-store-test-result-7"]').text()).toContain('Connection OK')

    apiPost.mockRejectedValueOnce({ response: { data: { message: 'The bucket refused the key.' } } })
    await wrapper.find('[data-testid="vault-store-test-7"]').trigger('click')
    await flushPromises()
    const result = wrapper.find('[data-testid="vault-store-test-result-7"]')
    expect(result.text()).toBe('The bucket refused the key.')
    expect(result.classes()).toContain('store-test-failed')
  })

  it('shows the bucket versioning state and the move preflight warnings', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/admin/tenants/1/vault-stores') {
        return Promise.resolve({ data: { data: [{ id: 7, name: 'R2', driver: 's3', status: 'ok', last_error: null, workspaces: 0, settings: { bucket_state: { versioning: 'Off' } } }] } })
      }
      if (url === '/admin/workspaces/4/vault-moves') return Promise.resolve({ data: { data: { moves: [] } } })
      return Promise.resolve({ data: { data: [] } })
    })
    apiPost.mockResolvedValue({ data: { data: { id: 3 }, warnings: ['R2: bucket versioning is off'] } })
    mockConfirm().mockReturnValue(true)
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [{ id: 4, tenant_id: 1, slug: 'docs', name: 'Docs' }], drivers: ['local', 's3'] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="vault-store-versioning-7"]').text()).toContain('backups include this workspace')

    const selects = wrapper.findAll('[data-testid="vault-move-form"] select')
    await selects[0].setValue(4)
    await selects[1].setValue('7')
    await wrapper.find('[data-testid="vault-move-form"]').trigger('submit')
    await flushPromises()

    expect(apiPost).toHaveBeenCalledWith('/admin/workspaces/4/vault-moves', { to_store_id: 7 })
    expect(wrapper.find('[data-testid="vault-move-warnings"]').text()).toContain('bucket versioning is off')
  })

  it('connects a GitHub repository through the installed App', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/admin/tenants/1/github') {
        return Promise.resolve({ data: { data: { app_configured: true, app_slug: 'jotter', webhook_url: 'https://j.test/webhooks/github', installations: [{ installation_id: 55, account_login: 'acme' }] } } })
      }
      if (url === '/admin/tenants/1/github/installations/55/repositories') {
        return Promise.resolve({ data: { data: { account: 'acme', repositories: [
          { owner: 'acme', repo: 'notes', full_name: 'acme/notes', private: true, default_branch: 'trunk' },
          { owner: 'acme', repo: 'site', full_name: 'acme/site', private: false, default_branch: 'main' },
        ] } } })
      }
      return Promise.resolve({ data: { data: [] } })
    })
    apiPost.mockResolvedValue({ data: { data: { id: 9 } } })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github'] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="github-access-warning"]').text()).toContain('whole workspace')
    await wrapper.find('[data-testid="github-installation"]').setValue('55')
    await flushPromises()
    const repository = wrapper.find('[data-testid="github-repository"]')
    expect(repository.find('option[value="acme/site"]').attributes('disabled')).toBeDefined()
    await repository.setValue('acme/notes')
    await wrapper.find('[data-testid="github-controller"]').setValue(true)
    await wrapper.find('[data-testid="vault-store-form"]').trigger('submit')
    await flushPromises()

    expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/vault-stores', {
      name: 'acme/notes',
      driver: 'github',
      settings: { installation_id: '55', owner: 'acme', repo: 'notes', branch: 'trunk', controller_confirmed: true },
    })
  })

  it('shows the webhook URL and secret after creating a PAT store', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/admin/tenants/1/github') {
        return Promise.resolve({ data: { data: { app_configured: false, app_slug: null, webhook_url: 'https://j.test/webhooks/github', installations: [] } } })
      }
      if (url === '/admin/vault-stores/9/github/webhook') {
        return Promise.resolve({ data: { data: { mode: 'pat', url: 'https://j.test/webhooks/github', secret: 's3cr3t-value' } } })
      }
      return Promise.resolve({ data: { data: [] } })
    })
    apiPost.mockResolvedValue({ data: { data: { id: 9 } } })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github'] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="github-install"]').exists()).toBe(false)
    const form = wrapper.find('[data-testid="vault-store-form"]')
    await form.find('[data-testid="vault-store-name"]').setValue('Notes')
    const inputs = form.findAll('input:not([type="checkbox"]):not([type="password"])')
    await inputs[0].setValue('acme')
    await inputs[1].setValue('notes')
    await form.find('input[type="password"]').setValue('github_pat_x')
    await wrapper.find('[data-testid="github-controller"]').setValue(true)
    await form.trigger('submit')
    await flushPromises()

    expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/vault-stores', {
      name: 'Notes',
      driver: 'github',
      settings: { owner: 'acme', repo: 'notes', controller_confirmed: true },
      credentials: { token: 'github_pat_x' },
    })
    expect(wrapper.find('[data-testid="vault-store-webhook-secret"]').text()).toBe('s3cr3t-value')
  })

  it('registers the GitHub App from the panel with a form POST to GitHub', async () => {
    const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => {})
    apiGet.mockImplementation((url: string) => {
      if (url === '/admin/github/app') {
        return Promise.resolve({ data: { data: { source: null, app_id: null, slug: null, owner: null, html_url: null, registered_at: null, webhook_secret_set: false, problems: [], webhook_url: 'https://j.test/webhooks/github' } } })
      }
      if (url === '/admin/github/manifest?organization=acme') {
        return Promise.resolve({ data: { data: { post_url: 'https://github.com/organizations/acme/settings/apps/new?state=n', manifest: { name: 'Jotter Vault' } } } })
      }
      return Promise.resolve({ data: { data: [] } })
    })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github'] },
    })
    await flushPromises()

    await wrapper.find('[data-testid="github-app-organization"]').setValue('acme')
    await wrapper.find('[data-testid="github-app-form"]').trigger('submit')
    await flushPromises()

    expect(submit).toHaveBeenCalledTimes(1)
    const form = document.body.querySelector('form[action^="https://github.com/organizations/acme/settings/apps/new"]') as HTMLFormElement
    expect(form.method).toBe('post')
    expect(JSON.parse((form.querySelector('input[name="manifest"]') as HTMLInputElement).value)).toEqual({ name: 'Jotter Vault' })
    form.remove()
    submit.mockRestore()
  })

  it('shows the registered App without any secret and hides the panel from non-admins', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/admin/github/app') {
        return Promise.resolve({ data: { data: { source: 'database', app_id: '999', slug: 'brain-vault', owner: 'acme', html_url: 'https://github.com/apps/brain-vault', registered_at: null, webhook_secret_set: true, problems: [], webhook_url: 'https://j.test/webhooks/github' } } })
      }
      return Promise.resolve({ data: { data: [] } })
    })
    const wrapper = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github'] },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="github-app-status"]').text()).toContain('brain-vault')
    expect(wrapper.find('[data-testid="github-app-forget"]').exists()).toBe(true)

    apiGet.mockImplementation((url: string) => (url === '/admin/github/app' ? Promise.reject({ response: { status: 403 } }) : Promise.resolve({ data: { data: [] } })))
    const member = mount(VaultStoresPanel, {
      props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github'] },
    })
    await flushPromises()
    expect(member.find('[data-testid="github-app-panel"]').exists()).toBe(false)
  })

  describe('Storage tab UX (#475)', () => {
    function githubGets(stores: unknown[] = []) {
      apiGet.mockImplementation((url: string) => {
        if (url === '/admin/tenants/1/vault-stores') return Promise.resolve({ data: { data: stores } })
        if (url === '/admin/tenants/1/github') {
          return Promise.resolve({ data: { data: { app_configured: true, app_slug: 'jotter', webhook_url: 'https://j.test/webhooks/github', installations: [{ installation_id: 55, account_login: 'acme' }] } } })
        }
        if (url === '/admin/tenants/1/github/installations/55/repositories') {
          return Promise.resolve({ data: { data: { account: 'acme', repositories: [
            { owner: 'acme', repo: 'notes', full_name: 'acme/notes', private: true, default_branch: 'main' },
            { owner: 'acme', repo: 'brain', full_name: 'acme/brain', private: true, default_branch: 'trunk' },
          ] } } })
        }
        return Promise.resolve({ data: { data: [] } })
      })
    }

    function mountGitHub() {
      return mount(VaultStoresPanel, { props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 'github', 's3'] } })
    }

    it('shows where each store points, also with a custom name', async () => {
      githubGets([
        { id: 2, name: 'dev brain', driver: 'github', status: 'ok', last_error: null, workspaces: 1, settings: { owner: 'acme', repo: 'dev-vps-brain', branch: 'main' } },
        { id: 3, name: 'Bucket', driver: 's3', status: 'ok', last_error: null, workspaces: 0, settings: { bucket: 'notes', prefix: 'team' } },
      ])
      const wrapper = mountGitHub()
      await flushPromises()

      expect(wrapper.find('[data-testid="vault-store-location-2"]').text()).toBe('acme/dev-vps-brain · main')
      expect(wrapper.find('[data-testid="vault-store-location-3"]').text()).toBe('notes/team')
    })

    it('keeps a typed name when the repository changes, and refreshes an untouched prefill', async () => {
      githubGets()
      const wrapper = mountGitHub()
      await flushPromises()
      await wrapper.find('[data-testid="github-installation"]').setValue('55')
      await flushPromises()
      const repository = wrapper.find('[data-testid="github-repository"]')
      const name = wrapper.find('[data-testid="vault-store-name"]')

      await repository.setValue('acme/notes')
      expect((name.element as HTMLInputElement).value).toBe('acme/notes')
      await repository.setValue('acme/brain')
      expect((name.element as HTMLInputElement).value).toBe('acme/brain')

      await name.setValue('My brain')
      await repository.setValue('acme/notes')
      expect((name.element as HTMLInputElement).value).toBe('My brain')
    })

    it('confirms the save next to the form', async () => {
      githubGets()
      apiPost.mockResolvedValue({ data: { data: { id: 9 } } })
      const wrapper = mountGitHub()
      await flushPromises()
      await wrapper.find('[data-testid="github-installation"]').setValue('55')
      await flushPromises()
      await wrapper.find('[data-testid="github-repository"]').setValue('acme/notes')
      await wrapper.find('[data-testid="github-controller"]').setValue(true)
      await wrapper.find('[data-testid="vault-store-form"]').trigger('submit')
      await flushPromises()

      const formNotice = wrapper.find('[data-testid="vault-store-form"] [data-testid="vault-store-form-notice"]')
      expect(formNotice.exists()).toBe(true)
      expect(formNotice.text()).toContain('acme/notes')
    })

    it('says organization, not tenant, and explains the controller checkbox', async () => {
      githubGets()
      const wrapper = mount(VaultStoresPanel, { props: { tenants: [{ id: 1, slug: 'a', name: 'A' }, { id: 2, slug: 'b', name: 'B' }], workspaces: [], drivers: ['local', 'github'] } })
      await flushPromises()

      const picker = wrapper.find('[data-testid="vault-store-tenant"]').text()
      expect(picker).toContain('organization')
      expect(picker.toLowerCase()).not.toContain('tenant')
      await wrapper.find('[data-testid="vault-store-tenant"]').setValue(1)
      await flushPromises()
      expect(wrapper.find('[data-testid="github-controller-help"]').text()).toContain('decides who accesses')
    })
  })
  describe('cloud drives over OAuth (#526)', () => {
    const dropbox = { provider: 'dropbox', label: 'Dropbox', driver: 'dropbox', app_configured: true }

    function oauthGets(status = 'ok') {
      apiGet.mockImplementation((url: string) => {
        if (url === '/admin/tenants/1/vault-stores') {
          return Promise.resolve({ data: { data: [{
            id: 12, name: 'Dropbox — Ana', driver: 'dropbox', status, last_error: null, workspaces: 1,
            settings: { account_id: 'dbid:A', account_name: 'Ana Souza', account_email: 'ana@example.com' },
          }] } })
        }
        return Promise.resolve({ data: { data: [] } })
      })
    }

    function mountOAuth(providers = [dropbox]) {
      return mount(VaultStoresPanel, {
        props: { tenants: [{ id: 1, slug: 'acme', name: 'Acme' }], workspaces: [], drivers: ['local', 's3', 'dropbox'], oauthProviders: providers },
      })
    }

    it('offers Connect instead of a form option and shows the connected account', async () => {
      oauthGets()
      const wrapper = mountOAuth()
      await flushPromises()

      expect(wrapper.find('[data-testid="vault-store-connect-dropbox"]').exists()).toBe(true)
      const options = wrapper.findAll('[data-testid="vault-store-form"] select option').map((o) => o.attributes('value'))
      expect(options).not.toContain('dropbox')
      expect(wrapper.find('[data-testid="vault-store-12"]').text()).toContain('Ana Souza · ana@example.com')
      expect(wrapper.find('[data-testid="vault-store-disconnect-12"]').exists()).toBe(true)
    })

    it('sends the browser to the consent URL on Connect and Reconnect', async () => {
      oauthGets()
      apiPost.mockResolvedValue({ data: { data: { url: 'https://www.dropbox.com/oauth2/authorize?x=1' } } })
      const original = window.location
      const location = { href: '' }
      Object.defineProperty(window, 'location', { configurable: true, value: location })
      try {
        const wrapper = mountOAuth()
        await flushPromises()
        await wrapper.find('[data-testid="vault-store-connect-dropbox"]').trigger('click')
        await flushPromises()
        expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/oauth/dropbox/connect', {})
        expect(location.href).toBe('https://www.dropbox.com/oauth2/authorize?x=1')

        wrapper.unmount()
        const again = mountOAuth()
        await flushPromises()
        await again.find('[data-testid="vault-store-reconnect-12"]').trigger('click')
        await flushPromises()
        expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/oauth/dropbox/connect', { vault_store_id: 12 })
      } finally {
        Object.defineProperty(window, 'location', { configurable: true, value: original })
      }
    })

    it('asks for Reconnect and hides Disconnect when the grant was revoked', async () => {
      oauthGets('reauth_required')
      const wrapper = mountOAuth()
      await flushPromises()

      expect(wrapper.find('[data-testid="vault-store-reauth-12"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="vault-store-reconnect-12"]').classes()).toContain('primary-btn')
      expect(wrapper.find('[data-testid="vault-store-disconnect-12"]').exists()).toBe(false)
    })

    it('disconnects after confirming', async () => {
      oauthGets()
      const confirm = mockConfirm()
      const wrapper = mountOAuth()
      await flushPromises()
      await wrapper.find('[data-testid="vault-store-disconnect-12"]').trigger('click')
      await flushPromises()

      // The store still holds a workspace: the question says to move it to the local folder first (#529).
      expect(confirm.mock.calls[0][0]).toContain('Move them to the local folder first')
      expect(apiPost).toHaveBeenCalledWith('/admin/vault-stores/12/oauth/disconnect')
    })

    it('disables Connect until the provider app is configured', async () => {
      oauthGets()
      const wrapper = mountOAuth([{ ...dropbox, app_configured: false }])
      await flushPromises()

      expect(wrapper.find('[data-testid="vault-store-connect-dropbox"]').attributes('disabled')).toBeDefined()
      expect(wrapper.find('[data-testid="vault-store-oauth-block"]').text()).toContain('Dropbox')
    })
  })
})
