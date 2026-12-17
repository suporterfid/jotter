import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import NoteReviewPanel from './components/NoteReviewPanel.vue'
import type { NoteReviewSummary } from './services/types'

const getNoteReview = vi.fn()
vi.mock('./services/api', () => ({
  getNoteReview: (...args: unknown[]) => getNoteReview(...args),
  assignNoteReviewer: vi.fn(),
  submitNoteReview: vi.fn(),
  approveNoteReview: vi.fn(),
  requestNoteChanges: vi.fn(),
}))

function summary(state: NoteReviewSummary['state']): NoteReviewSummary {
  return {
    state, stale: false, reviewer: null, submitted_at: null, approved_at: null,
    can_assign: false, can_submit: true, can_approve: false, can_request_changes: false,
  } as NoteReviewSummary
}

describe('NoteReviewPanel', () => {
  it('keeps the review of the current note when an older request answers last', async () => {
    let answerOld: (value: NoteReviewSummary) => void = () => {}
    getNoteReview
      .mockImplementationOnce(() => new Promise(resolve => { answerOld = resolve }))
      .mockResolvedValueOnce(summary('draft'))
    const wrapper = mount(NoteReviewPanel, { props: { workspaceId: 1, noteId: 1 } })

    // The editor switches to the new note before the old note's review arrives.
    await wrapper.setProps({ noteId: 2 })
    await flushPromises()
    expect(wrapper.get('[data-testid="review-state"]').text()).toBe('Draft')

    answerOld(summary('approved'))
    await flushPromises()
    expect(getNoteReview).toHaveBeenLastCalledWith(1, 2)
    expect(wrapper.get('[data-testid="review-state"]').text()).toBe('Draft')
  })
})
