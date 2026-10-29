/**
 * Deterministic randomness: the same inputs always give the same numbers,
 * so the same filters always return the same data.
 */

/** 32-bit string hash (FNV-1a) */
export function hashString(s: string): number {
  let h = 0x811c9dc5
  for (let i = 0; i < s.length; i++) {
    h ^= s.charCodeAt(i)
    h = Math.imul(h, 0x01000193)
  }
  return h >>> 0
}

/** Mix several integers into one well-distributed 32-bit seed */
export function mix(...parts: number[]): number {
  let h = 0x9e3779b9
  for (const p of parts) {
    h = Math.imul(h ^ (p | 0), 0x85ebca6b)
    h ^= h >>> 13
    h = Math.imul(h, 0xc2b2ae35)
    h ^= h >>> 16
  }
  return h >>> 0
}

/** Mulberry32 PRNG */
export function rng(seed: number): () => number {
  let a = seed >>> 0
  return () => {
    a = (a + 0x6d2b79f5) >>> 0
    let t = a
    t = Math.imul(t ^ (t >>> 15), t | 1)
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61)
    return ((t ^ (t >>> 14)) >>> 0) / 4294967296
  }
}

/** Single uniform [0,1) value for a seed */
export function unit(seed: number): number {
  return rng(seed)()
}

export function between(r: () => number, min: number, max: number): number {
  return min + r() * (max - min)
}

export function intBetween(r: () => number, min: number, max: number): number {
  return Math.floor(between(r, min, max + 1))
}

export function pick<T>(r: () => number, items: readonly T[]): T {
  return items[Math.floor(r() * items.length)]!
}

/** Approximately normal(0,1) from two uniforms (Box–Muller) */
export function gaussian(r: () => number): number {
  const u = Math.max(r(), 1e-9)
  const v = r()
  return Math.sqrt(-2 * Math.log(u)) * Math.cos(2 * Math.PI * v)
}

/** Multiplicative noise centred on 1 */
export function lognormal(r: () => number, sigma: number): number {
  return Math.exp(gaussian(r) * sigma - (sigma * sigma) / 2)
}

const ASIN_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ0123456789'

export function makeAsin(seed: number): string {
  const r = rng(seed)
  let s = 'B0'
  for (let i = 0; i < 8; i++) s += ASIN_CHARS[Math.floor(r() * ASIN_CHARS.length)]
  return s
}
