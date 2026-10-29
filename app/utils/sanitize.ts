/**
 * Allow-list HTML sanitizer for review narratives (client side; uses DOMParser).
 * Keeps basic formatting only; every attribute is dropped except safe http(s)/mailto links.
 */
const ALLOWED = new Set([
  'P',
  'BR',
  'STRONG',
  'B',
  'EM',
  'I',
  'U',
  'UL',
  'OL',
  'LI',
  'A',
  'H3',
  'BLOCKQUOTE',
])
const RENAME: Record<string, string> = { B: 'strong', I: 'em', DIV: 'p' }

export function sanitizeHtml(html: string): string {
  if (typeof DOMParser === 'undefined') return ''
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')

  const clean = (node: Node, into: Node) => {
    for (const child of [...node.childNodes]) {
      if (child.nodeType === Node.TEXT_NODE) {
        into.appendChild(doc.createTextNode(child.textContent ?? ''))
        continue
      }
      if (child.nodeType !== Node.ELEMENT_NODE) continue
      const el = child as Element
      const tag = el.tagName
      if (!ALLOWED.has(tag) && !RENAME[tag]) {
        // Unknown element: keep its text content, drop the wrapper
        clean(el, into)
        continue
      }
      const out = doc.createElement(RENAME[tag] ?? tag.toLowerCase())
      if (tag === 'A') {
        const href = el.getAttribute('href') ?? ''
        if (/^(https?:|mailto:)/i.test(href)) {
          out.setAttribute('href', href)
          out.setAttribute('target', '_blank')
          out.setAttribute('rel', 'noopener noreferrer')
        }
      }
      clean(el, out)
      into.appendChild(out)
    }
  }

  const wrapper = doc.createElement('div')
  clean(doc.body, wrapper)
  return wrapper.innerHTML
}

/** Plain text, for previews and character counts */
export function htmlToText(html: string): string {
  if (typeof DOMParser === 'undefined') return html.replace(/<[^>]+>/g, ' ')
  return new DOMParser().parseFromString(html, 'text/html').body.textContent ?? ''
}
