import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import NoteEditorWysiwyg from './components/NoteEditorWysiwyg.vue'

// Opening a note in the live view must not save it reformatted. Milkdown
// writes `*` bullets and padded tables, and a note switch (setMarkdown)
// fires a change; before this fix the parent autosaved that rewrite with no
// edit (second-brain plan v3.1 §10: 8 brain files rewritten on 2026-12-17).
// These run the real Milkdown editor in jsdom.

const listener = () => new Promise((resolve) => setTimeout(resolve, 300))

const noteA = '# A\n\n- one\n- two\n'
const noteB = [
  '---',
  'title: B',
  '---',
  '# B',
  '',
  '- first',
  '- second',
  '',
  '| Tag | Group |',
  '|---|---|',
  '| `tag:dev` | Dev |',
  '| `tag:prod-core-long-name` | Core |',
  '',
].join('\n')

async function mountEditor(content: string) {
  const wrapper = mount(NoteEditorWysiwyg, { props: { content } })
  await flushPromises()
  await listener()
  return wrapper
}

describe('NoteEditorWysiwyg keeps the source when nothing was edited', () => {
  it('does not emit when a note is opened', async () => {
    const wrapper = await mountEditor(noteB)

    expect(wrapper.emitted('update:content')).toBeUndefined()
  })

  it('does not emit when switching to a note Milkdown would reformat', async () => {
    const wrapper = await mountEditor(noteA)

    await wrapper.setProps({ content: noteB })
    await listener()

    expect(wrapper.emitted('update:content')).toBeUndefined()
    expect(wrapper.find('table').exists()).toBe(true)
  })

  it('emits the edited markdown, with the front matter, after a real edit', async () => {
    const wrapper = await mountEditor(noteA)
    await wrapper.setProps({ content: noteB })
    await listener()

    const heading = wrapper.find('h1').element
    heading.textContent = 'B edited'
    heading.dispatchEvent(new Event('input', { bubbles: true }))

    // ProseMirror's DOM observer plus the listener's 200 ms debounce: under a
    // loaded full run this takes longer than one fixed wait.
    await vi.waitFor(() => expect(wrapper.emitted('update:content')?.length ?? 0).toBeGreaterThan(0), { timeout: 5000, interval: 100 })
    const emitted = wrapper.emitted('update:content') ?? []
    const last = String(emitted.at(-1)?.[0])
    expect(last.startsWith('---\ntitle: B\n---\n')).toBe(true)
    expect(last).toContain('B edited')
  }, 15000)
})
