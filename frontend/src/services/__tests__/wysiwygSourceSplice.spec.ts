import { describe, expect, it } from 'vitest'
import { spliceBlocks, type BlockRange } from '../wysiwygSourceSplice'

// Three blocks with odd spacing: the text between and around them must
// survive every splice byte for byte.
const source = 'A\n\n\nB\n\nC\n'
const ranges: BlockRange[] = [
  { start: 0, end: 1 },
  { start: 4, end: 5 },
  { start: 7, end: 8 },
]

describe('spliceBlocks', () => {
  it('replaces a changed block and keeps the rest', () => {
    expect(spliceBlocks(source, ranges, { from: 1, oldTo: 2, newTo: 2 }, 'B2')).toBe('A\n\n\nB2\n\nC\n')
  })

  it('replaces a run of blocks with a different number of blocks', () => {
    expect(spliceBlocks(source, ranges, { from: 0, oldTo: 2, newTo: 1 }, 'X')).toBe('X\n\nC\n')
  })

  it('removes a middle block with the gap before it', () => {
    expect(spliceBlocks(source, ranges, { from: 1, oldTo: 2, newTo: 1 }, '')).toBe('A\n\nC\n')
  })

  it('removes the first block with the gap after it', () => {
    expect(spliceBlocks(source, ranges, { from: 0, oldTo: 1, newTo: 0 }, '')).toBe('B\n\nC\n')
  })

  it('removes the last block', () => {
    expect(spliceBlocks(source, ranges, { from: 2, oldTo: 3, newTo: 2 }, '')).toBe('A\n\n\nB\n')
  })

  it('inserts between, before and after blocks', () => {
    expect(spliceBlocks(source, ranges, { from: 1, oldTo: 1, newTo: 2 }, 'N')).toBe('A\n\nN\n\n\nB\n\nC\n')
    expect(spliceBlocks(source, ranges, { from: 0, oldTo: 0, newTo: 1 }, 'N')).toBe('N\n\nA\n\n\nB\n\nC\n')
    expect(spliceBlocks(source, ranges, { from: 3, oldTo: 3, newTo: 4 }, 'N')).toBe('A\n\n\nB\n\nC\n\nN\n')
  })

  it('fills an empty note', () => {
    expect(spliceBlocks('', [], { from: 0, oldTo: 0, newTo: 1 }, 'N')).toBe('N\n')
  })
})
