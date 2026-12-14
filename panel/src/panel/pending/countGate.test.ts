import { describe, expect, it } from 'vitest'
import { createCountGate } from './countGate'

describe('createCountGate', () => {
  it('accepts the answer of a read when nothing came after it', () => {
    const gate = createCountGate()
    const ticket = gate.begin()

    expect(gate.accepts(ticket)).toBe(true)
  })

  it('accepts only the latest of reads in flight', () => {
    const gate = createCountGate()
    const first = gate.begin()
    const second = gate.begin()

    expect(gate.accepts(first)).toBe(false)
    expect(gate.accepts(second)).toBe(true)
  })

  it('drops a read made between saving and publishing, keeping the one after', () => {
    const gate = createCountGate()

    gate.writing(true) // records.update
    gate.writing(false)
    const afterSave = gate.begin()
    gate.writing(true) // records.publish
    const answeredMeanwhile = gate.accepts(afterSave)
    gate.writing(false)
    const afterPublish = gate.begin()

    expect(answeredMeanwhile).toBe(false)
    expect(gate.accepts(afterSave)).toBe(false)
    expect(gate.accepts(afterPublish)).toBe(true)
  })

  it('holds every answer while a write runs', () => {
    const gate = createCountGate()

    gate.writing(true)
    const during = gate.begin()

    expect(gate.accepts(during)).toBe(false)

    gate.writing(false)

    expect(gate.accepts(during)).toBe(true)
  })

  it('counts writes that overlap', () => {
    const gate = createCountGate()

    gate.writing(true)
    gate.writing(true)
    gate.writing(false)
    const ticket = gate.begin()

    expect(gate.accepts(ticket)).toBe(false)

    gate.writing(false)
    gate.writing(false)

    expect(gate.accepts(ticket)).toBe(true)
  })
})
