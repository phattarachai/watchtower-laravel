import { useCallback, useEffect, useRef, useState } from 'react'

import { errorEntries, firstViewport, isPlayable, splitRecording, urlTrack } from './events'
import { loadRrwebPlayer } from './loader'
import { loadSegments, segmentNotices } from './segments'
import { fitViewport, heightBudget } from './stage'

const TIME_STEP_MS = 200

/**
 * @param {{config: object, endpoints: Record<string, string>, cardRef: {current: HTMLElement|null}, stageRef: {current: HTMLElement|null}}} args
 * @returns {{playerRef: {current: object|null}, state: {status: string, notices: string[]}, meta: object|null, currentMs: number, playing: boolean, viewportLabel: string, seek: (offsetMs: number) => void}}
 */
export function useReplayPlayer({ config, endpoints, cardRef, stageRef }) {
  const playerRef = useRef(null)
  const playingRef = useRef(false)

  const [state, setState] = useState({ status: 'loading', notices: [] })
  const [meta, setMeta] = useState(null)
  const [currentMs, setCurrentMs] = useState(0)
  const [playing, setPlaying] = useState(false)
  const [viewportLabel, setViewportLabel] = useState('')

  const seek = useCallback((offsetMs) => {
    const player = playerRef.current
    if (!player || !meta) {
      return
    }
    const target = Math.min(meta.totalTime, Math.max(0, offsetMs))
    player.goto(target, playingRef.current)
    setCurrentMs(target)
  }, [meta])

  useEffect(() => {
    let cancelled = false
    let cleanup = () => {}

    async function mount() {
      const [Player, loaded] = await Promise.all([
        loadRrwebPlayer(endpoints.replayPlayerScript, endpoints.replayPlayerStyle),
        loadSegments(config.segments ?? []),
      ])
      if (cancelled) {
        return
      }

      const notices = segmentNotices(config.missingSegments ?? [], loaded.missing, loaded.failed)
      const { playable, frames } = splitRecording(loaded.events)

      if ((config.segments ?? []).length > 0 && loaded.missing.length === config.segments.length) {
        setState({ status: 'gone', notices })
        return
      }
      if (!isPlayable(playable)) {
        setState({ status: 'empty', notices })
        return
      }

      const stage = stageRef.current

      let viewport = firstViewport(playable)
      const player = new Player({
        target: stage,
        props: {
          events: playable,
          width: 640,
          height: 360,
          maxScale: 0,
          autoPlay: false,
          skipInactive: true,
          showController: false,
          showWarning: false,
          mouseTail: false,
        },
      })
      playerRef.current = player

      const { startTime, totalTime } = player.getMetaData()

      const resize = () => {
        const fullscreen = document.fullscreenElement === cardRef.current ? cardRef.current.clientHeight - 120 : null
        const fit = fitViewport(stage.clientWidth, heightBudget({ windowHeight: window.innerHeight, fullscreenHeight: fullscreen }), viewport)
        stage.style.height = `${fit.stageHeight}px`
        stage.style.overflowY = fit.scrolls ? 'auto' : 'hidden'
        player.$set({ width: fit.width, height: fit.height })
        player.triggerResize()
        setViewportLabel(`${viewport.width}×${viewport.height} · ${Math.round(fit.scale * 100)}%`)
      }

      let shown = -TIME_STEP_MS
      player.addEventListener('ui-update-current-time', (event) => {
        if (Math.abs(event.payload - shown) >= TIME_STEP_MS) {
          shown = event.payload
          setCurrentMs(event.payload)
        }
      })
      player.addEventListener('ui-update-player-state', (event) => {
        playingRef.current = event.payload === 'playing'
        setPlaying(playingRef.current)
      })
      player.getReplayer().on('resize', (dimension) => {
        viewport = { width: dimension.width, height: dimension.height }
        resize()
      })

      setMeta({ startTime, totalTime, frames, errors: errorEntries(config.errors), track: urlTrack(frames) })
      setState({ status: 'ready', notices })
      resize()

      if (config.startAtMs !== null && config.startAtMs !== undefined) {
        const target = Math.min(totalTime, Math.max(0, config.startedAtMs + config.startAtMs - startTime))
        player.goto(target, false)
        setCurrentMs(target)
      }

      let observedWidth = cardRef.current.clientWidth
      const observer = new ResizeObserver(() => {
        if (cardRef.current && cardRef.current.clientWidth !== observedWidth) {
          observedWidth = cardRef.current.clientWidth
          resize()
        }
      })
      observer.observe(cardRef.current)
      document.addEventListener('fullscreenchange', resize)

      cleanup = () => {
        observer.disconnect()
        document.removeEventListener('fullscreenchange', resize)
        player.$destroy?.()
        playerRef.current = null
      }
    }

    mount().catch((error) => {
      console.error(error)
      if (!cancelled) {
        setState({ status: 'failed', notices: [] })
      }
    })

    return () => {
      cancelled = true
      cleanup()
    }
  }, [config, endpoints.replayPlayerScript, endpoints.replayPlayerStyle])

  return { playerRef, state, meta, currentMs, playing, viewportLabel, seek }
}
