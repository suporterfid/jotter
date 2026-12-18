import { config, mount, flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockConfirm } from './testing/confirm'
import App from './App.vue'
import PageLayout from './components/PageLayout.vue'
import { currentTestRouter, withTestPageRoutes, PAGE_LOAD_WAIT } from './testing/router'
import { createNote, getNoteRevisions, restoreNoteRevision, getMe, logout, setUnauthenticatedHandler, getWorkspaces, getAuthConfig, getTenants, getNotes, getNote, updateNote, deleteNote, getNotifications, getTrash, restoreTrashNote, permanentlyDeleteTrashNote, queueWorkspacePdfExport, getWorkspacePdfExport, downloadWorkspacePdfExport } from './services/api'

vi.mock('./services/api', () => ({
  // Settings pages (#481).
  USER_DATA_EXPORT_URL: '/api/user/data-export',
  api: { get: vi.fn().mockResolvedValue({ data: { data: [] } }), delete: vi.fn() },
  updateProfile: vi.fn(),
  changePassword: vi.fn(),
  getNotificationPreferences: vi.fn().mockResolvedValue([]),
  updateNotificationPreference: vi.fn(),
  startTwoFactor: vi.fn(),
  confirmTwoFactor: vi.fn(),
  disableTwoFactor: vi.fn(),
  regenerateRecoveryCodes: vi.fn(),
  requestAccountDeletion: vi.fn(),
  cancelAccountDeletion: vi.fn(),
  getWorkspaces: vi.fn().mockResolvedValue([
    { id: 1, tenant_id: 1, slug: 'default', name: 'Default Workspace' }
  ]),
  getTenants: vi.fn().mockResolvedValue([
    { id: 1, slug: 'default', name: 'Default Tenant' }
  ]),
  getNotes: vi.fn().mockResolvedValue([
    { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' }
  ]),
  getTrash: vi.fn().mockResolvedValue([
    { id: 20, title: 'Deleted note', original_path: 'deleted.md', frontmatter: null, deleted_at: '2026-08-17T15:30:00Z' }
  ]),
  restoreTrashNote: vi.fn().mockResolvedValue({ id: 20, path: 'deleted.md', title: 'Deleted note', frontmatter: null, sort_position: null, updated_at: '2026-08-17T15:30:00Z' }),
  permanentlyDeleteTrashNote: vi.fn().mockResolvedValue(undefined),
  getFolderPositions: vi.fn().mockResolvedValue([]),
  getNote: vi.fn().mockResolvedValue({
    id: 10,
    path: 'welcome.md',
    title: 'Welcome Note',
    frontmatter: null,
    sort_position: null,
    updated_at: '2026-07-27T00:00:00Z',
    content: '# Welcome to Jotter\n\n[[Other Note]]',
    backlinks: []
  }),
  createNote: vi.fn().mockResolvedValue({ id: 99, path: 'docs/untitled-x.md', title: '', frontmatter: null, sort_position: null, updated_at: '2026-07-31T00:00:00Z' }),
  updateNote: vi.fn(),
  deleteNote: vi.fn(),
  searchNotes: vi.fn().mockResolvedValue([]),
  getMe: vi.fn().mockResolvedValue({
    subject_id: '1',
    email: 'admin@example.com',
    name: 'Admin',
    is_admin: true,
    locale: 'pt-BR'
  }),
  login: vi.fn(),
  logout: vi.fn(),
  getCsrfCookie: vi.fn().mockResolvedValue(undefined),
  setUnauthenticatedHandler: vi.fn(),
  setPlanLimitHandler: vi.fn(),
  getAuthConfig: vi.fn().mockResolvedValue({ provider: 'local', sso_login_url: null, version: null }),
  getNoteComments: vi.fn().mockResolvedValue([]),
  getChecklistItems: vi.fn().mockResolvedValue([]),
  getNoteActivity: vi.fn().mockResolvedValue([]),
  getNoteShare: vi.fn().mockResolvedValue({ active: false, url: null, expires_at: null, revoked_at: null }),
  createNoteShare: vi.fn().mockResolvedValue({ active: true, url: 'https://example.test/share/token', token: 'token', expires_at: null, revoked_at: null }),
  revokeNoteShare: vi.fn().mockResolvedValue(undefined),
  getUnlinkedMentions: vi.fn().mockResolvedValue([]),
  getOutgoingLinks: vi.fn().mockResolvedValue([]),
  getWorkspaceProperties: vi.fn().mockResolvedValue([]),
  getNotifications: vi.fn().mockResolvedValue([]),
  queueWorkspacePdfExport: vi.fn().mockResolvedValue({ id: 'export-1', status: 'queued', scope: 'workspace' }),
  getWorkspacePdfExport: vi.fn().mockResolvedValue({ id: 'export-1', status: 'ready', scope: 'workspace' }),
  downloadWorkspacePdfExport: vi.fn(),
  // History and import pages (#483).
  getNoteRevisions: vi.fn().mockResolvedValue([
    { id: 5, note_id: 10, content_hash: 'r'.repeat(64), actor_id: null, created_at: '2026-07-26T00:00:00Z' },
  ]),
  getNoteRevision: vi.fn().mockResolvedValue({ id: 5, note_id: 10, workspace_id: 1, content_hash: 'r'.repeat(64), actor_id: null, created_at: '2026-07-26T00:00:00Z', content: '# Restored' }),
  compareNoteRevisions: vi.fn(),
  restoreNoteRevision: vi.fn().mockResolvedValue(undefined),
  importWorkspaceArchive: vi.fn(),
}))

// The real Milkdown editor arms 3s readiness timers that can fire after the
// jsdom environment is torn down ("removeEventListener is not defined" as an
// unhandled error under load). Nothing here interacts with the WYSIWYG surface,
// so stub it; NoteEditor (the textarea surface) stays real.
config.global.stubs = { ...config.global.stubs, NoteEditorWysiwyg: true }

beforeEach(() => {
  localStorage.clear()
})

describe('App Component', () => {
  it('opens the note from a ?workspace=&note= deep link and clears it from the URL', async () => {
    window.history.replaceState({}, '', '/?workspace=1&note=10')
    vi.mocked(getNote).mockClear()

    const wrapper = mount(App)
    await flushPromises()

    expect(getNote).toHaveBeenCalledWith(1, 10)
    expect(window.location.search).toBe('')
    expect(wrapper.find('[data-pane-id="primary"]').attributes('data-active-note-id')).toBe('10')
  })

  it('sends the base hash on save and offers reload/overwrite on a 409 conflict', async () => {
    localStorage.setItem('jotter-open-tabs:1', JSON.stringify({ openNoteIds: [10], activeNoteId: 10 }))
    const baseHash = 'a'.repeat(64)
    const previousGetNote = vi.mocked(getNote).getMockImplementation()
    vi.mocked(getNote).mockImplementation(async () => ({
      id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null,
      updated_at: '2026-07-27T00:00:00Z', content: '# Welcome', backlinks: [], content_hash: baseHash,
    }))
    vi.mocked(updateNote).mockReset()
    vi.mocked(updateNote).mockRejectedValueOnce({ response: { status: 409, data: { current_sha256: 'c'.repeat(64) } } })

    const wrapper = mount(App)
    await flushPromises()

    wrapper.findComponent({ name: 'EditorPane' }).vm.$emit('update-note', 10, '# Mine')
    await flushPromises()

    expect(updateNote).toHaveBeenCalledWith(1, 10, '# Mine', baseHash)
    expect(wrapper.find('[data-testid="note-conflict-banner"]').exists()).toBe(true)

    // Further autosaves while the conflict is open are held back.
    wrapper.findComponent({ name: 'EditorPane' }).vm.$emit('update-note', 10, '# Mine, newer')
    await flushPromises()
    expect(updateNote).toHaveBeenCalledTimes(1)

    vi.mocked(updateNote).mockResolvedValueOnce({ id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z', content_hash: 'b'.repeat(64) })
    await wrapper.find('[data-testid="note-conflict-overwrite"]').trigger('click')
    await flushPromises()

    expect(updateNote).toHaveBeenLastCalledWith(1, 10, '# Mine, newer')
    expect(wrapper.find('[data-testid="note-conflict-banner"]').exists()).toBe(false)

    if (previousGetNote) vi.mocked(getNote).mockImplementation(previousGetNote)
  })

  describe('pending editor edits (#479)', () => {
    const baseHash = 'a'.repeat(64)
    const savedNote = { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z', content_hash: 'b'.repeat(64) }
    let previousGetNote: ((...args: Parameters<typeof getNote>) => ReturnType<typeof getNote>) | undefined

    beforeEach(() => {
      localStorage.setItem('jotter-open-tabs:1', JSON.stringify({ openNoteIds: [10, 11], activeNoteId: 10 }))
      vi.mocked(getNotes).mockResolvedValue([
        { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
        { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-28T00:00:00Z' },
      ])
      previousGetNote = vi.mocked(getNote).getMockImplementation()
      vi.mocked(getNote).mockImplementation(async (_workspaceId, noteId) => ({
        id: noteId,
        path: noteId === 11 ? 'second.md' : 'welcome.md',
        title: noteId === 11 ? 'Second Note' : 'Welcome Note',
        frontmatter: null,
        sort_position: null,
        updated_at: '2026-07-27T00:00:00Z',
        content: noteId === 11 ? '# Second' : '# Welcome',
        backlinks: [],
        content_hash: baseHash,
      }))
      vi.mocked(updateNote).mockReset()
      vi.mocked(updateNote).mockResolvedValue(savedNote)
    })

    afterEach(() => {
      vi.mocked(getNotes).mockResolvedValue([
        { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      ])
      if (previousGetNote) vi.mocked(getNote).mockImplementation(previousGetNote)
    })

    it('saves typed text with the right note id when switching note before the autosave fires', async () => {
      const wrapper = mount(App)
      await flushPromises()

      await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Welcome, edited')
      wrapper.findComponent({ name: 'EditorPane' }).vm.$emit('select-note', 11)
      await flushPromises()

      expect(updateNote).toHaveBeenCalledTimes(1)
      expect(updateNote).toHaveBeenCalledWith(1, 10, '# Welcome, edited', baseHash)
      expect(wrapper.find('[data-pane-id="primary"]').attributes('data-active-note-id')).toBe('11')
      wrapper.unmount()
    })

    it('saves typed text when Attachments replaces the editor before the autosave fires', async () => {
      const wrapper = mount(App)
      await flushPromises()

      await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Welcome, edited')
      wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('toggle-attachments')
      await flushPromises()

      expect(wrapper.find('[data-testid="markdown-textarea"]').exists()).toBe(false)
      expect(updateNote).toHaveBeenCalledTimes(1)
      expect(updateNote).toHaveBeenCalledWith(1, 10, '# Welcome, edited', baseHash)
      wrapper.unmount()
    })

    it('does not save pending text when reloading after a conflict', async () => {
      vi.mocked(updateNote).mockRejectedValueOnce({ response: { status: 409, data: { current_sha256: 'c'.repeat(64) } } })
      const wrapper = mount(App)
      await flushPromises()

      wrapper.findComponent({ name: 'EditorPane' }).vm.$emit('update-note', 10, '# Mine')
      await flushPromises()
      expect(wrapper.find('[data-testid="note-conflict-banner"]').exists()).toBe(true)

      // A newer edit is still waiting on the debounce when the user reloads.
      await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Mine, newer')
      await wrapper.find('[data-testid="note-conflict-reload"]').trigger('click')
      await flushPromises()

      expect(updateNote).toHaveBeenCalledTimes(1)
      expect((wrapper.find('[data-testid="markdown-textarea"]').element as HTMLTextAreaElement).value).toBe('# Welcome')

      // The remounted editor starts clean: nothing is saved later either.
      await new Promise((resolve) => setTimeout(resolve, 1100))
      await flushPromises()
      expect(updateNote).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    })

    it('saves pending text before the history page loads, then reloads the editor with the restored version (#483)', async () => {
      let finishSave: (value: typeof savedNote) => void = () => {}
      vi.mocked(updateNote).mockImplementationOnce(() => new Promise(resolve => { finishSave = resolve }))
      vi.mocked(getNoteRevisions).mockClear()
      const confirmSpy = mockConfirm().mockReturnValue(true)
      const wrapper = mount(App, { attachTo: document.body })
      await flushPromises()
      const router = currentTestRouter()

      await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Welcome, edited')
      await wrapper.find('[data-testid="history-btn"]').trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('note-history'), PAGE_LOAD_WAIT)
      expect(updateNote).toHaveBeenCalledWith(1, 10, '# Welcome, edited', baseHash)
      await flushPromises()
      // The page waits for the save, so "Current content" is what was typed.
      expect(getNoteRevisions).not.toHaveBeenCalled()
      finishSave(savedNote)
      await vi.waitFor(() => expect(wrapper.findAll('[data-testid="revision-item"]')).toHaveLength(1), PAGE_LOAD_WAIT)
      expect(getNoteRevisions).toHaveBeenCalledWith(1, 10)

      // The server now holds the restored version.
      vi.mocked(getNote).mockImplementation(async (_workspaceId, noteId) => ({
        id: noteId, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null,
        updated_at: '2026-07-29T00:00:00Z', content: '# Restored', backlinks: [], content_hash: 'c'.repeat(64),
      }))
      await wrapper.find('[data-testid="revision-item"]').trigger('click')
      await flushPromises()
      await wrapper.find('[data-testid="revision-restore-btn"]').trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('workspace'), PAGE_LOAD_WAIT)
      await flushPromises()

      expect(restoreNoteRevision).toHaveBeenCalledWith(1, 10, 5)
      expect((wrapper.find('[data-testid="markdown-textarea"]').element as HTMLTextAreaElement).value).toBe('# Restored')
      // Nothing saves over the restored version afterwards.
      await new Promise((resolve) => setTimeout(resolve, 1100))
      await flushPromises()
      expect(updateNote).toHaveBeenCalledTimes(1)
      confirmSpy.mockRestore()
      wrapper.unmount()
    })

    it('shows the server version after "Reload" on a conflict, and the next save is based on it', async () => {
      vi.mocked(updateNote).mockRejectedValueOnce({ response: { status: 409, data: { current_sha256: 'c'.repeat(64) } } })
      const wrapper = mount(App)
      await flushPromises()
      wrapper.findComponent({ name: 'EditorPane' }).vm.$emit('update-note', 10, '# Mine')
      await flushPromises()
      expect(wrapper.find('[data-testid="note-conflict-banner"]').exists()).toBe(true)

      // Someone else saved "# Theirs" meanwhile.
      vi.mocked(getNote).mockImplementation(async (_workspaceId, noteId) => ({
        id: noteId, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null,
        updated_at: '2026-07-29T00:00:00Z', content: '# Theirs', backlinks: [], content_hash: 'c'.repeat(64),
      }))
      await wrapper.find('[data-testid="note-conflict-reload"]').trigger('click')
      await flushPromises()

      const textarea = wrapper.find('[data-testid="markdown-textarea"]')
      expect((textarea.element as HTMLTextAreaElement).value).toBe('# Theirs')
      await textarea.setValue('# Theirs, then mine')
      await new Promise((resolve) => setTimeout(resolve, 1100))
      await flushPromises()
      expect(updateNote).toHaveBeenLastCalledWith(1, 10, '# Theirs, then mine', 'c'.repeat(64))
      wrapper.unmount()
    })

    it('does not save pending text for a note that is being deleted', async () => {
      vi.mocked(deleteNote).mockResolvedValueOnce(undefined)
      const confirmSpy = mockConfirm().mockReturnValue(true)
      const wrapper = mount(App)
      await flushPromises()

      await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Welcome, edited')
      wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('delete-note', 10)
      await flushPromises()

      expect(deleteNote).toHaveBeenCalledWith(1, 10)
      expect(updateNote).not.toHaveBeenCalled()
      confirmSpy.mockRestore()
      wrapper.unmount()
    })
  })

  it('keeps primary and secondary active notes independent in split mode', async () => {
    localStorage.setItem(
      'jotter-open-tabs:1',
      JSON.stringify({ openNoteIds: [10, 11], activeNoteId: 10 })
    )
    vi.mocked(getNotes).mockResolvedValueOnce([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-28T00:00:00Z' },
    ])
    const previousGetNote = vi.mocked(getNote).getMockImplementation()
    vi.mocked(getNote).mockImplementation(async (_workspaceId, noteId) => ({
      id: noteId,
      path: noteId === 11 ? 'second.md' : 'welcome.md',
      title: noteId === 11 ? 'Second Note' : 'Welcome Note',
      frontmatter: null,
      sort_position: null,
      updated_at: '2026-07-27T00:00:00Z',
      content: `# ${noteId === 11 ? 'Second' : 'Welcome'}`,
      backlinks: [],
    }))

    const wrapper = mount(App)
    await flushPromises()

    await wrapper.find('[data-testid="split-tab-btn"]').trigger('click')
    await flushPromises()

    expect(wrapper.findAll('[data-pane-id]')).toHaveLength(2)
    expect(wrapper.find('[data-pane-id="primary"]').attributes('data-active-note-id')).not.toBe(
      wrapper.find('[data-pane-id="secondary"]').attributes('data-active-note-id')
    )

    await wrapper.find('[data-pane-id="secondary"] [data-testid="tab-strip-item"]').trigger('click')
    expect(wrapper.find('[data-pane-id="primary"]').attributes('data-active-note-id')).toBe('10')
    expect(wrapper.find('[data-pane-id="secondary"]').attributes('data-active-note-id')).toBe('11')

    if (previousGetNote) vi.mocked(getNote).mockImplementation(previousGetNote)
  })

  it('splits a dragged tab through the accessible drop zone', async () => {
    localStorage.setItem(
      'jotter-open-tabs:1',
      JSON.stringify({ openNoteIds: [10, 11], activeNoteId: 10 })
    )
    vi.mocked(getNotes).mockResolvedValueOnce([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-28T00:00:00Z' },
    ])

    const wrapper = mount(App)
    await flushPromises()
    await wrapper.find('[data-pane-id="primary"] [data-testid="tab-strip-item"]').trigger('dragstart')
    await wrapper.find('[data-testid="split-drop-zone"]').trigger('drop')
    await flushPromises()

    expect(wrapper.find('[data-pane-id="secondary"]').exists()).toBe(true)
  })

  it('queues a workspace PDF export and downloads it when ready', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('export-workspace-pdf')
    await flushPromises()

    expect(queueWorkspacePdfExport).toHaveBeenCalledWith(1)
    expect(getWorkspacePdfExport).toHaveBeenCalledWith(1, 'export-1')
    expect(downloadWorkspacePdfExport).toHaveBeenCalledWith(1, 'export-1')
  })

  it('renders the Jotter sidebar brand title', async () => {
    const wrapper = mount(App)
    await flushPromises()
    expect(wrapper.find('.brand-title').text()).toBe('Jotter')
  })

  it('loads an empty notification list without reporting a mock error', async () => {
    const errorSpy = vi.spyOn(console, 'error').mockImplementation(() => {})
    const wrapper = mount(App)

    await flushPromises()

    expect(getNotifications).toHaveBeenCalledWith(1)
    expect(errorSpy).not.toHaveBeenCalled()

    wrapper.unmount()
    errorSpy.mockRestore()
  })

  it('opens the trash panel and loads deleted notes when Sidebar requests it', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('toggle-trash')
    await flushPromises()

    expect(getTrash).toHaveBeenCalledWith(1)
    expect(wrapper.findComponent({ name: 'TrashPanel' }).exists()).toBe(true)
    expect(wrapper.find('[data-testid="trash-note-row"]').text()).toContain('deleted.md')
  })

  it('restores a trash note and refreshes the notes list', async () => {
    const wrapper = mount(App)
    await flushPromises()
    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('toggle-trash')
    await flushPromises()

    await wrapper.find('[data-testid="trash-restore-btn"]').trigger('click')
    await flushPromises()

    expect(restoreTrashNote).toHaveBeenCalledWith(1, 20)
    expect(getNotes).toHaveBeenCalled()
  })

  it('permanently deletes a trash note after panel confirmation', async () => {
    const confirm = mockConfirm().mockReturnValue(true)
    const wrapper = mount(App)
    await flushPromises()
    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('toggle-trash')
    await flushPromises()

    await wrapper.find('[data-testid="trash-permanent-delete-btn"]').trigger('click')
    await flushPromises()

    expect(permanentlyDeleteTrashNote).toHaveBeenCalledWith(1, 20)
    confirm.mockRestore()
  })
})

describe('App folder quick-create', () => {
  it('prefixes the auto-generated filename with the folder path', async () => {
    const wrapper = mount(App)
    await wrapper.vm.$nextTick()
    const vm = wrapper.vm as any
    await vm.handleCreateNoteInFolder('docs')
    expect(createNote).toHaveBeenCalledWith(
      1,
      expect.stringMatching(/^docs\/untitled-[a-z0-9]+\.md$/),
      expect.any(String),
    )
  })

  it('creates at the vault root when folderPath is empty', async () => {
    const wrapper = mount(App)
    await wrapper.vm.$nextTick()
    const vm = wrapper.vm as any
    await vm.handleCreateNoteInFolder('')
    expect(createNote).toHaveBeenCalledWith(
      1,
      expect.stringMatching(/^untitled-[a-z0-9]+\.md$/),
      expect.any(String),
    )
  })
})

describe('App reveal folder', () => {
  it('opens the mobile sidebar when a folder is revealed', async () => {
    const wrapper = mount(App)
    await wrapper.vm.$nextTick()
    const vm = wrapper.vm as any
    vm.handleRevealFolder('docs')
    await wrapper.vm.$nextTick()
    expect(vm.isMobileSidebarOpen).toBe(true)
  })
})

describe('App workspace switching and persistence', () => {
  it('uses the workspace id from localStorage when it is in the fetched list', async () => {
    vi.mocked(getWorkspaces).mockResolvedValueOnce([
      { id: 1, tenant_id: 1, slug: 'main', name: 'Main' },
      { id: 2, tenant_id: 1, slug: 'side', name: 'Side' },
    ])
    localStorage.setItem('jotter-active-workspace-id', '2')

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'Sidebar' }).props('workspaceId')).toBe(2)
  })

  it('falls back to the first workspace when the stored id is not in the list', async () => {
    vi.mocked(getWorkspaces).mockResolvedValueOnce([
      { id: 1, tenant_id: 1, slug: 'main', name: 'Main' },
    ])
    localStorage.setItem('jotter-active-workspace-id', '999')

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'Sidebar' }).props('workspaceId')).toBe(1)
    expect(localStorage.getItem('jotter-active-workspace-id')).toBe('1')
  })

  it('persists the new workspace id when Sidebar emits switch-workspace', async () => {
    vi.mocked(getWorkspaces).mockResolvedValueOnce([
      { id: 1, tenant_id: 1, slug: 'main', name: 'Main' },
      { id: 2, tenant_id: 1, slug: 'side', name: 'Side' },
    ])

    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('switch-workspace', 2)

    expect(localStorage.getItem('jotter-active-workspace-id')).toBe('2')
    expect(wrapper.findComponent({ name: 'Sidebar' }).props('workspaceId')).toBe(2)
  })

  it('passes the frontend version and fetched backend version down to Sidebar', async () => {
    vi.mocked(getAuthConfig).mockResolvedValueOnce({
      provider: 'local',
      sso_login_url: null,
      version: 'abc1234 · 2026-08-01 16:30',
    })

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'Sidebar' }).props('backendVersion')).toBe('abc1234 · 2026-08-01 16:30')
    expect(wrapper.findComponent({ name: 'Sidebar' }).props('frontendVersion')).toBe('dev')
  })

  it('passes the auth provider down to Sidebar and opens Settings › Security for Change password (#481)', async () => {
    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'Sidebar' }).props('authProvider')).toBe('local')

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('open-change-password')

    // Page components load lazily.
    await vi.waitFor(() => expect(wrapper.find('[data-testid="change-password-form"]').exists()).toBe(true), PAGE_LOAD_WAIT)
    expect(currentTestRouter().currentRoute.value.name).toBe('settings-security')
    // The editor stays mounted behind the page.
    expect(wrapper.find('[data-testid="workspace-view"]').exists()).toBe(true)
  })

  it('asks in the in-app dialog before deleting a note (#484)', async () => {
    vi.mocked(deleteNote).mockClear()
    vi.mocked(deleteNote).mockResolvedValue(undefined)
    const wrapper = mount(App, { attachTo: document.body })
    await flushPromises()

    wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('delete-note', 10)
    await flushPromises()
    expect(wrapper.get('[data-testid="confirm-message"]').text()).toBe('Tem certeza que deseja excluir esta nota?')
    await wrapper.get('[data-testid="confirm-cancel"]').trigger('click')
    await flushPromises()
    expect(deleteNote).not.toHaveBeenCalled()

    wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('delete-note', 10)
    await flushPromises()
    expect(wrapper.get('[data-testid="confirm-accept"]').text()).toBe('Excluir')
    await wrapper.get('[data-testid="confirm-accept"]').trigger('click')
    await flushPromises()
    expect(deleteNote).toHaveBeenCalledWith(1, 10)
    expect(wrapper.find('[data-testid="confirm-dialog"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens Import as a page for the open workspace from the sidebar menu (#483)', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.find('[data-testid="more-actions-btn"]').trigger('click')
    await wrapper.find('[data-testid="import-workspace-btn"]').trigger('click')

    await vi.waitFor(() => expect(wrapper.find('[data-testid="import-form"]').exists()).toBe(true), PAGE_LOAD_WAIT)
    expect(currentTestRouter().currentRoute.value.name).toBe('workspace-import')
    expect(currentTestRouter().currentRoute.value.params).toEqual({ workspaceId: '1' })
    wrapper.unmount()
    window.history.replaceState({}, '', '/')
  })

  it('opens Administration as a page from the sidebar (#482)', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('toggle-admin-panel')

    await vi.waitFor(() => expect(currentTestRouter().currentRoute.value.name).toBe('admin-workspaces'), PAGE_LOAD_WAIT)
    await vi.waitFor(() => expect(wrapper.find('[data-testid="admin-panel"]').exists()).toBe(true), PAGE_LOAD_WAIT)
  })

  it('opens each settings page from the user menu events (#481)', async () => {
    const wrapper = mount(App)
    await flushPromises()
    const sidebar = wrapper.findComponent({ name: 'Sidebar' })

    for (const [event, name] of [
      ['open-profile', 'settings-profile'],
      ['open-connected-apps', 'settings-connected-apps'],
      ['open-notification-preferences', 'settings-notifications'],
    ] as const) {
      await sidebar.vm.$emit(event)
      await vi.waitFor(() => expect(currentTestRouter().currentRoute.value.name).toBe(name), PAGE_LOAD_WAIT)
    }
  })
})

describe('App tenant switching and persistence', () => {
  it('does not fetch a tenant-scoped workspace list when there is only one tenant', async () => {
    vi.mocked(getTenants).mockResolvedValueOnce([
      { id: 1, slug: 'default', name: 'Default Tenant' },
    ])
    vi.mocked(getWorkspaces).mockResolvedValueOnce([
      { id: 1, tenant_id: 1, slug: 'main', name: 'Main' },
    ])

    const wrapper = mount(App)
    await flushPromises()

    expect(getWorkspaces).toHaveBeenCalledWith(undefined)
    expect(wrapper.findComponent({ name: 'Sidebar' }).props('tenants')).toEqual([
      { id: 1, slug: 'default', name: 'Default Tenant' },
    ])
  })

  it('resolves the active tenant from localStorage when there are 2+ tenants', async () => {
    vi.mocked(getTenants).mockResolvedValueOnce([
      { id: 1, slug: 'acme', name: 'Acme Corp' },
      { id: 2, slug: 'globex', name: 'Globex Inc' },
    ])
    vi.mocked(getWorkspaces).mockResolvedValueOnce([
      { id: 5, tenant_id: 2, slug: 'side', name: 'Side' },
    ])
    localStorage.setItem('jotter-active-tenant-id', '2')

    const wrapper = mount(App)
    await flushPromises()

    expect(getWorkspaces).toHaveBeenCalledWith(2)
    expect(wrapper.findComponent({ name: 'Sidebar' }).props('activeTenantId')).toBe(2)
  })

  it('falls back to the first tenant when the stored id is not in the list', async () => {
    vi.mocked(getTenants).mockResolvedValueOnce([
      { id: 1, slug: 'acme', name: 'Acme Corp' },
      { id: 2, slug: 'globex', name: 'Globex Inc' },
    ])
    vi.mocked(getWorkspaces).mockResolvedValueOnce([])
    localStorage.setItem('jotter-active-tenant-id', '999')

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'Sidebar' }).props('activeTenantId')).toBe(1)
    expect(localStorage.getItem('jotter-active-tenant-id')).toBe('1')
  })

  it('persists the new tenant id and refetches workspaces when Sidebar emits switch-tenant', async () => {
    vi.mocked(getTenants).mockResolvedValueOnce([
      { id: 1, slug: 'acme', name: 'Acme Corp' },
      { id: 2, slug: 'globex', name: 'Globex Inc' },
    ])
    vi.mocked(getWorkspaces)
      .mockResolvedValueOnce([{ id: 5, tenant_id: 1, slug: 'main', name: 'Main' }])
      .mockResolvedValueOnce([{ id: 9, tenant_id: 2, slug: 'side', name: 'Side' }])

    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('switch-tenant', 2)
    await flushPromises()

    expect(localStorage.getItem('jotter-active-tenant-id')).toBe('2')
    expect(getWorkspaces).toHaveBeenLastCalledWith(2)
    expect(wrapper.findComponent({ name: 'Sidebar' }).props('workspaceId')).toBe(9)
  })
})

describe('App tab strip', () => {
  it('opening the same note twice does not duplicate its tab', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('select-note', 10)
    await flushPromises()

    expect(wrapper.findAllComponents({ name: 'TabStrip' })[0].props('tabs')).toEqual([
      { id: 10, title: 'Welcome Note' },
    ])
  })

  it('opening a second note keeps the first tab present', async () => {
    vi.mocked(getNotes).mockResolvedValueOnce([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
    ])
    vi.mocked(getNote).mockResolvedValueOnce({
      id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null,
      updated_at: '2026-07-27T00:00:00Z', content: '# Second', backlinks: [],
    })
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('select-note', 11)
    await flushPromises()

    const tabs = wrapper.findComponent({ name: 'TabStrip' }).props('tabs')
    expect(tabs.map((t: { id: number }) => t.id)).toEqual([10, 11])
  })

  it('closing the active tab switches to and loads a neighbor', async () => {
    vi.mocked(getNotes).mockResolvedValueOnce([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
    ])
    vi.mocked(getNote).mockResolvedValueOnce({
      id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null,
      updated_at: '2026-07-27T00:00:00Z', content: '# Welcome', backlinks: [],
    }).mockResolvedValueOnce({
      id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null,
      updated_at: '2026-07-27T00:00:00Z', content: '# Second', backlinks: [],
    })
    const wrapper = mount(App)
    await flushPromises()
    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('select-note', 11)
    await flushPromises()

    await wrapper.findComponent({ name: 'TabStrip' }).vm.$emit('close-tab', 11)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'TabStrip' }).props('activeId')).toBe(10)
    expect(wrapper.findComponent({ name: 'NoteEditor' }).props('note').id).toBe(10)
  })

  it('closing the last tab clears to the empty state', async () => {
    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'TabStrip' }).vm.$emit('close-tab', 10)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'NoteEditor' }).exists()).toBe(false)
    expect(wrapper.text()).toContain('Nenhuma nota selecionada')
  })

  it('deleting a note removes its tab', async () => {
    vi.mocked(getNotes).mockResolvedValueOnce([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
    ]).mockResolvedValueOnce([])
    vi.mocked(deleteNote).mockResolvedValueOnce(undefined)
    mockConfirm().mockReturnValue(true)

    const wrapper = mount(App)
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('delete-note', 10)
    await flushPromises()

    expect(wrapper.findComponent({ name: 'TabStrip' }).exists()).toBe(false)
  })

  it('restores the open tabs and active note from localStorage on remount', async () => {
    vi.mocked(getNotes).mockResolvedValue([
      { id: 10, path: 'welcome.md', title: 'Welcome Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
      { id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null, updated_at: '2026-07-27T00:00:00Z' },
    ])
    localStorage.setItem('jotter-open-tabs:1', JSON.stringify({ openNoteIds: [10, 11], activeNoteId: 11 }))
    vi.mocked(getNote).mockResolvedValueOnce({
      id: 11, path: 'second.md', title: 'Second Note', frontmatter: null, sort_position: null,
      updated_at: '2026-07-27T00:00:00Z', content: '# Second', backlinks: [],
    })

    const wrapper = mount(App)
    await flushPromises()

    const tabs = wrapper.findComponent({ name: 'TabStrip' }).props('tabs')
    expect(tabs.map((t: { id: number }) => t.id)).toEqual([10, 11])
    expect(wrapper.findComponent({ name: 'TabStrip' }).props('activeId')).toBe(11)
  })
})

describe('App before sign-in', () => {
  const signedIn = { subject_id: '1', email: 'admin@example.com', name: 'Admin', is_admin: true, locale: 'pt-BR' }

  it('renders nothing of the app while the session is still being checked', async () => {
    let resolveMe: (user: null) => void = () => {}
    vi.mocked(getMe).mockReturnValueOnce(new Promise((resolve) => { resolveMe = resolve }))

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.find('[data-testid="app-shell"]').exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'Sidebar' }).exists()).toBe(false)
    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="app-auth-pending"]').exists()).toBe(true)

    resolveMe(null)
    await flushPromises()
    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(true)
  })

  it('shows only the sign-in screen and fetches no app data when signed out', async () => {
    vi.mocked(getMe).mockResolvedValueOnce(null)
    vi.mocked(getWorkspaces).mockClear()
    vi.mocked(getNotes).mockClear()
    vi.mocked(getNotifications).mockClear()

    const wrapper = mount(App)
    await flushPromises()

    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-shell"]').exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'Sidebar' }).exists()).toBe(false)
    expect(wrapper.findComponent({ name: 'CommandPalette' }).exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Welcome Note')
    expect(getWorkspaces).not.toHaveBeenCalled()
    expect(getNotes).not.toHaveBeenCalled()
    expect(getNotifications).not.toHaveBeenCalled()
  })

  it('renders and loads the app only after a successful sign-in', async () => {
    vi.mocked(getMe).mockResolvedValueOnce(null)
    vi.mocked(getWorkspaces).mockClear()

    const wrapper = mount(App)
    await flushPromises()
    wrapper.findComponent({ name: 'LoginModal' }).vm.$emit('login-success', signedIn)
    await flushPromises()

    expect(wrapper.find('[data-testid="app-shell"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(false)
    expect(getWorkspaces).toHaveBeenCalled()
  })

  it('removes the app from the page on logout', async () => {
    const wrapper = mount(App)
    await flushPromises()
    expect(wrapper.find('[data-testid="app-shell"]').exists()).toBe(true)

    await wrapper.findComponent({ name: 'CommandPalette' }).vm.$emit('logout')
    await flushPromises()

    expect(logout).toHaveBeenCalled()
    expect(wrapper.find('[data-testid="app-shell"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(true)
  })

  it('covers the app with the sign-in screen and makes it inert when the session expires', async () => {
    vi.mocked(setUnauthenticatedHandler).mockClear()
    const wrapper = mount(App)
    await flushPromises()

    const onUnauthenticated = vi.mocked(setUnauthenticatedHandler).mock.calls[0][0]
    onUnauthenticated()
    await flushPromises()

    expect(wrapper.find('[data-testid="login-heading"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="app-shell"]').attributes('inert')).toBeDefined()
  })
})

describe('App page routes (#480)', () => {
  const TestPage = {
    components: { PageLayout },
    template: '<PageLayout title="Test page"><p data-testid="test-page-body">Page body</p></PageLayout>',
  }

  beforeEach(() => {
    window.history.replaceState({}, '', '/')
    withTestPageRoutes([{ path: '/settings/test', name: 'test-page', component: TestPage, meta: { page: true } }])
    vi.mocked(updateNote).mockReset()
  })

  async function mountWithOpenNote() {
    const wrapper = mount(App, { attachTo: document.body })
    await flushPromises()
    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('select-note', 10)
    await flushPromises()
    return wrapper
  }

  it('hides the workspace and the pane drawers under a page and keeps the editor mounted', async () => {
    const wrapper = await mountWithOpenNote()
    await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Typed before the page')

    await currentTestRouter().push('/settings/test')
    await flushPromises()

    expect(wrapper.find('[data-testid="test-page-body"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="workspace-view"]').element as HTMLElement).style.display).toBe('none')
    expect(document.getElementById('app-right-drawer-primary')?.hidden).toBe(true)
    expect(document.getElementById('app-right-drawer-secondary')?.hidden).toBe(true)
    const textarea = wrapper.find('[data-testid="markdown-textarea"]')
    expect(textarea.exists()).toBe(true)
    expect((textarea.element as HTMLTextAreaElement).value).toBe('# Typed before the page')
    wrapper.unmount()
  })

  it('keeps the typed text across browser back and forward', async () => {
    const wrapper = await mountWithOpenNote()
    await wrapper.find('[data-testid="markdown-textarea"]').setValue('# Still here')
    const router = currentTestRouter()

    await router.push('/settings/test')
    await flushPromises()
    router.back()
    await new Promise(resolve => window.addEventListener('popstate', resolve, { once: true }))
    await flushPromises()

    expect(router.currentRoute.value.name).toBe('workspace')
    expect((wrapper.find('[data-testid="workspace-view"]').element as HTMLElement).style.display).toBe('')
    expect(document.getElementById('app-right-drawer-primary')?.hidden).toBe(false)
    expect((wrapper.find('[data-testid="markdown-textarea"]').element as HTMLTextAreaElement).value).toBe('# Still here')
    expect(wrapper.find('[data-testid="test-page-body"]').exists()).toBe(false)

    router.forward()
    await new Promise(resolve => window.addEventListener('popstate', resolve, { once: true }))
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('test-page')
    wrapper.unmount()
  })

  it('returns to the workspace when a note is picked in the sidebar while a page is open', async () => {
    const wrapper = await mountWithOpenNote()
    await currentTestRouter().push('/settings/test')
    await flushPromises()

    await wrapper.findComponent({ name: 'Sidebar' }).vm.$emit('select-note', 10)
    await flushPromises()

    expect(currentTestRouter().currentRoute.value.name).toBe('workspace')
    expect(wrapper.find('[data-testid="test-page-body"]').exists()).toBe(false)
    expect(wrapper.find('[data-pane-id="primary"]').attributes('data-active-note-id')).toBe('10')
    wrapper.unmount()
  })

  it('shows an already-active view instead of toggling it off when coming back from a page', async () => {
    const wrapper = await mountWithOpenNote()
    const sidebar = wrapper.findComponent({ name: 'Sidebar' })
    await sidebar.vm.$emit('toggle-trash')
    await flushPromises()
    expect(wrapper.findComponent({ name: 'TrashPanel' }).exists()).toBe(true)

    await currentTestRouter().push('/settings/test')
    await flushPromises()
    await sidebar.vm.$emit('toggle-trash')
    await flushPromises()

    expect(currentTestRouter().currentRoute.value.name).toBe('workspace')
    expect(wrapper.findComponent({ name: 'TrashPanel' }).exists()).toBe(true)
    wrapper.unmount()
  })

  it('ignores the split-screen shortcut under a page', async () => {
    const wrapper = await mountWithOpenNote()
    await currentTestRouter().push('/settings/test')
    await flushPromises()

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, altKey: true }))
    await flushPromises()
    await currentTestRouter().push('/')
    await flushPromises()

    expect(wrapper.find('[data-pane-id="secondary"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('sends unknown client paths back to the workspace, keeping the query', async () => {
    window.history.replaceState({}, '', '/workspaces/1/nothing-here?from=old-link')
    const wrapper = mount(App)
    await flushPromises()

    expect(currentTestRouter().currentRoute.value.path).toBe('/')
    expect(currentTestRouter().currentRoute.value.query).toEqual({ from: 'old-link' })
    wrapper.unmount()
  })
})
