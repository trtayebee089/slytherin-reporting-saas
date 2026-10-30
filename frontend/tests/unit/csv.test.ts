import { describe, expect, it } from 'vitest'
import { csvEscape } from '~/utils/table'
import { csvCell, parseCsv } from '~~/server/utils/mock/dataFeeder'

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

describe('mock Data Feeder CSV helpers', () => {
  it('parses quoted fields, escaped quotes, CRLF and a BOM', () => {
    const text = `${String.fromCharCode(0xfeff)}ASIN,Note\r\nB0TEST0001,"a, ""quoted"" note"\r\nB0TEST0002,plain\n`
    expect(parseCsv(text)).toEqual([
      ['ASIN', 'Note'],
      ['B0TEST0001', 'a, "quoted" note'],
      ['B0TEST0002', 'plain'],
    ])
  })

  it('error reports neutralise formulas the same way as the API', () => {
    expect(csvCell('=1+1')).toBe("'=1+1")
    expect(csvCell(5)).toBe('5')
  })
})
