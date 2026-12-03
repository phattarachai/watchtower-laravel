/**
 * Split a recording into what rrweb plays and what the panel lists.
 *
 * The SDK's own custom events (type 5, tag `breadcrumb` / `performanceSpan`)
 * carry timestamps in seconds (some breadcrumbs in ms) and arrive late in a
 * segment; handed to the player they break its start time and length. They
 * are kept out of the player and read for the panel and the scrubber only.
 */

const META = 4
const CUSTOM = 5
const FULL_SNAPSHOT = 2
const SDK_TAGS = new Set(['breadcrumb', 'performanceSpan'])
const NAVIGATION_SPAN = /^navigation\./
const NETWORK_SPAN = /^resource\.(fetch|xhr)$/
const ACTIVITY_LABELS = {
  'ui.click': 'Click',
  'ui.tap': 'Tap',
  'ui.input': 'Input',
  'ui.slowClickDetected': 'Dead click',
  'ui.multiClick': 'Rage click',
}

export function toMs(timestamp) {
  return timestamp < 1e11 ? Math.round(timestamp * 1000) : timestamp
}

function clickEntry(timestamp, payload) {
  const category = payload.category
  const problem = category === 'ui.slowClickDetected' || category === 'ui.multiClick'

  return { timestamp, kind: problem ? 'problem' : 'click', label: ACTIVITY_LABELS[category], detail: payload.message ?? '' }
}

function navigationEntry(timestamp, url) {
  return { timestamp, kind: 'navigation', label: 'Navigation', detail: url, url }
}

function consoleEntry(timestamp, payload) {
  const level = payload.level ?? 'log'

  return { timestamp, kind: 'console', level, label: level, detail: payload.message ?? '' }
}

function networkEntry(timestamp, payload) {
  const data = payload.data ?? {}
  const status = data.statusCode ?? data.response?.status ?? null
  const end = payload.endTimestamp ? toMs(payload.endTimestamp) : timestamp

  return {
    timestamp,
    kind: 'network',
    method: data.method ?? 'GET',
    status,
    detail: payload.description ?? '',
    durationMs: Math.max(0, end - timestamp),
    failed: status === 0 || Number(status) >= 400,
  }
}

function readBreadcrumb(frames, timestamp, payload) {
  const category = payload.category ?? ''

  if (ACTIVITY_LABELS[category]) {
    frames.activity.push(clickEntry(timestamp, payload))
  } else if (category === 'navigation' && payload.data?.to) {
    frames.navigation.push(navigationEntry(timestamp, payload.data.to))
  } else if (category === 'console') {
    frames.console.push(consoleEntry(timestamp, payload))
  }
}

function readSpan(frames, payload) {
  const op = payload.op ?? ''
  const timestamp = toMs(payload.startTimestamp ?? 0)

  if (NETWORK_SPAN.test(op)) {
    frames.network.push(networkEntry(timestamp, payload))
  } else if (NAVIGATION_SPAN.test(op) && payload.description) {
    frames.navigation.push(navigationEntry(timestamp, payload.description))
  }
}

function dedupeNavigation(entries) {
  const sorted = [...entries].sort((a, b) => a.timestamp - b.timestamp)

  return sorted.filter((entry, index) => index === 0 || entry.url !== sorted[index - 1].url)
}

/**
 * @returns {{playable: object[], frames: {activity: object[], navigation: object[], console: object[], network: object[], pages: object[]}}}
 */
export function splitRecording(events) {
  const playable = []
  const frames = { activity: [], navigation: [], console: [], network: [], pages: [] }

  for (const event of events) {
    const tag = event?.type === CUSTOM ? event.data?.tag : null

    if (!SDK_TAGS.has(tag)) {
      playable.push(event)
      if (event?.type === META && event.data?.href) {
        frames.pages.push({ timestamp: event.timestamp, url: event.data.href })
      }
      continue
    }

    const payload = event.data.payload ?? {}
    if (tag === 'breadcrumb') {
      readBreadcrumb(frames, toMs(payload.timestamp ?? event.timestamp), payload)
    } else {
      readSpan(frames, payload)
    }
  }

  playable.sort((a, b) => a.timestamp - b.timestamp)
  frames.navigation = dedupeNavigation(frames.navigation)

  return { playable, frames }
}

/** rrweb needs a full snapshot and at least one more event to play anything. */
export function isPlayable(playable) {
  return playable.length >= 2 && playable.some((event) => event.type === FULL_SNAPSHOT)
}

export function errorEntries(errors) {
  return (errors ?? []).map((error) => ({
    timestamp: error.atMs,
    kind: 'error',
    label: error.origin === 'php' ? 'PHP error' : 'Browser error',
    detail: error.title,
    url: error.url,
  }))
}

export function firstViewport(playable) {
  const meta = playable.find((event) => event.type === META && event.data?.width && event.data?.height)

  return meta ? { width: meta.data.width, height: meta.data.height } : { width: 1280, height: 720 }
}

export function urlTrack(frames) {
  return [...frames.pages, ...frames.navigation.map((entry) => ({ timestamp: entry.timestamp, url: entry.url }))].sort(
    (a, b) => a.timestamp - b.timestamp,
  )
}

/** The page the recording was on at `timestamp` (epoch ms). */
export function urlAt(track, timestamp) {
  let url = track[0]?.url ?? null
  for (const entry of track) {
    if (entry.timestamp > timestamp) {
      break
    }
    url = entry.url
  }

  return url
}

/** Index of the last entry at or before `offsetMs`, or -1. `offsets` is sorted. */
export function indexAt(offsets, offsetMs) {
  let low = 0
  let high = offsets.length - 1
  let found = -1

  while (low <= high) {
    const middle = (low + high) >> 1
    if (offsets[middle] <= offsetMs) {
      found = middle
      low = middle + 1
    } else {
      high = middle - 1
    }
  }

  return found
}

/** A URL as a path, so a query string (which may carry a token) stays out of the panel. */
export function shortUrl(url, origin = 'http://localhost') {
  try {
    const parsed = new URL(url, origin)

    return `${parsed.pathname}${parsed.search ? '?…' : ''}`
  } catch {
    return url
  }
}
