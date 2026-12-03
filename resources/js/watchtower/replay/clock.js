/** `m:ss`, or `h:mm:ss` past an hour, for a player offset in ms. */
export function clock(offsetMs) {
  const seconds = Math.max(0, Math.floor((offsetMs ?? 0) / 1000))
  const hours = Math.floor(seconds / 3600)
  const minutes = Math.floor((seconds % 3600) / 60)
  const rest = String(seconds % 60).padStart(2, '0')

  return hours > 0 ? `${hours}:${String(minutes).padStart(2, '0')}:${rest}` : `${minutes}:${rest}`
}

/** A clock for a duration the server measured in seconds; `—` while unknown. */
export function durationLabel(seconds) {
  return seconds === null || seconds === undefined ? '—' : clock(seconds * 1000)
}
