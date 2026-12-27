import { describe, expect, it } from 'vitest'
import { centerOn, clampZoom, fitView, initialView, revealShift, stepZoom, zoomAt } from './viewport'

describe('zoom', () => {
  it('stays between 25 % and 200 %', () => {
    expect(clampZoom(0.1)).toBe(0.25)
    expect(clampZoom(3)).toBe(2)
  })

  it('steps in 25 % marks and snaps from in between', () => {
    expect(stepZoom(1, 1)).toBe(1.25)
    expect(stepZoom(1, -1)).toBe(0.75)
    expect(stepZoom(1.1, 1)).toBe(1.25)
    expect(stepZoom(1.1, -1)).toBe(1)
    expect(stepZoom(2, 1)).toBe(2)
    expect(stepZoom(0.25, -1)).toBe(0.25)
  })

  it('keeps the point under the pointer in place', () => {
    const view = { x: 100, y: 50, z: 1 }
    const next = zoomAt(view, 2, 300, 250)
    expect(next).toEqual({ x: -100, y: -150, z: 2 })
    expect((300 - next.x) / next.z).toBe((300 - view.x) / view.z)
  })
})

describe('fit', () => {
  it('centres the whole chain and never enlarges it', () => {
    expect(fitView({ w: 400, h: 300 }, { w: 1000, h: 800 })).toEqual({ x: 300, y: 250, z: 1 })
    const wide = fitView({ w: 1600, h: 500 }, { w: 1048, h: 800 })
    expect(wide.z).toBe(0.625)
    expect(wide.x).toBe(24)
  })

  it('stops at 60 % and starts a taller chain at the top', () => {
    expect(fitView({ w: 1000, h: 4000 }, { w: 1000, h: 800 })).toEqual({ x: 200, y: 24, z: 0.6 })
  })

  it('opens top centre, fitted to the width but not below 50 %', () => {
    expect(initialView({ w: 400, h: 3000 }, { w: 1000, h: 800 })).toEqual({ x: 300, y: 0, z: 1 })
    expect(initialView({ w: 1600, h: 900 }, { w: 1200, h: 800 })).toEqual({ x: 0, y: 0, z: 0.75 })
    expect(initialView({ w: 4000, h: 900 }, { w: 1000, h: 800 })).toEqual({ x: -500, y: 0, z: 0.5 })
  })

  it('centres a chain point for the minimap', () => {
    expect(centerOn({ x: 0, y: 0, z: 0.5 }, 400, 200, { w: 1000, h: 800 })).toEqual({ x: 300, y: 300, z: 0.5 })
  })
})

describe('reveal', () => {
  const area = { left: 0, top: 0, right: 600, bottom: 800 }

  it('does not move a card that is visible', () => {
    expect(revealShift({ left: 100, top: 100, right: 440, bottom: 200 }, area)).toEqual({ dx: 0, dy: 0 })
  })

  it('moves a card under the panel left just far enough', () => {
    expect(revealShift({ left: 400, top: 100, right: 740, bottom: 200 }, area)).toEqual({ dx: -140, dy: 0 })
  })

  it('keeps the left edge when the card is wider than the area', () => {
    expect(revealShift({ left: 100, top: 0, right: 900, bottom: 10 }, { ...area, right: 500 })).toEqual({ dx: -100, dy: 0 })
  })
})
