import { describe, expect, it } from 'vitest'
import {
  addMonths,
  additivePacing,
  expectedCumulative,
  monthlyRatioTarget,
  monthlySum,
  monthPeriods,
  overallStatus,
  periodState,
  ratioPacing,
} from '../../shared/utils/targets'

/** Same vectors as backend tests/Unit/TargetPeriodScheduleTest.php and TargetPacingTest.php */
describe('monthPeriods', () => {
  const shape = (y: number, m: number, ends?: number[]) =>
    monthPeriods(y, m, ends).map((p) => [p.start, p.end, p.days])

  it('splits 30-, 31-, 28- and 29-day months', () => {
    expect(shape(2026, 11)).toEqual([
      ['2026-11-01', '2026-11-10', 10],
      ['2026-11-11', '2026-11-20', 10],
      ['2026-11-21', '2026-11-30', 10],
    ])
    expect(shape(2026, 12)[2]).toEqual(['2026-12-21', '2026-12-31', 11])
    expect(shape(2026, 2)[2]).toEqual(['2026-02-21', '2026-02-28', 8])
    expect(shape(2028, 2)[2]).toEqual(['2028-02-21', '2028-02-29', 9])
  })

  it('supports configurable boundaries and rejects invalid ones', () => {
    expect(shape(2026, 11, [7, 14, 21])[3]).toEqual(['2026-11-22', '2026-11-30', 9])
    expect(() => monthPeriods(2026, 11, [20, 10])).toThrow()
    expect(() => monthPeriods(2026, 11, [10, 28])).toThrow()
  })

  it('steps months across years', () => {
    expect(addMonths('2026-12', 1)).toBe('2027-01')
    expect(addMonths('2026-01', -1)).toBe('2025-12')
  })
})

describe('additivePacing', () => {
  it('matches the brief: behind', () => {
    const r = additivePacing('higher', 100000, 35000, 10, 5, 'in_progress')
    expect(r.remaining).toBe(65000)
    expect(r.requiredDaily).toBe(13000)
    expect(r.currentDaily).toBe(7000)
    expect(r.projected).toBe(70000)
    expect(r.projectedAchievement).toBeCloseTo(0.7)
    expect(r.variance).toBe(-15000)
    expect(r.status).toBe('behind')
  })

  it('matches the brief: ahead', () => {
    const r = additivePacing('higher', 100000, 60000, 10, 5, 'in_progress')
    expect([r.remaining, r.requiredDaily, r.currentDaily, r.projected]).toEqual([
      40000, 8000, 12000, 120000,
    ])
    expect(r.status).toBe('ahead')
  })

  it('handles thresholds, completed periods, zero and negative targets', () => {
    const s = (a: number) => additivePacing('higher', 1000, a, 10, 5, 'in_progress').status
    expect([s(525), s(500), s(475), s(470), s(350), s(345), s(1000)]).toEqual([
      'ahead',
      'on_track',
      'on_track',
      'behind',
      'behind',
      'at_risk',
      'achieved',
    ])
    const done = additivePacing('higher', 1000, 800, 10, 10, 'completed')
    expect(done.status).toBe('behind')
    expect(done.requiredDaily).toBeNull()

    const zero = additivePacing('higher', 0, 500, 10, 5, 'in_progress')
    expect(zero.achievement).toBeNull()
    expect(zero.status).toBe('on_track')

    expect(additivePacing('higher', null, 500, 10, 5, 'in_progress').status).toBe('no_target')
    expect(additivePacing('higher', -1000, -250, 10, 5, 'in_progress').status).toBe('on_track')
    expect(additivePacing('higher', 1000, 0, 10, 0, 'upcoming').status).toBe('not_started')
    expect(additivePacing('higher', 1000, 0, 10, 0, 'awaiting_data').status).toBe('awaiting_data')
  })

  it('treats ad spend as a budget', () => {
    const s = (a: number) => additivePacing('budget', 1000, a, 10, 5, 'in_progress').status
    expect([s(500), s(560), s(440), s(600)]).toEqual(['on_track', 'behind', 'behind', 'at_risk'])
  })
})

describe('ratioPacing', () => {
  it('computes ratios from their parts', () => {
    const r = ratioPacing(0.3, 300, 1200, 10, 5, 'in_progress')
    expect(r.actual).toBeCloseTo(0.25)
    expect(r.variance).toBeCloseTo(-0.05)
    expect(r.requiredRatio).toBeCloseTo(0.35)
    expect(r.achievement).toBeNull()
    expect(r.status).toBe('ahead')
    expect(ratioPacing(0.3, 390, 1200, 10, 5, 'in_progress').status).toBe('behind')
    expect(ratioPacing(0.3, 480, 1200, 10, 5, 'in_progress').status).toBe('at_risk')
    expect(ratioPacing(0.3, 100, 0, 10, 5, 'in_progress').status).toBe('at_risk')
    expect(ratioPacing(0.1, 1000, 1000, 10, 5, 'in_progress').requiredRatio).toBe(0)
  })
})

describe('monthly targets', () => {
  it('sums additive targets and weights ratios', () => {
    expect(monthlySum([100000, 120000, 130000])).toBe(350000)
    expect(monthlySum([1, null, 3])).toBeNull()
    expect(monthlyRatioTarget([0.3, 0.2, 0.2], [10000, 30000, 0], [10, 10, 10])).toBeCloseTo(0.225)
    expect(monthlyRatioTarget([0.3, 0.2, 0.1], [null, null, null], [10, 10, 11])).toBeCloseTo(
      (0.3 * 10 + 0.2 * 10 + 0.1 * 11) / 31,
    )
  })

  it('builds the cumulative plan line from uneven period targets', () => {
    const periods = monthPeriods(2026, 11)
    const line = expectedCumulative(periods, (p) => [100, 200, 300][p - 1]!)
    expect(line).toHaveLength(30)
    expect(line[9]!.value).toBeCloseTo(100)
    expect(line[19]!.value).toBeCloseTo(300)
    expect(line[29]!.value).toBeCloseTo(600)
    expect(expectedCumulative(periods, (p) => (p === 2 ? null : 1))[15]!.value).toBeNull()
  })

  it('derives state and overall status', () => {
    expect(periodState(10, 0, false)).toBe('upcoming')
    expect(periodState(10, 0, true)).toBe('awaiting_data')
    expect(periodState(10, 4, true)).toBe('in_progress')
    expect(periodState(10, 10, true)).toBe('completed')
    expect(
      overallStatus([
        { metric: 'units', status: 'at_risk' },
        { metric: 'sales', status: 'ahead' },
      ]),
    ).toBe('ahead')
    expect(
      overallStatus([
        { metric: 'sales', status: 'no_target' },
        { metric: 'orders', status: 'behind' },
      ]),
    ).toBe('behind')
  })
})
