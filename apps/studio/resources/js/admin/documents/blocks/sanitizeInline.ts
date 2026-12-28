// The editor's render path is a trust boundary the tools' own `sanitize`
// configs do not cover: Editor.js applies those when it *saves* inside a live
// browser editor, not when a tool is constructed from stored block data. A
// blocks payload that reached storage without passing through that save path
// would otherwise be re-injected as live HTML into the next staff member's
// contenteditable.
//
// DOM-based rather than regex-based, because an allow-list over parsed nodes
// is the only kind that holds against nested and malformed markup. That means
// it needs a real DOM, so it is not unit-tested under vitest's node
// environment — the load-bearing, fully tested copy of this allow-list lives
// server-side on the write path; this one is defence in depth on the read.

export type InlineAllowList = Record<string, Record<string, true>>

export const DOCUMENT_INLINE: InlineAllowList = {
  B: {},
  STRONG: {},
  I: {},
  EM: {},
  U: {},
  BR: {},
  A: { href: true },
  SPAN: { class: true, 'data-mf': true },
}

const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml'
const SAFE_HREF = /^(?:https?:\/\/|mailto:)/i
const DROP_WHOLE = new Set([
  'SCRIPT', 'STYLE', 'NOSCRIPT', 'NOEMBED', 'NOFRAMES', 'TEMPLATE',
  'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH',
])

function hasControlChar(value: string): boolean {
  for (let i = 0; i < value.length; i++) {
    const code = value.charCodeAt(i)

    if (code <= 0x1f || code === 0x7f) return true
  }

  return false
}

export function sanitizeInline(html: string, allow: InlineAllowList = DOCUMENT_INLINE): string {
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')

  const walk = (node: Element): void => {
    for (const child of Array.from(node.children)) {
      const permitted = allow[child.tagName]

      if (child.namespaceURI !== HTML_NAMESPACE || (permitted === undefined && DROP_WHOLE.has(child.tagName))) {
        child.remove()

        continue
      }

      walk(child)

      if (permitted === undefined) {
        // Unwrap rather than delete: the author's text survives, the tag does not.
        child.replaceWith(...Array.from(child.childNodes))

        continue
      }

      for (const attribute of Array.from(child.attributes)) {
        if (permitted[attribute.name] !== true) child.removeAttribute(attribute.name)
      }

      if (child.tagName === 'A') {
        const raw = child.getAttribute('href') ?? ''
        const href = raw.trim()

        if (href === '' || hasControlChar(raw) || !SAFE_HREF.test(href)) {
          child.removeAttribute('href')
        } else if (href !== raw) {
          child.setAttribute('href', href)
        }
      }
    }
  }

  walk(doc.body)

  return doc.body.innerHTML
}
