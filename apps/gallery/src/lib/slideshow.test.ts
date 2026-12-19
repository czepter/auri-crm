import { describe, expect, it } from 'vitest'
import { advance, percentOf, slideshowIntent, SLIDE_MS } from './slideshow'
import { swipeIntent } from './lightbox'

describe('slideshowIntent', () => {
  it('maps the slideshow keys', () => {
    expect(slideshowIntent('Escape')).toBe('end')
    expect(slideshowIntent('ArrowLeft')).toBe('prev')
    expect(slideshowIntent('ArrowRight')).toBe('next')
    expect(slideshowIntent(' ')).toBe('toggle')
    expect(slideshowIntent('f')).toBe('favorite')
    expect(slideshowIntent('F')).toBe('favorite')
  })

  it('leaves Space to a focused button', () => {
    expect(slideshowIntent(' ', false, true)).toBeNull()
    expect(slideshowIntent('ArrowRight', false, true)).toBe('next')
  })

  it('ignores held modifiers and other keys', () => {
    expect(slideshowIntent('f', true)).toBeNull()
    expect(slideshowIntent('a')).toBeNull()
  })
})

describe('swipeIntent', () => {
  it('steps on a clear horizontal swipe', () => {
    expect(swipeIntent(-80, 4)).toBe('next')
    expect(swipeIntent(80, 4)).toBe('prev')
  })

  it('ignores short and steep moves', () => {
    expect(swipeIntent(20, 0)).toBeNull()
    expect(swipeIntent(60, 60)).toBeNull()
  })
})

describe('advance', () => {
  it('counts up without stepping', () => {
    expect(advance(0)).toEqual({ elapsed: 100, step: false })
  })

  it('steps and restarts when the slide time is reached', () => {
    expect(advance(SLIDE_MS - 100)).toEqual({ elapsed: 0, step: true })
  })
})

describe('percentOf', () => {
  it('is the share of the slide time gone', () => {
    expect(percentOf(0)).toBe(0)
    expect(percentOf(SLIDE_MS / 2)).toBe(50)
  })
})
