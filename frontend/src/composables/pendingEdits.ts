import type { InjectionKey } from 'vue'

/**
 * Provided by App: returns true when the editor must drop, not save, the
 * pending edits of a note it is leaving. Used when the remount means discard:
 * conflict reload and note delete (#479). Revision restore discards inside
 * the editor itself.
 */
export const DISCARD_PENDING_EDITS_KEY: InjectionKey<(noteId: number) => boolean> =
  Symbol('discardPendingEdits')
