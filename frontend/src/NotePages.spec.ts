import { flushPromises, mount } from '@vue/test-utils'
import axe from 'axe-core'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockConfirm } from './testing/confirm'
import { defineComponent, h, ref } from 'vue'
import { RouterView } from 'vue-router'
import { WORKSPACE_BRIDGE_KEY, type WorkspaceBridge } from './composables/workspaceBridge'
import type { NoteRevisionComparison } from './services/types'
import { currentTestRouter, PAGE_LOAD_WAIT } from './testing/router'

const getNote = vi.fn()
const getNoteRevisions = vi.fn()
const getNoteRevision = vi.fn()
const compareNoteRevisions = vi.fn()
const restoreNoteRevision = vi.fn()
const getWorkspaces = vi.fn()
const importWorkspaceArchive = vi.fn()

vi.mock('./services/api', () => ({
  getNote: (...args: unknown[]) => getNote(...args),
  getNoteRevisions: (...args: unknown[]) => getNoteRevisions(...args),
  getNoteRevision: (...args: unknown[]) => getNoteRevision(...args),
  compareNoteRevisions: (...args: unknown[]) => compareNoteRevisions(...args),
  restoreNoteRevision: (...args: unknown[]) => restoreNoteRevision(...args),
  getWorkspaces: (...args: unknown[]) => getWorkspaces(...args),
  importWorkspaceArchive: (...args: unknown[]) => importWorkspaceArchive(...args),
}))

const revisions = [
  { id: 2, note_id: 7, content_hash: 'abc123def456', actor_id: null, created_at: '2026-07-02T00:00:00Z' },
  { id: 1, note_id: 7, content_hash: '789xyz000111', actor_id: null, created_at: '2026-07-01T00:00:00Z' },
]

const comparison: NoteRevisionComparison = {
  from: revisions[1],
  to: { ...revisions[0], id: null, created_at: null },
  changed: true,
  lines: [
    { type: 'context', from_line: 1, to_line: 1, text: 'same' },
    { type: 'removed', from_line: 2, to_line: null, text: 'old' },
    { type: 'added', from_line: null, to_line: 2, text: 'new' },
  ],
}

const Root = defineComponent({ render: () => h(RouterView) })

function makeBridge(overrides: Partial<WorkspaceBridge> = {}): WorkspaceBridge {
  return {
    activeWorkspaceId: ref(3),
    waitForPendingSaves: vi.fn().mockResolvedValue(undefined),
    refreshNotes: vi.fn().mockResolvedValue(undefined),
    revisionRestored: vi.fn().mockResolvedValue(undefined),
    ...overrides,
  }
}

async function mountAt(url: string, bridge = makeBridge()) {
  window.history.replaceState({}, '', url)
  const wrapper = mount(Root, {
    attachTo: document.body,
    global: { provide: { [WORKSPACE_BRIDGE_KEY as symbol]: bridge } },
  })
  const router = currentTestRouter()
  await router.isReady()
  await vi.waitFor(() => expect(router.currentRoute.value.matched.length).toBeGreaterThan(0), PAGE_LOAD_WAIT)
  await vi.waitFor(() => expect(wrapper.find('[data-testid="page-layout"]').exists()).toBe(true), PAGE_LOAD_WAIT)
  await flushPromises()
  return { wrapper, router, bridge }
}

async function axeSerious(element: Element) {
  const results = await axe.run(element, { rules: { 'color-contrast': { enabled: false } } })
  return results.violations.filter(v => ['serious', 'critical'].includes(v.impact || ''))
}

beforeEach(() => {
  vi.clearAllMocks()
  getNote.mockResolvedValue({ id: 7, title: 'Roadmap', content: '# Roadmap\n', path: 'roadmap.md' })
  getNoteRevisions.mockResolvedValue(revisions)
  getNoteRevision.mockResolvedValue({ ...revisions[0], workspace_id: 3, content: '# Old content' })
  compareNoteRevisions.mockResolvedValue(comparison)
  restoreNoteRevision.mockResolvedValue({})
  getWorkspaces.mockResolvedValue([{ id: 3, name: 'Team notes', slug: 'team' }])
  importWorkspaceArchive.mockResolvedValue({ status: 'ok', extracted_count: 4, skipped_count: 1, errors: [] })
})

afterEach(() => {
  document.body.innerHTML = ''
  window.history.replaceState({}, '', '/')
})

describe('Version history page (#483)', () => {
  it('waits for pending saves, then shows the note and its revisions as buttons', async () => {
    let releaseSaves: () => void = () => {}
    const bridge = makeBridge({ waitForPendingSaves: vi.fn(() => new Promise<void>(resolve => { releaseSaves = resolve })) })
    const { wrapper, router } = await mountAt('/workspaces/3/notes/7/history', bridge)

    expect(router.currentRoute.value.name).toBe('note-history')
    expect(getNoteRevisions).not.toHaveBeenCalled()
    releaseSaves()
    await flushPromises()

    expect(getNote).toHaveBeenCalledWith(3, 7)
    expect(getNoteRevisions).toHaveBeenCalledWith(3, 7)
    expect(wrapper.get('[data-testid="page-title"]').text()).toBe('Version History')
    expect(wrapper.get('[data-testid="page-description"]').text()).toBe('Roadmap')
    const items = wrapper.findAll('[data-testid="revision-item"]')
    expect(items).toHaveLength(2)
    expect(items[0].element.tagName).toBe('BUTTON')
    expect(document.title).toContain('Version History')
    wrapper.unmount()
  })

  it('previews a revision and fills "Compare from" as soon as the list loads', async () => {
    const { wrapper } = await mountAt('/workspaces/3/notes/7/history')

    await wrapper.get('[data-testid="history-mode-compare"]').trigger('click')
    expect((wrapper.get('[data-testid="revision-compare-from"]').element as HTMLSelectElement).value).toBe('2')

    await wrapper.get('[data-testid="history-mode-content"]').trigger('click')
    await wrapper.findAll('[data-testid="revision-item"]')[1].trigger('click')
    await flushPromises()
    expect(getNoteRevision).toHaveBeenCalledWith(3, 7, 1)
    expect(wrapper.get('[data-testid="revision-preview"]').text()).toBe('# Old content')
    expect(wrapper.findAll('[data-testid="revision-item"]')[1].attributes('aria-pressed')).toBe('true')

    await wrapper.get('[data-testid="history-mode-compare"]').trigger('click')
    expect((wrapper.get('[data-testid="revision-compare-from"]').element as HTMLSelectElement).value).toBe('1')
    wrapper.unmount()
  })

  it('compares two versions in the same detail area and labels added and removed lines', async () => {
    const { wrapper } = await mountAt('/workspaces/3/notes/7/history')

    await wrapper.get('[data-testid="history-mode-compare"]').trigger('click')
    await wrapper.get('[data-testid="revision-compare-from"]').setValue('1')
    await wrapper.get('[data-testid="revision-compare-btn"]').trigger('submit')
    await flushPromises()

    expect(compareNoteRevisions).toHaveBeenCalledWith(3, 7, 1, 'current')
    const diff = wrapper.get('[data-testid="revision-diff"]')
    expect(diff.findAll('[data-diff-type="added"]')).toHaveLength(1)
    expect(diff.get('[data-diff-type="removed"]').text()).toContain('Removed:')
    expect(wrapper.find('[data-testid="revision-preview"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('restores after confirmation and hands back to the workspace', async () => {
    const confirmSpy = mockConfirm().mockReturnValue(true)
    const { wrapper, bridge } = await mountAt('/workspaces/3/notes/7/history')

    await wrapper.findAll('[data-testid="revision-item"]')[0].trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="revision-restore-btn"]').trigger('click')
    await flushPromises()

    expect(restoreNoteRevision).toHaveBeenCalledWith(3, 7, 2)
    expect(bridge.revisionRestored).toHaveBeenCalledWith(3, 7)
    confirmSpy.mockRestore()
    wrapper.unmount()
  })

  it('does not restore when the confirmation is declined, and shows a restore failure on the page', async () => {
    const confirmSpy = mockConfirm().mockReturnValueOnce(false).mockReturnValueOnce(true)
    restoreNoteRevision.mockRejectedValueOnce({ response: { data: { message: 'Locked' } } })
    const { wrapper, bridge } = await mountAt('/workspaces/3/notes/7/history')

    await wrapper.findAll('[data-testid="revision-item"]')[0].trigger('click')
    await flushPromises()
    await wrapper.get('[data-testid="revision-restore-btn"]').trigger('click')
    expect(restoreNoteRevision).not.toHaveBeenCalled()

    await wrapper.get('[data-testid="revision-restore-btn"]').trigger('click')
    await flushPromises()
    expect(bridge.revisionRestored).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="history-error"]').text()).toContain('Locked')
    confirmSpy.mockRestore()
    wrapper.unmount()
  })

  it('shows the empty state and a load error', async () => {
    getNoteRevisions.mockResolvedValueOnce([])
    let mounted = await mountAt('/workspaces/3/notes/7/history')
    expect(mounted.wrapper.find('[data-testid="history-empty"]').exists()).toBe(true)
    mounted.wrapper.unmount()

    getNote.mockRejectedValueOnce({ response: { data: { message: 'Not found' } } })
    mounted = await mountAt('/workspaces/3/notes/7/history')
    expect(mounted.wrapper.get('[data-testid="history-error"]').text()).toContain('Not found')
    mounted.wrapper.unmount()
  })

  it('has no serious or critical structural accessibility violations', async () => {
    const { wrapper } = await mountAt('/workspaces/3/notes/7/history')
    await wrapper.findAll('[data-testid="revision-item"]')[0].trigger('click')
    await flushPromises()
    expect(await axeSerious(wrapper.element)).toEqual([])
    wrapper.unmount()
  })
})

describe('Import page (#483)', () => {
  function chooseFile(wrapper: Awaited<ReturnType<typeof mountAt>>['wrapper'], name = 'notes.zip') {
    const input = wrapper.get('[data-testid="import-file-input"]')
    const file = new File(['zip'], name, { type: 'application/zip' })
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
    return input.trigger('change').then(() => file)
  }

  it('names the workspace and labels every field', async () => {
    const { wrapper, router } = await mountAt('/workspaces/3/import')

    expect(router.currentRoute.value.name).toBe('workspace-import')
    expect(wrapper.get('[data-testid="page-title"]').text()).toBe('Import')
    expect(wrapper.get('[data-testid="page-description"]').text()).toBe('Team notes')
    for (const id of ['import-file', 'import-source']) {
      expect(wrapper.find(`label[for="${id}"]`).exists()).toBe(true)
    }
    expect(wrapper.get('[data-testid="import-submit-btn"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('warns clearly before overwriting', async () => {
    const { wrapper } = await mountAt('/workspaces/3/import')

    expect(wrapper.get('[data-testid="import-overwrite-help"]').text()).toContain('kept and skipped')
    await wrapper.get('[data-testid="import-overwrite-checkbox"]').setValue(true)
    expect(wrapper.get('[data-testid="import-overwrite-help"]').text()).toContain('will be replaced')
    wrapper.unmount()
  })

  it('shows the sending state, then the result on the page, and refreshes the open workspace', async () => {
    let finish: (value: unknown) => void = () => {}
    importWorkspaceArchive.mockReturnValueOnce(new Promise(resolve => { finish = resolve }))
    const { wrapper, bridge } = await mountAt('/workspaces/3/import')

    const file = await chooseFile(wrapper)
    await wrapper.get('[data-testid="import-source-select"]').setValue('obsidian')
    await wrapper.get('[data-testid="import-overwrite-checkbox"]').setValue(true)
    await wrapper.get('[data-testid="import-form"]').trigger('submit')

    expect(importWorkspaceArchive).toHaveBeenCalledWith(3, file, true, 'obsidian')
    expect(wrapper.get('[data-testid="import-submit-btn"]').text()).toBe('Importing…')
    expect(wrapper.find('[data-testid="import-sending"]').exists()).toBe(true)

    finish({ status: 'ok', extracted_count: 4, skipped_count: 1, errors: ['Disallowed file type: run.exe'] })
    await flushPromises()

    expect(bridge.refreshNotes).toHaveBeenCalled()
    const resultBox = wrapper.get('[data-testid="import-result"]')
    expect(resultBox.text()).toContain('4 note(s) imported')
    expect(wrapper.get('[data-testid="import-result-errors"]').text()).toContain('run.exe')

    await wrapper.get('[data-testid="import-another"]').trigger('click')
    expect(wrapper.find('[data-testid="import-form"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('keeps the form and shows the error when the import fails; another workspace is not refreshed', async () => {
    importWorkspaceArchive.mockRejectedValueOnce({ response: { data: { message: 'Archive too large' } } })
    const bridge = makeBridge({ activeWorkspaceId: ref(9) })
    const { wrapper } = await mountAt('/workspaces/3/import', bridge)

    await chooseFile(wrapper)
    await wrapper.get('[data-testid="import-form"]').trigger('submit')
    await flushPromises()

    expect(wrapper.get('[data-testid="import-error"]').text()).toContain('Archive too large')
    expect(wrapper.find('[data-testid="import-form"]').exists()).toBe(true)
    expect(bridge.refreshNotes).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('returns to the notes from the result', async () => {
    const { wrapper, router } = await mountAt('/workspaces/3/import')
    await chooseFile(wrapper)
    await wrapper.get('[data-testid="import-form"]').trigger('submit')
    await flushPromises()

    await wrapper.get('[data-testid="import-done"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('workspace')
    wrapper.unmount()
  })

  it('has no serious or critical structural accessibility violations', async () => {
    const { wrapper } = await mountAt('/workspaces/3/import')
    expect(await axeSerious(wrapper.element)).toEqual([])
    wrapper.unmount()
  })
})
