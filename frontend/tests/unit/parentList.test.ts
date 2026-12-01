import { describe, expect, it } from 'vitest'
import { parseParentList } from '~/composables/useParentReport'

describe('parseParentList (10-day report active parents)', () => {
  it('reads a two-column sheet pasted as name line, then ASIN line, with headers', () => {
    const r = parseParentList(
      'Parent\n\nASIN\n\nTriAnchor\n\nB0HKMGHCTW\n\nTriFender \n\nB0BQW9W3ML\n\nPWC & Boat Wash\n\nb0dpkdc243\n',
    )
    expect(r.invalid).toEqual([])
    expect(r.items).toEqual([
      { asin: 'B0HKMGHCTW', title: 'TriAnchor' },
      { asin: 'B0BQW9W3ML', title: 'TriFender' },
      { asin: 'B0DPKDC243', title: 'PWC & Boat Wash' },
    ])
  })

  it('reads one parent per line with the name before or after the ASIN', () => {
    const r = parseParentList(
      'B0HKMGHCTW\tTriAnchor\nDock Lines, B0FYFPDNWL\nB0HCVMZT6W\nB0HKMGHCTW dup',
    )
    expect(r.items).toEqual([
      { asin: 'B0HKMGHCTW', title: 'TriAnchor' },
      { asin: 'B0FYFPDNWL', title: 'Dock Lines' },
      { asin: 'B0HCVMZT6W', title: null },
    ])
  })

  it('does not take a 10-letter word for an ASIN and flags broken ASINs', () => {
    const r = parseParentList('Watercraft\nB0HKMGHCT\nTriAnchors\nB0HKMGHCTW')
    expect(r.items).toEqual([{ asin: 'B0HKMGHCTW', title: 'TriAnchors' }])
    expect(r.invalid).toEqual(['B0HKMGHCT', 'Watercraft'])
  })
})
