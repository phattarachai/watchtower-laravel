import { clock } from './clock.js'

/** Most severe wins when several entries share a column. */
export const MARKER_RANK = { error: 4, problem: 3, navigation: 2, click: 1 }

export const MARKER_COLOR = {
  error: 'var(--wt-level-error)',
  problem: 'var(--wt-level-warning)',
  navigation: 'var(--wt-status-resolved)',
  click: 'var(--wt-level-info)',
}

const BUCKETS = 200

/**
 * Collapse activity into at most 200 scrubber columns.
 *
 * @returns {Array<{offset: number, kind: string, entries: object[]}>}
 */
export function bucketMarkers(entries, startTime, totalMs) {
  const buckets = new Map()

  for (const entry of entries) {
    if (!MARKER_RANK[entry.kind]) {
      continue
    }
    const offset = Math.min(totalMs, Math.max(0, entry.timestamp - startTime))
    const bucket = Math.round((offset / Math.max(1, totalMs)) * BUCKETS)
    const held = buckets.get(bucket) ?? { offset, kind: entry.kind, entries: [] }
    held.entries.push(entry)
    if (MARKER_RANK[entry.kind] > MARKER_RANK[held.kind]) {
      held.kind = entry.kind
    }
    buckets.set(bucket, held)
  }

  return [...buckets.values()].sort((a, b) => a.offset - b.offset)
}

export function markerTitle(marker) {
  const lines = marker.entries.slice(0, 5).map((entry) => `${entry.label}: ${entry.detail}`.slice(0, 120))
  if (marker.entries.length > 5) {
    lines.push(`+${marker.entries.length - 5}`)
  }

  return `${clock(marker.offset)}\n${lines.join('\n')}`
}
