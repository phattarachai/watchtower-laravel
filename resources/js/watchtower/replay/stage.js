const READABLE_SCALE = 0.5
const MAX_SCALE = 1.5
const MIN_HEIGHT = 360
const MAX_HEIGHT = 760

/** How tall the stage may grow: 70 vh within 360–760 px, or the whole card in fullscreen. */
export function heightBudget({ windowHeight, fullscreenHeight = null }) {
  if (fullscreenHeight !== null) {
    return Math.max(MIN_HEIGHT, fullscreenHeight)
  }

  return Math.min(MAX_HEIGHT, Math.max(MIN_HEIGHT, Math.round(windowHeight * 0.7)))
}

/**
 * Fit the recorded viewport into the stage: contain it (up to 1.5×) while the
 * scale stays readable (≥ 50 %); below that, fit the width and let the stage
 * scroll. Always containing turns a tall viewport into a thumbnail.
 */
export function fitViewport(stageWidth, budget, viewport) {
  const width = Math.max(320, stageWidth)
  const contain = Math.min(width / viewport.width, budget / viewport.height, MAX_SCALE)
  const scale = contain >= READABLE_SCALE ? contain : Math.min(width / viewport.width, MAX_SCALE)
  const frame = { width: Math.round(viewport.width * scale), height: Math.round(viewport.height * scale) }

  return { ...frame, scale, stageHeight: Math.min(frame.height, budget), scrolls: frame.height > budget }
}
