import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import GitHubAdoptPanel from './components/GitHubAdoptPanel.vue'

const apiGet = vi.fn()
const apiPost = vi.fn()

vi.mock('./services/api', () => ({
  api: {
    get: (...args: unknown[]) => apiGet(...args),
    post: (...args: unknown[]) => apiPost(...args),
  },
}))

const repositories = [
  { owner: 'acme', repo: 'dev-vps-brain', full_name: 'acme/dev-vps-brain', private: true, default_branch: 'main' },
  { owner: 'acme', repo: 'casa-brain', full_name: 'acme/casa-brain', private: true, default_branch: 'trunk' },
  { owner: 'acme', repo: 'site', full_name: 'acme/site', private: false, default_branch: 'main' },
  { owner: 'acme', repo: 'old-brain', full_name: 'acme/old-brain', private: true, default_branch: 'main' },
]

function mountPanel() {
  return mount(GitHubAdoptPanel, {
    props: { tenantId: 1, installations: [{ installation_id: 55, account_login: 'acme' }], usedRepositories: ['acme/old-brain'] },
  })
}

describe('Adopt GitHub repositories (#474)', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    apiGet.mockResolvedValue({ data: { data: { account: 'acme', repositories } } })
  })

  it('offers private repositories not yet adopted, with slug, name and branch prefilled', async () => {
    const wrapper = mountPanel()
    await flushPromises()

    expect(apiGet).toHaveBeenCalledWith('/admin/tenants/1/github/installations/55/repositories')
    expect(wrapper.find('[data-testid="github-adopt-row-acme/dev-vps-brain"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="github-adopt-row-acme/site"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="github-adopt-row-acme/old-brain"]').exists()).toBe(false)

    await wrapper.find('[data-testid="github-adopt-pick-acme/casa-brain"]').setValue(true)
    expect((wrapper.find('[data-testid="github-adopt-slug-acme/casa-brain"]').element as HTMLInputElement).value).toBe('casa')
    expect((wrapper.find('[data-testid="github-adopt-name-acme/casa-brain"]').element as HTMLInputElement).value).toBe('casa-brain')
    expect((wrapper.find('[data-testid="github-adopt-branch-acme/casa-brain"]').element as HTMLInputElement).value).toBe('trunk')
  })

  it('adopts the selected repositories in one call and lists each result', async () => {
    apiPost.mockResolvedValue({ data: { data: [
      { full_name: 'acme/dev-vps-brain', status: 'created', reason: null, vault_store_id: 3, workspace_id: 8, slug: 'dev-vps' },
      { full_name: 'acme/casa-brain', status: 'skipped', reason: 'slug_taken', vault_store_id: null, workspace_id: null, slug: 'house' },
    ] } })
    const wrapper = mountPanel()
    await flushPromises()

    await wrapper.find('[data-testid="github-adopt-pick-acme/dev-vps-brain"]').setValue(true)
    await wrapper.find('[data-testid="github-adopt-pick-acme/casa-brain"]').setValue(true)
    await wrapper.find('[data-testid="github-adopt-slug-acme/casa-brain"]').setValue('house')
    expect(wrapper.find('[data-testid="github-adopt-submit"]').text()).toContain('2 repositories')
    await wrapper.find('[data-testid="github-adopt-controller"]').setValue(true)
    await wrapper.find('[data-testid="github-adopt-form"]').trigger('submit')
    await flushPromises()

    expect(apiPost).toHaveBeenCalledWith('/admin/tenants/1/github/installations/55/adopt', {
      controller_confirmed: true,
      repositories: [
        { full_name: 'acme/dev-vps-brain', slug: 'dev-vps', name: 'dev-vps-brain', branch: 'main' },
        { full_name: 'acme/casa-brain', slug: 'house', name: 'casa-brain', branch: 'trunk' },
      ],
    })
    expect(wrapper.find('[data-testid="github-adopt-result-acme/dev-vps-brain"]').text()).toContain('workspace "dev-vps" created')
    expect(wrapper.find('[data-testid="github-adopt-result-acme/casa-brain"]').text()).toContain('the slug already exists')
    expect(wrapper.emitted('adopted')).toHaveLength(1)
  })
})
