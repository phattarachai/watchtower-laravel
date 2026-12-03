/**
 * Fetch a replay's stored segments and turn them back into rrweb events.
 * Import-free (fetch, Blob, DecompressionStream are platform APIs), so it runs
 * under `node --test` as well as in the browser.
 */

const STREAM_FORMAT = { zlib: 'deflate', gzip: 'gzip' }

export class SegmentMissingError extends Error {}

export function sniffEncoding(bytes) {
  if (bytes[0] === 0x1f && bytes[1] === 0x8b) {
    return 'gzip'
  }
  if (bytes.length > 1 && (bytes[0] & 0x0f) === 8 && ((bytes[0] << 8) | bytes[1]) % 31 === 0) {
    return 'zlib'
  }

  return 'none'
}

/** Inflate a stored segment the way the SDK compressed it (zlib by default). */
export async function inflate(buffer, encoding) {
  const bytes = new Uint8Array(buffer)
  const resolved = !encoding || encoding === 'unknown' ? sniffEncoding(bytes) : encoding
  const format = STREAM_FORMAT[resolved]

  if (!format) {
    return new TextDecoder().decode(bytes)
  }

  const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream(format))

  return new Response(stream).text()
}

async function fetchSegment(segment, fetchImpl) {
  const response = await fetchImpl(segment.url, { credentials: 'same-origin' })

  if (response.status === 404) {
    throw new SegmentMissingError(`segment ${segment.id}`)
  }
  if (!response.ok) {
    throw new Error(`segment ${segment.id}: HTTP ${response.status}`)
  }

  const encoding = response.headers.get('X-Replay-Encoding') ?? segment.encoding
  const events = JSON.parse(await inflate(await response.arrayBuffer(), encoding))

  return Array.isArray(events) ? events : []
}

/**
 * @param {Array<{id: number, url: string, encoding: string}>} segments in segment order
 * @returns {Promise<{events: object[], missing: number[], failed: number[]}>}
 */
export async function loadSegments(segments, { concurrency = 4, fetchImpl = globalThis.fetch } = {}) {
  const results = new Array(segments.length)
  const missing = []
  const failed = []
  let next = 0

  async function worker() {
    while (next < segments.length) {
      const index = next++
      const segment = segments[index]
      try {
        results[index] = await fetchSegment(segment, fetchImpl)
      } catch (error) {
        ;(error instanceof SegmentMissingError ? missing : failed).push(segment.id)
        results[index] = []
      }
    }
  }

  await Promise.all(Array.from({ length: Math.min(concurrency, segments.length) }, worker))

  return { events: results.flat(), missing: missing.sort((a, b) => a - b), failed: failed.sort((a, b) => a - b) }
}

/** The warnings shown above the stage when a recording has holes. */
export function segmentNotices(missingSegments, missing, failed) {
  const lines = []

  if (missing.length > 0) {
    lines.push(`Some recording files are gone from storage (segment ${missing.join(', ')}).`)
  }
  if (missingSegments.length > 0) {
    lines.push(`This replay never received segment ${missingSegments.join(', ')}.`)
  }
  if (missing.length > 0 || missingSegments.length > 0) {
    lines.push('The picture after a gap may be off until the next full snapshot.')
  }
  if (failed.length > 0) {
    lines.push(`Segment ${failed.join(', ')} failed to load.`)
  }

  return lines
}
