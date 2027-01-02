import { imageUrl, srcSet, type GalleryAsset } from './images'
import { dropHeldFavorite, fetchFavorites, heldFavoriteOnLoad, holdFavorite, markFavorite, type FavoriteResult } from './favorites'
import { downloadImage } from './imageDownload'
import { fetchComments, postComment, type GalleryComment } from './comments'

/**
 * G-09/G-12: wires up the lightbox markup `[galleryId].astro` renders
 * (matching mockup 10) to the grid it opens from. Astro ships no client JS
 * by default — this is the one hand-written module the gallery viewer
 * loads, no framework, matching apps/gallery's existing pattern
 * (package.json carries none).
 */
export interface LightboxData {
  assets: GalleryAsset[]
  apiBase: string
  // Already-built base path and query gate for the image bytes — see
  // images.ts. A published version and R31's draft preview address bytes
  // under different routes with different credentials; this module only
  // ever needs the result.
  imageBase: string
  gate: string
  // R31: a draft has no GalleryVersion to favorite or comment against —
  // AssetFavoriteController/AssetCommentController are both version-scoped
  // — so a draft preview wires image navigation only. The markup those two
  // features would occupy is absent from the draft page entirely
  // ([galleryId].astro), not merely hidden, so every selector below is
  // optional-chained rather than assumed present. null exactly when
  // interactive is false.
  versionPublicId: string | null
  // G-05 (#242): the view claim this page was served under, for the
  // favorites/comments calls specifically. Null for a gallery with no gate.
  pass: string | null
  /** Der Gastpass. Ohne ihn antwortet die api auf Herz und Kommentar 403. */
  guestPass: string | null
  guestName?: string | null
  requiresVerifiedEmail: boolean
  ref: string
  downloadUrl: string
  downloadPin: boolean
}

export const STAGE_WIDTH = 1600

export const FAVORITE_FAILED = 'Favorit nicht gespeichert. Versuch es noch einmal.'
export const FAVORITE_THROTTLED = 'Zu viele Anfragen. Versuch es später noch einmal.'
export const COMMENT_FAILED = 'Kommentar nicht gesendet.'
export const COMMENT_VALIDATION = 'Bitte Name und Kommentar eingeben.'
export const COMMENT_SIGNIN = 'E-Mail-Bestätigung erforderlich.'
export const COMMENT_THROTTLED = 'Zu viele Anfragen. Versuch es später noch einmal.'

export type KeyIntent = 'close' | 'prev' | 'next' | 'favorite' | null

/**
 * The comment field owns the arrows while it holds focus — a guest moving the
 * caret back over a typo would otherwise flip to the next picture. Escape
 * closes regardless.
 * Held ctrl/meta/alt leaves the key to the browser.
 */
export function keyIntent(key: string, typing: boolean, modified = false): KeyIntent {
  if (key === 'Escape') return 'close'
  if (typing || modified) return null
  if (key === 'f' || key === 'F') return 'favorite'
  if (key === 'ArrowLeft') return 'prev'
  if (key === 'ArrowRight') return 'next'

  return null
}

export type SwipeIntent = 'prev' | 'next' | null

/** Horizontal enough to be a swipe; anything steeper is a scroll. */
export function swipeIntent(dx: number, dy: number, min = 48): SwipeIntent {
  if (Math.abs(dx) < min || Math.abs(dx) < Math.abs(dy) * 1.5) return null

  return dx < 0 ? 'next' : 'prev'
}

/** Both ends wrap: the last picture's next is the first. */
export function stepIndex(index: number, delta: number, length: number): number {
  return (index + delta + length) % length
}

export interface LightboxHandle {
  open(index: number): void
  close(): void
  index(): number
  isFavorite(index: number): boolean
  toggleFavorite(index: number): Promise<FavoriteResult | null>
  /** Fires whenever the favorite set is re-rendered, from either side. */
  onFavorites(listener: () => void): void
  /** Fires right before the sign-in sheet opens, so a fullscreen show can step aside. */
  onSignin(listener: () => void): void
}

export function initLightbox({ assets, apiBase, imageBase, gate, versionPublicId, pass, guestPass, guestName, requiresVerifiedEmail, ref, downloadUrl, downloadPin }: LightboxData): LightboxHandle | null {
  const interactive = versionPublicId !== null
  const root = document.getElementById('lightbox')
  if (!root || assets.length === 0) return null

  const img = root.querySelector<HTMLImageElement>('[data-lb-img]')
  const pos = root.querySelector<HTMLElement>('[data-lb-pos]')
  const favBtn = root.querySelector<HTMLButtonElement>('[data-lb-favorite]')
  const thumbs = Array.from(root.querySelectorAll<HTMLAnchorElement>('[data-lb-thumb]'))
  const commentsList = root.querySelector<HTMLElement>('[data-lb-comments]')
  const commentNameInput = root.querySelector<HTMLInputElement>('[data-lb-comment-name]')
  const commentInput = root.querySelector<HTMLInputElement>('[data-lb-comment-input]')
  const commentStatus = root.querySelector<HTMLElement>('[data-lb-comment-status]')
  if (!img || !pos) return null

  if (commentNameInput && commentNameInput.value.trim() === '') {
    commentNameInput.value = guestName?.trim() || localStorage.getItem('gallery_guest_name') || ''
  }

  let index = 0
  let favorited = new Set<string>()

  const render = (): void => {
    const asset = assets[index]
    img.src = imageUrl(apiBase, imageBase, asset.key, STAGE_WIDTH, 'jpeg', gate)
    img.srcset = srcSet(apiBase, imageBase, asset.key, 'jpeg', gate)
    pos.textContent = `Bild ${index + 1} von ${assets.length}`
    thumbs.forEach((a, i) => {
      if (i === index) a.setAttribute('aria-current', 'true')
      else a.removeAttribute('aria-current')
    })
    thumbs[index]?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
    if (interactive) {
      renderFavorite()
      loadComments()
    }
  }

  const tileHearts = new Map<number, HTMLButtonElement>()
  const favoriteListeners: Array<() => void> = []
  const signinListeners: Array<() => void> = []
  const signin = document.getElementById('anmelden')
  const signinReason = signin?.querySelector<HTMLElement>('[data-signin-reason]')
  const notes = Array.from(document.querySelectorAll<HTMLElement>('[data-fav-note]'))
  let noteTimer: ReturnType<typeof setTimeout> | undefined

  const note = (text: string): void => {
    notes.forEach((n) => (n.textContent = text))
    clearTimeout(noteTimer)
    noteTimer = setTimeout(() => notes.forEach((n) => (n.textContent = '')), 4000)
  }

  const askToSignIn = (key: string): void => {
    holdFavorite(localStorage, ref, key)
    signinListeners.forEach((listener) => listener())
    if (!signin) return

    const download = document.getElementById('herunterladen')
    if (download) download.hidden = true
    if (signinReason) signinReason.hidden = false
    signin.hidden = false
    signin.querySelector<HTMLInputElement>('input:not([type=hidden])')?.focus()
  }

  const cancelSignIn = (): void => {
    dropHeldFavorite(localStorage, ref)
    if (signinReason) signinReason.hidden = true
  }

  const renderFavorite = (): void => {
    if (favBtn) favBtn.setAttribute('aria-pressed', String(favorited.has(assets[index].key)))
    renderTileHearts()
  }

  /** The same mark, on the wall — a guest should see what they picked without opening each one. */
  const renderTileHearts = (): void => {
    tileHearts.forEach((button, i) => {
      const on = favorited.has(assets[i].key)
      button.classList.toggle('on', on)
      button.setAttribute('aria-pressed', String(on))
    })
    thumbs.forEach((a, i) => a.classList.toggle('marked', favorited.has(assets[i].key)))
    favoriteListeners.forEach((listener) => listener())
  }

  // Only ever called while interactive (favBtn click, tile heart click —
  // both wired inside `if (interactive)` below), so versionPublicId is set.
  // The heart changes only on the api's answer, so it never shows a mark
  // that was not stored.
  const flip = async (i: number): Promise<FavoriteResult> => {
    const key = assets[i].key
    const result = await markFavorite(apiBase, versionPublicId as string, key, !favorited.has(key), pass, guestPass, requiresVerifiedEmail)

    if (result === 'signin') askToSignIn(key)
    else if (result === 'throttled') note(FAVORITE_THROTTLED)
    else if (result === 'failed') note(FAVORITE_FAILED)
    else {
      if (result) favorited.add(key)
      else favorited.delete(key)
      renderFavorite()
    }

    return result
  }

  const renderComments = (comments: GalleryComment[]): void => {
    if (!commentsList) return

    commentsList.replaceChildren(
      ...comments.map((comment) => {
        const row = document.createElement('div')
        row.className = comment.studio ? 'cmt studio' : comment.own ? 'cmt' : 'cmt anon'

        const who = document.createElement('div')
        who.className = 'who'
        const author = document.createElement('b')
        author.textContent = comment.author
        const time = document.createElement('span')
        time.textContent = new Date(comment.createdAt).toLocaleString('de-DE')
        if (comment.studio) {
          const badge = document.createElement('em')
          badge.className = 'badge'
          badge.setAttribute('data-studio-badge', '')
          badge.textContent = 'Studio'
          who.append(author, badge, time)
        } else {
          who.append(author, time)
        }

        const text = document.createElement('p')
        text.textContent = comment.body

        row.append(who, text)

        return row
      }),
    )
  }

  // G-12: keyed to the asset a slower request was fetching for, so a fetch
  // that resolves after the guest has already stepped to a different image
  // never overwrites that image's own list with a stale one.
  const loadComments = (): void => {
    if (!commentsList) return

    const key = assets[index].key
    void fetchComments(apiBase, versionPublicId as string, key, pass, guestPass, requiresVerifiedEmail).then((comments) => {
      if (assets[index].key === key) renderComments(comments)
    })
  }

  const open = (i: number): void => {
    index = i
    // postComment reads the key at send time, so a draft that outlives the
    // picture it was typed under would file against the next one.
    if (commentInput) commentInput.value = ''
    if (commentStatus) commentStatus.textContent = ''
    render()
    root.classList.add('open')
    document.body.style.overflow = 'hidden'
  }

  const close = (): void => {
    root.classList.remove('open')
    document.body.style.overflow = ''
  }

  const step = (delta: number): void => open(stepIndex(index, delta, assets.length))

  document.querySelectorAll<HTMLElement>('.tile[data-lb-open]').forEach((tile) => {
    const i = Number(tile.dataset.index)

    tile.addEventListener('click', (event) => {
      event.preventDefault()
      if (Number.isInteger(i)) open(i)
    })

    if (!interactive) return

    const heart = tile.querySelector<HTMLButtonElement>('[data-fav]')

    if (heart && Number.isInteger(i)) {
      tileHearts.set(i, heart)
      heart.addEventListener('click', (event) => {
        // The tile is a link to the detail view; the heart on it is not.
        event.preventDefault()
        event.stopPropagation()
        void flip(i)
      })
    }
  })

  thumbs.forEach((a, i) => {
    a.addEventListener('click', (event) => {
      event.preventDefault()
      open(i)
    })
  })

  root.querySelectorAll<HTMLElement>('[data-lb-close]').forEach((btn) => btn.addEventListener('click', close))
  root.querySelector('[data-lb-prev]')?.addEventListener('click', () => step(-1))
  root.querySelector('[data-lb-next]')?.addEventListener('click', () => step(1))

  const stage = root.querySelector<HTMLElement>('.stage')
  let swipeFrom: { x: number; y: number } | null = null
  stage?.addEventListener('pointerdown', (event) => {
    swipeFrom = { x: event.clientX, y: event.clientY }
  })
  stage?.addEventListener('pointerup', (event) => {
    if (!swipeFrom) return

    const intent = swipeIntent(event.clientX - swipeFrom.x, event.clientY - swipeFrom.y)
    swipeFrom = null
    if (intent) step(intent === 'next' ? 1 : -1)
  })
  stage?.addEventListener('pointercancel', () => (swipeFrom = null))

  if (interactive) {
    favBtn?.addEventListener('click', () => void flip(index))

    signin?.querySelector('[data-sheet-close]')?.addEventListener('click', cancelSignIn)
    document.addEventListener('keydown', (event) => event.key === 'Escape' && cancelSignIn())

    const pinForm = root.querySelector<HTMLFormElement>('[data-lb-pin-form]')
    const pinInput = pinForm?.querySelector<HTMLInputElement>('input')
    const pinError = pinForm?.querySelector<HTMLElement>('[data-lb-pin-error]')
    let knownPin: string | null = null

    const save = (pin: string | null): void => {
      void downloadImage(apiBase, ref, assets[index].key, pass, guestPass, pin).then((result) => {
        if (result === 'refused') location.href = downloadUrl
        if (result === 'saved') {
          knownPin = pin
          if (pinForm) pinForm.hidden = true
        }
        if (result === 'pin') {
          if (pinForm) pinForm.hidden = false
          if (pinError) pinError.hidden = false
          pinInput?.focus()
        }
      })
    }

    root.querySelector('[data-lb-download]')?.addEventListener('click', () => {
      if (!downloadPin || knownPin !== null) return save(knownPin)

      if (pinForm) pinForm.hidden = false
      if (pinError) pinError.hidden = true
      pinInput?.focus()
    })

    pinForm?.addEventListener('submit', (event) => {
      event.preventDefault()
      if (pinError) pinError.hidden = true
      save(pinInput?.value.trim() ?? '')
    })

    const setCommentStatus = (text: string, isError = false): void => {
      if (!commentStatus) return
      commentStatus.textContent = text
      commentStatus.setAttribute('role', isError ? 'alert' : 'status')
      commentStatus.classList.toggle('err', isError)
    }

    commentInput?.form?.addEventListener('submit', (event) => {
      event.preventDefault()
      const body = commentInput.value.trim()
      const name = commentNameInput?.value.trim() ?? guestName?.trim() ?? ''
      if (body === '') return
      if (commentNameInput && name === '') {
        setCommentStatus(COMMENT_VALIDATION, true)
        commentNameInput.focus()
        return
      }

      commentInput.disabled = true
      if (commentNameInput) commentNameInput.disabled = true
      setCommentStatus('')

      void postComment(apiBase, versionPublicId as string, assets[index].key, body, pass, guestPass, {
        name,
        requiresVerifiedEmail,
      })
        .then((result) => {
          if (result.ok) {
            commentInput.value = ''
            if (name !== '') localStorage.setItem('gallery_guest_name', name)
            setCommentStatus('Gesendet')
            loadComments()
          } else if (result.reason === 'signin') {
            setCommentStatus(COMMENT_SIGNIN, true)
            askToSignIn(assets[index].key)
          } else if (result.reason === 'validation') {
            setCommentStatus(COMMENT_VALIDATION, true)
          } else if (result.reason === 'throttled') {
            setCommentStatus(COMMENT_THROTTLED, true)
          } else {
            setCommentStatus(COMMENT_FAILED, true)
          }
        })
        .finally(() => {
          commentInput.disabled = false
          if (commentNameInput) commentNameInput.disabled = false
        })
    })

    if (favBtn || tileHearts.size > 0) {
      const held = heldFavoriteOnLoad(localStorage, ref, guestPass !== null, signin !== null && !signin.hidden)
      const redeem = held !== null && assets.some((asset) => asset.key === held)
        ? markFavorite(apiBase, versionPublicId as string, held, true, pass, guestPass, requiresVerifiedEmail)
        : Promise.resolve(null)

      void redeem.then((result) => {
        if (result === 'throttled') note(FAVORITE_THROTTLED)
        else if (result === 'failed') note(FAVORITE_FAILED)

        return fetchFavorites(apiBase, versionPublicId as string, pass, guestPass, requiresVerifiedEmail)
      }).then((keys) => {
        favorited = keys
        renderTileHearts()
        if (root.classList.contains('open')) renderFavorite()
      })
    }
  }

  document.addEventListener('keydown', (event) => {
    if (!root.classList.contains('open')) return

    // Any field, not only the comment: the sign-in sheet opens over the lightbox.
    const intent = keyIntent(event.key, document.activeElement instanceof HTMLInputElement, event.ctrlKey || event.metaKey || event.altKey)

    if (intent === 'close') close()
    if (intent === 'prev') step(-1)
    if (intent === 'next') step(1)
    if (intent === 'favorite' && interactive && favBtn) void flip(index)
  })

  return {
    open,
    close,
    index: () => index,
    isFavorite: (i) => favorited.has(assets[i].key),
    toggleFavorite: (i) => (interactive ? flip(i) : Promise.resolve(null)),
    onFavorites: (listener) => {
      favoriteListeners.push(listener)
    },
    onSignin: (listener) => {
      signinListeners.push(listener)
    },
  }
}
