import { describe, expect, it } from 'vitest'
import { csvEscape } from '~/utils/table'

describe('csvEscape (table CSV export)', () => {
  it('neutralises text a spreadsheet would run as a formula', () => {
    expect(csvEscape('=HYPERLINK("http://evil")')).toBe('"\'=HYPERLINK(""http://evil"")"')
    expect(csvEscape('+cmd')).toBe("'+cmd")
    expect(csvEscape('-1+2')).toBe("'-1+2")
    expect(csvEscape('@SUM(A1)')).toBe("'@SUM(A1)")
    expect(csvEscape('\tTab')).toBe("'\tTab")
  })

  it('keeps numbers numeric and quotes separators', () => {
    expect(csvEscape(-12.5)).toBe('-12.5')
    expect(csvEscape(0)).toBe('0')
    expect(csvEscape('a,b')).toBe('"a,b"')
    expect(csvEscape(null)).toBe('')
    expect(csvEscape('plain')).toBe('plain')
  })
})
