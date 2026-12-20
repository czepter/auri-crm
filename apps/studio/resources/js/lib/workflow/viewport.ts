export type View = { x: number; y: number; z: number }
export type Size = { w: number; h: number }
export type Box = { left: number; top: number; right: number; bottom: number }

export const ZOOM_MIN = 0.25
export const ZOOM_MAX = 2
const STEP = 0.25
// Below this the cards stop being readable; a larger chain scrolls instead.
const FIT_MIN = 0.6

export const clampZoom = (z: number) => Math.min(ZOOM_MAX, Math.max(ZOOM_MIN, z))

// Snaps to the next 25 % mark, so a wheel zoom to 110 % steps to 125 % or 100 %.
export function stepZoom(z: number, direction: 1 | -1): number {
  const marks = z / STEP
  const next = direction > 0 ? Math.floor(marks + 1e-6) + 1 : Math.ceil(marks - 1e-6) - 1
  return clampZoom(next * STEP)
}

export function zoomAt(view: View, z: number, px: number, py: number): View {
  const next = clampZoom(z)
  const k = next / view.z
  return { x: px - (px - view.x) * k, y: py - (py - view.y) * k, z: next }
}

export function fitView(content: Size, viewport: Size, margin = 24): View {
  const z = Math.max(FIT_MIN, Math.min(1, (viewport.w - 2 * margin) / content.w, (viewport.h - 2 * margin) / content.h))
  const y = (viewport.h - content.h * z) / 2
  return { x: (viewport.w - content.w * z) / 2, y: y < margin ? margin : y, z }
}

export function initialView(content: Size, viewport: Size): View {
  const z = Math.min(1, Math.max(0.5, viewport.w / content.w))
  return { x: (viewport.w - content.w * z) / 2, y: 0, z }
}

export function centerOn(view: View, cx: number, cy: number, viewport: Size): View {
  return { x: viewport.w / 2 - cx * view.z, y: viewport.h / 2 - cy * view.z, z: view.z }
}

// The smallest pan that brings `rect` inside `area`; the leading edge wins when it does not fit.
export function revealShift(rect: Box, area: Box): { dx: number; dy: number } {
  const axis = (start: number, end: number, min: number, max: number) => {
    if (start < min) return min - start
    if (end > max) return Math.max(max - end, min - start)
    return 0
  }
  return { dx: axis(rect.left, rect.right, area.left, area.right), dy: axis(rect.top, rect.bottom, area.top, area.bottom) }
}
