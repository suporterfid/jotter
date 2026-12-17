import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi, beforeEach } from 'vitest'
import CoverImageDialog from './components/CoverImageDialog.vue'

vi.mock('./services/api', () => ({
  uploadAttachment: vi.fn(),
}))

import { uploadAttachment } from './services/api'

describe('CoverImageDialog', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('starts on the Upload tab', () => {
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    expect(wrapper.find('[data-testid="cover-upload-input"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="cover-url-input"]').exists()).toBe(false)
  })

  it('switches to the URL tab', async () => {
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    await wrapper.find('[data-testid="cover-url-tab-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="cover-url-input"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="cover-upload-input"]').exists()).toBe(false)
  })

  it('disables the URL tab\'s submit button for an empty input', async () => {
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    await wrapper.find('[data-testid="cover-url-tab-btn"]').trigger('click')
    const submitBtn = wrapper.find('[data-testid="cover-url-submit-btn"]')
    expect(submitBtn.attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="cover-url-input"]').setValue('https://example.com/x.jpg')
    expect(wrapper.find('[data-testid="cover-url-submit-btn"]').attributes('disabled')).toBeUndefined()
  })

  it('emits set-cover with the typed URL and does not call uploadAttachment', async () => {
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    await wrapper.find('[data-testid="cover-url-tab-btn"]').trigger('click')
    await wrapper.find('[data-testid="cover-url-input"]').setValue('https://example.com/x.jpg')
    await wrapper.find('[data-testid="cover-url-input"]').element.closest('form')!.dispatchEvent(new Event('submit'))
    expect(wrapper.emitted('set-cover')).toEqual([['https://example.com/x.jpg']])
    expect(uploadAttachment).not.toHaveBeenCalled()
  })

  it('uploads the selected file and emits set-cover with the resulting url', async () => {
    vi.mocked(uploadAttachment).mockResolvedValue({
      id: 1, workspace_id: 1, path: 'covers/x.jpg', mime: 'image/jpeg', size: 100,
      created_at: '2026-07-31T00:00:00Z', url: 'https://app/attachments/covers/x.jpg',
    })
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    const input = wrapper.find('[data-testid="cover-upload-input"]')
    const file = new File(['x'], 'x.jpg', { type: 'image/jpeg' })
    Object.defineProperty(input.element, 'files', { value: [file] })
    await input.trigger('change')
    await wrapper.vm.$nextTick()
    expect(uploadAttachment).toHaveBeenCalledWith(1, file)
    expect(wrapper.emitted('set-cover')).toEqual([['https://app/attachments/covers/x.jpg']])
  })

  it('shows the error on the dialog when the upload fails, and stays open', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    vi.mocked(uploadAttachment).mockRejectedValue({ response: { data: { message: 'File too large' } } })
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 } })
    const input = wrapper.find('[data-testid="cover-upload-input"]')
    Object.defineProperty(input.element, 'files', { value: [new File(['x'], 'x.jpg', { type: 'image/jpeg' })] })
    await input.trigger('change')
    await flushPromises()
    expect(wrapper.get('[data-testid="cover-upload-error"]').text()).toContain('File too large')
    expect(wrapper.emitted('set-cover')).toBeUndefined()
    expect(wrapper.emitted('close')).toBeUndefined()
  })

  it('is a labelled native dialog and closes on the backdrop, Esc and the close button', async () => {
    const wrapper = mount(CoverImageDialog, { props: { workspaceId: 1 }, attachTo: document.body })
    const dialog = wrapper.get('dialog')
    expect(dialog.attributes('aria-labelledby')).toBeTruthy()
    expect(document.getElementById(dialog.attributes('aria-labelledby')!)!.textContent).toBe('Set cover image')
    expect(wrapper.find('label[for]').exists()).toBe(true)

    await dialog.trigger('click')
    await dialog.trigger('keydown', { key: 'Escape' })
    await wrapper.get('[data-testid="dialog-close"]').trigger('click')
    expect(wrapper.emitted('close')).toHaveLength(3)
  })
})
