import { imageUrl, srcSet } from './images'
import { STAGE_WIDTH, stepIndex, type LightboxData, type LightboxHandle } from './lightbox'

export const SLIDE_MS = 5000
export const CONTROLS_MS = 3000
const TICK_MS = 100

export type SlideshowIntent = 'end' | 'prev' | 'next' | 'toggle' | 'favorite' | null

/** On a focused button Space is that button's own click; held ctrl/meta/alt leaves the key to the browser. */
export function slideshowIntent(key: string, modified = false, onButton = false): SlideshowIntent {
  if (modified) return null
  if (key === 'Escape') return 'end'
  if (key === 'ArrowLeft') return 'prev'
  if (key === 'ArrowRight') return 'next'
  if (key === ' ') return onButton ? null : 'toggle'
  if (key === 'f' || key === 'F') return 'favorite'

  return null
}

export type SwipeIntent = 'prev' | 'next' | null

/** Horizontal enough to be a swipe; anything steeper is a scroll. */
export function swipeIntent(dx: number, dy: number, min = 48): SwipeIntent {
  if (Math.abs(dx) < min || Math.abs(dx) < Math.abs(dy) * 1.5) return null

  return dx < 0 ? 'next' : 'prev'
}

export function advance(elapsed: number): { elapsed: number; step: boolean } {
  const next = elapsed + TICK_MS

  return next >= SLIDE_MS ? { elapsed: 0, step: true } : { elapsed: next, step: false }
}

export function percentOf(elapsed: number): number {
  return Math.round((elapsed / SLIDE_MS) * 100)
}

const PAUSE_ICON = 'M7 5h3.5v14H7zM13.5 5H17v14h-3.5z'
const PLAY_ICON = 'M8 5v14l11-7z'

export function initSlideshow({ assets, apiBase, imageBase, gate }: LightboxData, lightbox: LightboxHandle | null, title: string): void {
  const root = document.getElementById('slideshow')
  if (!root || !lightbox || assets.length === 0) return

  const layers = Array.from(root.querySelectorAll<HTMLImageElement>('[data-ss-img]'))
  const pos = root.querySelector<HTMLElement>('[data-ss-pos]')
  const progress = root.querySelector<HTMLElement>('[data-ss-progress]')
  const fill = root.querySelector<HTMLElement>('[data-ss-fill]')
  const toggleIcon = root.querySelector<SVGPathElement>('[data-ss-toggle] path')
  const toggleBtn = root.querySelector<HTMLButtonElement>('[data-ss-toggle]')
  const favBtn = root.querySelector<HTMLButtonElement>('[data-ss-favorite]')
  if (layers.length !== 2 || !pos || !progress || !fill || !toggleIcon || !toggleBtn) return

  let running = false
  let index = 0
  let front = 0
  let elapsed = 0
  let playing = true
  let interval: ReturnType<typeof setInterval> | undefined
  let hideTimer: ReturnType<typeof setTimeout> | undefined
  let onEnd: ((index: number) => void) | null = null
  let entered = false
  let swallow = false
  let swipeFrom: { x: number; y: number } | null = null

  const renderFavorite = (): void => {
    if (!favBtn) return

    const on = lightbox.isFavorite(index)
    favBtn.classList.toggle('on', on)
    favBtn.setAttribute('aria-pressed', String(on))
  }

  const renderProgress = (): void => {
    const percent = percentOf(elapsed)
    fill.style.width = `${percent}%`
    progress.setAttribute('aria-valuenow', String(percent))
  }

  const renderToggle = (): void => {
    toggleIcon.setAttribute('d', playing ? PAUSE_ICON : PLAY_ICON)
    toggleBtn.setAttribute('aria-label', playing ? 'Pause' : 'Abspielen')
  }

  const preload = (): void => {
    const next = assets[stepIndex(index, 1, assets.length)]
    const image = new Image()
    image.sizes = '100vw'
    image.srcset = srcSet(apiBase, imageBase, next.key, 'jpeg', gate)
    image.src = imageUrl(apiBase, imageBase, next.key, STAGE_WIDTH, 'jpeg', gate)
  }

  const show = (): void => {
    const asset = assets[index]
    const incoming = layers[1 - front]

    incoming.srcset = srcSet(apiBase, imageBase, asset.key, 'jpeg', gate)
    incoming.src = imageUrl(apiBase, imageBase, asset.key, STAGE_WIDTH, 'jpeg', gate)
    incoming.classList.add('on')
    layers[front].classList.remove('on')
    front = 1 - front

    pos.textContent = `${title} · Bild ${index + 1} von ${assets.length}`
    renderFavorite()
    renderProgress()
    preload()
  }

  const go = (by: number): void => {
    index = stepIndex(index, by, assets.length)
    elapsed = 0
    show()
  }

  const setPlaying = (value: boolean): void => {
    playing = value
    renderToggle()
  }

  const reveal = (): void => {
    root.classList.remove('idle')
    clearTimeout(hideTimer)
    hideTimer = setTimeout(() => root.classList.add('idle'), CONTROLS_MS)
  }

  const favorite = (): void => {
    if (favBtn) lightbox.toggleFavorite(index)
  }

  const trapFocus = (event: KeyboardEvent): void => {
    const items = Array.from(root.querySelectorAll<HTMLElement>('button'))
    const first = items[0]
    const last = items[items.length - 1]
    const active = document.activeElement

    if (!root.contains(active) || (event.shiftKey && (active === first || active === root))) {
      event.preventDefault()
      last.focus()
    } else if (!event.shiftKey && active === last) {
      event.preventDefault()
      first.focus()
    }
  }

  const onKey = (event: KeyboardEvent): void => {
    reveal()

    if (event.key === 'Tab') return trapFocus(event)

    const onButton = (event.target as Element | null)?.closest?.('button') != null
    const intent = slideshowIntent(event.key, event.ctrlKey || event.metaKey || event.altKey, onButton)
    if (!intent) return

    event.preventDefault()

    if (intent === 'end') end()
    if (intent === 'prev') go(-1)
    if (intent === 'next') go(1)
    if (intent === 'toggle') setPlaying(!playing)
    if (intent === 'favorite') favorite()
  }

  // The browser takes Escape for itself while fullscreen; leaving that way ends the show.
  const onFullscreen = (): void => {
    if (document.fullscreenElement === root) entered = true
    else if (entered) end()
  }

  const end = (): void => {
    if (!running) return

    running = false
    clearInterval(interval)
    clearTimeout(hideTimer)
    document.removeEventListener('keydown', onKey)
    document.removeEventListener('fullscreenchange', onFullscreen)
    entered = false
    root.hidden = true
    document.body.style.overflow = ''
    if (document.fullscreenElement) void document.exitFullscreen?.()?.catch(() => {})

    const done = onEnd
    onEnd = null
    done?.(index)
  }

  const start = (at: number, after: (index: number) => void): void => {
    if (running) return

    running = true
    index = at
    elapsed = 0
    onEnd = after
    layers.forEach((layer) => layer.classList.remove('on'))
    setPlaying(true)
    show()
    document.body.style.overflow = 'hidden'
    root.hidden = false
    root.classList.remove('idle')
    root.focus()
    reveal()
    document.addEventListener('keydown', onKey)
    document.addEventListener('fullscreenchange', onFullscreen)
    void root.requestFullscreen?.()?.catch(() => {})

    interval = setInterval(() => {
      if (!playing) return

      const tick = advance(elapsed)
      elapsed = tick.elapsed
      if (tick.step) go(1)
      else renderProgress()
    }, TICK_MS)
  }

  const focusTile = (at: number): void => {
    const tile = document.querySelector<HTMLElement>(`.tile[data-lb-open][data-index="${at}"]`)
    tile?.scrollIntoView({ block: 'center' })
    tile?.focus({ preventScroll: true })
  }

  // A tap on hidden controls only wakes them; the click that follows must not land on one.
  root.addEventListener('pointerdown', (event) => {
    swallow = root.classList.contains('idle')
    swipeFrom = event.pointerType === 'touch' ? { x: event.clientX, y: event.clientY } : null
    reveal()
  }, true)

  root.addEventListener('pointerup', (event) => {
    if (!swipeFrom) return

    const intent = swipeIntent(event.clientX - swipeFrom.x, event.clientY - swipeFrom.y)
    swipeFrom = null

    if (intent) go(intent === 'next' ? 1 : -1)
  })

  root.addEventListener('pointercancel', () => (swipeFrom = null))
  root.addEventListener('pointermove', reveal)

  root.addEventListener('click', (event) => {
    if (!swallow) return

    swallow = false
    event.stopPropagation()
    event.preventDefault()
  }, true)

  root.querySelector('[data-ss-end]')?.addEventListener('click', end)
  root.querySelector('[data-ss-prev]')?.addEventListener('click', () => go(-1))
  root.querySelector('[data-ss-next]')?.addEventListener('click', () => go(1))
  toggleBtn.addEventListener('click', () => setPlaying(!playing))
  favBtn?.addEventListener('click', favorite)
  lightbox.onFavorites(renderFavorite)

  document.querySelectorAll('[data-slideshow-start]').forEach((btn) => btn.addEventListener('click', () => start(0, focusTile)))

  document.querySelector('[data-lb-slideshow]')?.addEventListener('click', () => {
    const at = lightbox.index()
    lightbox.close()
    start(at, (last) => lightbox.open(last))
  })
}
