import { remarkStringifyOptionsCtx } from '@milkdown/kit/core'
import type { Ctx } from '@milkdown/kit/ctx'
import type { Node as ProseNode } from '@milkdown/kit/prose/model'

/**
 * Keeps the live editor from rewriting a whole note when one part of it is
 * edited. Milkdown serializes the entire document on every change, and its
 * serializer normalizes formatting (padded tables, escaped characters,
 * `***` rules). Saving that output turns a one-word edit into a diff over
 * the whole file, which in a Git-backed vault is a noisy commit.
 *
 * Instead, the top-level blocks the edit did not touch keep their original
 * source text, and only the changed blocks are serialized. The result is
 * checked by parsing it back: if it does not read as the same document,
 * the caller falls back to the full serialization.
 */

/** Character offsets of one top-level block in the source markdown. */
export interface BlockRange {
  start: number
  end: number
}

/** The top-level blocks that differ: old [from, oldTo) became new [from, newTo). */
export interface ChangedBlocks {
  from: number
  oldTo: number
  newTo: number
}

/**
 * Serializer style shared by the live editor and the round-trip harness:
 * `-` bullets, the convention across Jotter notes (remark-stringify's
 * default is `*`).
 */
export function applyMarkdownStyle(ctx: Ctx): void {
  ctx.update(remarkStringifyOptionsCtx, (options) => ({ ...options, bullet: '-' as const }))
}

/** Longest common prefix and suffix of top-level children; the rest changed. */
export function changedBlocks(before: ProseNode, after: ProseNode): ChangedBlocks {
  const oldCount = before.childCount
  const newCount = after.childCount
  const shorter = Math.min(oldCount, newCount)

  let from = 0
  while (from < shorter && before.child(from).eq(after.child(from))) from++

  let same = 0
  while (same < shorter - from && before.child(oldCount - 1 - same).eq(after.child(newCount - 1 - same))) same++

  return { from, oldTo: oldCount - same, newTo: newCount - same }
}

/**
 * Replaces the source of old blocks [from, oldTo) with `inserted` (the
 * serialized new blocks, no trailing newline; '' when blocks were only
 * removed). Text outside the replaced blocks, including the blank lines
 * between them, is kept byte for byte.
 */
export function spliceBlocks(source: string, ranges: BlockRange[], change: ChangedBlocks, inserted: string): string {
  const { from, oldTo } = change
  const count = ranges.length
  const removes = oldTo > from

  if (removes && inserted !== '') {
    return source.slice(0, ranges[from].start) + inserted + source.slice(ranges[oldTo - 1].end)
  }

  if (removes) {
    if (from > 0) return source.slice(0, ranges[from - 1].end) + source.slice(ranges[oldTo - 1].end)
    if (oldTo < count) return source.slice(0, ranges[0].start) + source.slice(ranges[oldTo].start)
    return inserted
  }

  if (inserted === '') return source

  if (from > 0) {
    const at = ranges[from - 1].end
    return source.slice(0, at) + '\n\n' + inserted + source.slice(at)
  }
  if (count > 0) {
    const at = ranges[0].start
    return source.slice(0, at) + inserted + '\n\n' + source.slice(at)
  }
  return inserted + '\n'
}
