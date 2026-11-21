import { describe, expect, it } from 'vitest'
import { createTargetsMock } from '~/utils/targetsMock'

/**
 * Mock mode must return the same shapes as the API. These key lists are also asserted by the
 * backend's TargetPlannerTest::test_response_shape_matches_the_contract.
 */
const PERFORMANCE_KEYS = [
  'asOf',
  'canEdit',
  'currency',
  'currencyMismatch',
  'daily',
  'dataThrough',
  'lastUpdatedAt',
  'marketplace',
  'metrics',
  'month',
  'periods',
  'plan',
  'summary',
  'timezone',
  'today',
]
const ADDITIVE_KEYS = [
  'achievement',
  'actual',
  'currentDaily',
  'expectedToDate',
  'metric',
  'projected',
  'projectedAchievement',
  'remaining',
  'requiredDaily',
  'status',
  'target',
  'variance',
]
const RATIO_KEYS = [...ADDITIVE_KEYS, 'denominator', 'numerator', 'requiredRatio'].sort()
const PLAN_KEYS = [
  'createdAt',
  'createdBy',
  'currency',
  'id',
  'marketplace',
  'month',
  'notes',
  'periodEndDays',
  'periods',
  'targets',
  'updatedAt',
  'updatedBy',
]

const ctx = (over = {}) => ({
  client: 'acme',
  marketplaces: ['US', 'UK'] as Array<'US' | 'UK'>,
  canSeeProfit: true,
  canEdit: true,
  user: 'Tester',
  today: '2026-11-06',
  ...over,
})

describe('targets mock', () => {
  it('returns the API response shapes', async () => {
    const mock = createTargetsMock(ctx())
    const perf = await mock.performance('US', '2026-11')
    expect(Object.keys(perf).sort()).toEqual(PERFORMANCE_KEYS)
    expect(Object.keys(perf.plan!).sort()).toEqual(PLAN_KEYS)
    const p1 = perf.periods[0]!
    expect(Object.keys(p1).sort()).toEqual([
      'elapsedDays',
      'metrics',
      'period',
      'remainingDays',
      'state',
      'status',
    ])
    expect(Object.keys(p1.metrics.find((m) => m.metric === 'sales')!).sort()).toEqual(ADDITIVE_KEYS)
    expect(Object.keys(p1.metrics.find((m) => m.metric === 'acos')!).sort()).toEqual(RATIO_KEYS)
    // Nov 6: five elapsed days of period 1, sample data present
    expect([p1.state, p1.elapsedDays, perf.asOf]).toEqual(['in_progress', 5, '2026-11-05'])
    expect(perf.daily).toHaveLength(5)
    expect(perf.currency).toBe('USD')
  })

  it('edits, records history and copies like the API', async () => {
    const mock = createTargetsMock(ctx({ client: 'edit-co' }))
    const { plan } = await mock.plan('US', '2026-11')
    const updated = await mock.update(plan!.id, {
      targets: [{ period: 1, metric: 'sales', value: 123456 }],
      reason: 'Promo',
    })
    expect(updated.targets.find((t) => t.period === 1 && t.metric === 'sales')!.value).toBe(123456)
    const history = await mock.history(plan!.id)
    expect(history.changes[0]).toMatchObject({
      action: 'updated',
      metric: 'sales',
      newValue: 123456,
      reason: 'Promo',
    })

    await expect(mock.copy({ marketplace: 'US', month: '2026-11' })).rejects.toMatchObject({
      statusCode: 409,
    })
    const copied = await mock.copy({ marketplace: 'US', month: '2026-12', prorate: true })
    expect(copied.month).toBe('2026-12')
    expect(copied.targets.length).toBeGreaterThan(0)
  })

  it('hides net profit and blocks writes for client viewers', async () => {
    const mock = createTargetsMock(
      ctx({ client: 'viewer-co', canSeeProfit: false, canEdit: false }),
    )
    const perf = await mock.performance('ALL', '2026-11')
    expect(perf.metrics.map((m) => m.key)).not.toContain('netProfit')
    expect(perf.plan!.targets.map((t) => t.metric)).not.toContain('netProfit')
    expect(perf.currency).toBe('USD')
    await expect(mock.create({ marketplace: 'US', month: '2027-01' })).rejects.toMatchObject({
      statusCode: 403,
    })
  })
})
