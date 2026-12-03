import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import { CARD } from '../badges'
import { cx } from '../lib'
import { clock } from './clock'
import { errorEntries, firstViewport, indexAt, isPlayable, shortUrl, splitRecording, urlAt, urlTrack } from './events'
import { loadRrwebPlayer } from './loader'
import { bucketMarkers, markerTitle } from './markers'
import { loadSegments, segmentNotices } from './segments'
import { fitViewport, heightBudget } from './stage'

const REWIND_MS = 10_000
const SPEEDS = [1, 2, 4, 8]
const TIME_STEP_MS = 200

const MARKER_COLOR = {
  error: 'var(--wt-level-error)',
  problem: 'var(--wt-level-warning)',
  navigation: 'var(--wt-status-resolved)',
  click: 'var(--wt-level-info)',
}

const TABS = [
  { key: 'activity', label: 'Breadcrumbs' },
  { key: 'network', label: 'Network' },
  { key: 'console', label: 'Console' },
  { key: 'errors', label: 'Errors' },
  { key: 'tags', label: 'Tags' },
]

/**
 * Session Replay player: fetches the stored segments, inflates them in the
 * browser and mounts the vendored rrweb-player with our own controls. With
 * `panel` it adds the breadcrumb / network / console / errors / tags tabs;
 * without, it is the compact card the issue page embeds.
 *
 * @param {{config: {segments: Array, missingSegments: number[], startedAtMs: number, startAtMs: number|null, errors: Array}, endpoints: Record<string, string>, panel?: boolean, tags?: Array<{label: string, value: string}>}} props
 */
export function ReplayPlayer({ config, endpoints, panel = false, tags = [] }) {
  const cardRef = useRef(null)
  const stageRef = useRef(null)
  const playerRef = useRef(null)
  const playingRef = useRef(false)

  const [state, setState] = useState({ status: 'loading', notices: [] })
  const [meta, setMeta] = useState(null)
  const [currentMs, setCurrentMs] = useState(0)
  const [playing, setPlaying] = useState(false)
  const [speed, setSpeed] = useState(1)
  const [skipInactive, setSkipInactive] = useState(true)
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

  const ready = state.status === 'ready' && meta !== null
  const url = ready ? urlAt(meta.track, meta.startTime + currentMs) : null

  const toggle = () => playerRef.current?.toggle()
  const changeSpeed = (next) => {
    playerRef.current?.setSpeed(next)
    setSpeed(next)
  }
  const toggleSkip = () => {
    playerRef.current?.toggleSkipInactive()
    setSkipInactive((value) => !value)
  }
  const fullscreen = () => (document.fullscreenElement ? document.exitFullscreen() : cardRef.current?.requestFullscreen())

  const card = (
    <div ref={cardRef} className={cx(CARD, 'tw:flex tw:min-w-0 tw:flex-col tw:overflow-hidden tw:bg-[var(--wt-raised)]')}>
      <Notices lines={state.notices} />

      <div className="tw:flex tw:items-center tw:gap-2 tw:border-b tw:border-[var(--wt-border)] tw:px-3 tw:py-1.5 tw:text-[11px] tw:text-[var(--wt-text-muted)]">
        <span className="tw:min-w-0 tw:flex-1 tw:truncate tw:font-mono" title={url ?? ''}>
          {url ? shortUrl(url) : ' '}
        </span>
        <span className="tw:shrink-0">{viewportLabel}</span>
      </div>

      <div className="wt-replay-stage tw:relative tw:min-h-48 tw:bg-[var(--wt-surface)]">
        {/* rrweb-player owns this node; React never renders into it. */}
        <div ref={stageRef} className="tw:flex tw:w-full tw:items-start tw:justify-center" />
        <StageMessage status={state.status} />
      </div>

      <Scrubber
        disabled={!ready}
        currentMs={currentMs}
        totalMs={meta?.totalTime ?? 0}
        markers={ready ? bucketMarkers([...meta.frames.activity, ...meta.frames.navigation, ...meta.errors], meta.startTime, meta.totalTime) : []}
        onSeek={seek}
      />

      <div className="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:border-t tw:border-[var(--wt-border)] tw:px-3 tw:py-2 tw:text-xs">
        <ControlButton disabled={!ready} onClick={() => seek(currentMs - REWIND_MS)} label="Back 10 s">
          ↺ 10s
        </ControlButton>
        <ControlButton disabled={!ready} onClick={toggle} label={playing ? 'Pause' : 'Play'} primary>
          {playing ? 'Pause' : 'Play'}
        </ControlButton>
        <span className="tw:tabular-nums tw:text-[var(--wt-text-muted)]">
          {clock(currentMs)} / {clock(meta?.totalTime ?? 0)}
        </span>
        <div className="tw:ml-auto tw:flex tw:items-center tw:gap-1">
          {SPEEDS.map((value) => (
            <button
              key={value}
              type="button"
              disabled={!ready}
              onClick={() => changeSpeed(value)}
              className={cx(
                'tw:rounded tw:px-1.5 tw:py-0.5 tw:tabular-nums',
                speed === value ? 'tw:bg-[var(--wt-active)] tw:text-[var(--wt-text)]' : 'tw:text-[var(--wt-text-muted)]',
              )}
            >
              {value}×
            </button>
          ))}
          <label className="tw:ml-2 tw:flex tw:items-center tw:gap-1 tw:text-[var(--wt-text-muted)]">
            <input type="checkbox" disabled={!ready} checked={skipInactive} onChange={toggleSkip} />
            Skip inactive
          </label>
          <ControlButton disabled={!ready} onClick={fullscreen} label="Fullscreen">
            ⛶
          </ControlButton>
        </div>
      </div>
    </div>
  )

  if (!panel) {
    return card
  }

  return (
    <div className="tw:grid tw:gap-4 tw:xl:grid-cols-[minmax(0,1fr)_380px]">
      {card}
      <Panel meta={ready ? meta : null} currentMs={currentMs} playing={playing} tags={tags} onSeek={seek} />
    </div>
  )
}

function Notices({ lines }) {
  if (!lines?.length) {
    return null
  }

  return (
    <div
      className="tw:border-b tw:border-[var(--wt-border)] tw:px-3 tw:py-2 tw:text-xs"
      style={{ color: 'var(--wt-level-warning)', background: 'color-mix(in srgb, var(--wt-level-warning) 10%, transparent)' }}
    >
      {lines.map((line) => (
        <p key={line}>{line}</p>
      ))}
    </div>
  )
}

function StageMessage({ status }) {
  const text = {
    loading: 'Loading the recording…',
    empty: 'This replay has nothing to play yet.',
    gone: 'The recording files are no longer in storage.',
    failed: 'This replay could not be played.',
  }[status]

  if (!text) {
    return null
  }

  return <p className="tw:px-4 tw:py-16 tw:text-center tw:text-xs tw:text-[var(--wt-text-muted)]">{text}</p>
}

function ControlButton({ children, onClick, disabled, label, primary = false }) {
  return (
    <button
      type="button"
      title={label}
      aria-label={label}
      disabled={disabled}
      onClick={onClick}
      className={cx(
        'tw:rounded-md tw:px-2.5 tw:py-1 tw:font-medium tw:disabled:opacity-50',
        primary
          ? 'tw:bg-[var(--wt-accent)] tw:text-[var(--wt-accent-foreground)]'
          : 'tw:border tw:border-[var(--wt-border)] tw:text-[var(--wt-text)] tw:hover:bg-[var(--wt-hover)]',
      )}
    >
      {children}
    </button>
  )
}

function Scrubber({ disabled, currentMs, totalMs, markers, onSeek }) {
  const barRef = useRef(null)
  const [drag, setDrag] = useState(null)
  const [hover, setHover] = useState(null)

  const offsetAt = (clientX) => {
    const box = barRef.current.getBoundingClientRect()

    return Math.round(Math.min(1, Math.max(0, (clientX - box.left) / box.width)) * totalMs)
  }
  const percent = (offsetMs) => `${(Math.min(totalMs, Math.max(0, offsetMs)) / Math.max(1, totalMs)) * 100}%`
  const shown = drag ?? currentMs

  useEffect(() => {
    if (drag === null) {
      return undefined
    }
    const release = () => {
      onSeek(drag)
      setDrag(null)
    }
    window.addEventListener('pointerup', release)

    return () => window.removeEventListener('pointerup', release)
  }, [drag, onSeek])

  return (
    <div className="tw:px-3 tw:pt-2">
      <div
        ref={barRef}
        className={cx('tw:relative tw:h-4 tw:select-none', disabled ? 'tw:opacity-50' : 'tw:cursor-pointer')}
        onPointerDown={(event) => !disabled && setDrag(offsetAt(event.clientX))}
        onPointerMove={(event) => {
          if (disabled) {
            return
          }
          const offset = offsetAt(event.clientX)
          setHover(offset)
          if (drag !== null) {
            setDrag(offset)
          }
        }}
        onPointerLeave={() => setHover(null)}
      >
        <div className="tw:absolute tw:inset-x-0 tw:top-1.5 tw:h-1 tw:rounded-full tw:bg-[var(--wt-border)]" />
        <div className="tw:absolute tw:left-0 tw:top-1.5 tw:h-1 tw:rounded-full tw:bg-[var(--wt-accent)]" style={{ width: percent(shown) }} />
        {markers.map((marker) => (
          <button
            key={marker.offset}
            type="button"
            title={markerTitle(marker)}
            onPointerDown={(event) => event.stopPropagation()}
            onClick={() => onSeek(marker.offset)}
            className="tw:absolute tw:top-0.5 tw:h-2 tw:w-2 tw:-translate-x-1/2 tw:rounded-full tw:ring-2 tw:ring-[var(--wt-raised)]"
            style={{ left: percent(marker.offset), background: MARKER_COLOR[marker.kind] }}
          />
        ))}
        <div
          className="tw:absolute tw:top-0.5 tw:h-3 tw:w-3 tw:-translate-x-1/2 tw:rounded-full tw:border-2 tw:border-[var(--wt-raised)] tw:bg-[var(--wt-accent)]"
          style={{ left: percent(shown) }}
        />
        {hover !== null && (
          <span
            className="tw:pointer-events-none tw:absolute tw:-top-5 tw:-translate-x-1/2 tw:rounded tw:bg-[var(--wt-text)] tw:px-1 tw:text-[10px] tw:text-[var(--wt-bg)]"
            style={{ left: percent(hover) }}
          >
            {clock(hover)}
          </span>
        )}
      </div>
    </div>
  )
}

function Panel({ meta, currentMs, playing, tags, onSeek }) {
  const [tab, setTab] = useState(() => {
    const requested = typeof window === 'undefined' ? null : new URL(window.location.href).searchParams.get('tab')

    return TABS.some((item) => item.key === requested) ? requested : 'activity'
  })

  const lists = useMemo(() => {
    if (!meta) {
      return { activity: [], network: [], console: [], errors: [] }
    }
    const sorted = (entries) => [...entries].sort((a, b) => a.timestamp - b.timestamp)

    return {
      activity: sorted([...meta.frames.activity, ...meta.frames.navigation, ...meta.errors]),
      network: sorted(meta.frames.network),
      console: sorted(meta.frames.console),
      errors: sorted(meta.errors),
    }
  }, [meta])

  const choose = (key) => {
    setTab(key)
    const url = new URL(window.location.href)
    url.searchParams.set('tab', key)
    window.history.replaceState(window.history.state, '', url)
  }

  const visibleTabs = TABS.filter((item) => item.key !== 'console' || lists.console.length > 0)

  return (
    <div className={cx(CARD, 'tw:flex tw:max-h-[760px] tw:min-w-0 tw:flex-col tw:overflow-hidden')}>
      <div className="tw:flex tw:gap-1 tw:border-b tw:border-[var(--wt-border)] tw:px-2 tw:py-1.5">
        {visibleTabs.map((item) => (
          <button
            key={item.key}
            type="button"
            onClick={() => choose(item.key)}
            className={cx(
              'tw:flex tw:items-center tw:gap-1 tw:rounded tw:px-2 tw:py-1 tw:text-xs tw:font-medium',
              tab === item.key
                ? 'tw:bg-[var(--wt-accent-soft)] tw:text-[var(--wt-accent)]'
                : 'tw:text-[var(--wt-text-muted)] tw:hover:bg-[var(--wt-hover)]',
            )}
          >
            {item.label}
            {lists[item.key]?.length > 0 && <span className="tw:text-[10px] tw:opacity-70">{lists[item.key].length}</span>}
          </button>
        ))}
      </div>

      <div className="tw:min-h-0 tw:flex-1 tw:overflow-y-auto tw:text-xs">
        {tab === 'tags' ? (
          <TagTable tags={tags} />
        ) : !meta ? (
          <p className="tw:px-4 tw:py-8 tw:text-center tw:text-[var(--wt-text-faint)]">Waiting for the recording…</p>
        ) : (
          <EntryList entries={lists[tab]} kind={tab} startTime={meta.startTime} currentMs={currentMs} follow={playing} onSeek={onSeek} />
        )}
      </div>
    </div>
  )
}

function EntryList({ entries, kind, startTime, currentMs, follow, onSeek }) {
  const offsets = useMemo(() => entries.map((entry) => entry.timestamp - startTime), [entries, startTime])
  const active = indexAt(offsets, currentMs)
  const activeRef = useRef(null)

  useEffect(() => {
    if (follow && activeRef.current) {
      activeRef.current.scrollIntoView({ block: 'nearest' })
    }
  }, [active, follow])

  if (entries.length === 0) {
    return <p className="tw:px-4 tw:py-8 tw:text-center tw:text-[var(--wt-text-faint)]">Nothing recorded here.</p>
  }

  return (
    <ol className="tw:divide-y tw:divide-[var(--wt-border)]">
      {entries.map((entry, index) => (
        <li
          key={`${entry.timestamp}-${index}`}
          ref={index === active ? activeRef : null}
          className={cx('tw:flex tw:items-start tw:gap-2.5 tw:px-3 tw:py-2', index === active && 'tw:bg-[var(--wt-hover)]')}
        >
          <button
            type="button"
            onClick={() => onSeek(offsets[index])}
            className="tw:w-11 tw:shrink-0 tw:text-left tw:tabular-nums tw:text-[var(--wt-text-muted)] tw:hover:text-[var(--wt-text)]"
          >
            {clock(offsets[index])}
          </button>
          <EntryBody entry={entry} kind={kind} />
        </li>
      ))}
    </ol>
  )
}

function EntryBody({ entry, kind }) {
  if (kind === 'network') {
    return (
      <span className="tw:min-w-0 tw:flex-1">
        <span className="tw:flex tw:items-center tw:gap-2">
          <span>{entry.method}</span>
          <span style={{ color: entry.failed ? 'var(--wt-level-error)' : 'var(--wt-text-muted)' }}>{entry.status ?? ''}</span>
          <span className="tw:ml-auto tw:tabular-nums tw:text-[var(--wt-text-faint)]">{Math.round(entry.durationMs)} ms</span>
        </span>
        <span className="tw:block tw:truncate tw:text-[var(--wt-text-muted)]" title={entry.detail}>
          {shortUrl(entry.detail)}
        </span>
      </span>
    )
  }

  if (kind === 'console') {
    const tone = { error: 'var(--wt-level-error)', warn: 'var(--wt-level-warning)', warning: 'var(--wt-level-warning)' }[entry.level]

    return (
      <span className="tw:min-w-0 tw:flex-1 tw:break-words" style={{ color: tone ?? 'var(--wt-text)' }}>
        {entry.detail}
      </span>
    )
  }

  const detail = entry.kind === 'navigation' ? shortUrl(entry.detail) : entry.detail

  return (
    <>
      <span
        className="tw:mt-1.5 tw:h-1.5 tw:w-1.5 tw:shrink-0 tw:rounded-full"
        style={{ background: MARKER_COLOR[entry.kind] ?? 'var(--wt-text-faint)' }}
      />
      <span className="tw:min-w-0 tw:flex-1">
        <span className="tw:block" style={entry.kind === 'error' ? { color: 'var(--wt-level-error)', fontWeight: 600 } : undefined}>
          {kind === 'errors' ? entry.detail : entry.label}
        </span>
        <span className="tw:block tw:truncate tw:text-[var(--wt-text-muted)]" title={detail}>
          {kind === 'errors' ? entry.label : detail}
        </span>
      </span>
      {entry.kind === 'error' && entry.url && (
        <a href={entry.url} className="tw:shrink-0 tw:text-[var(--wt-text-muted)] tw:hover:underline">
          Open issue
        </a>
      )}
    </>
  )
}

function TagTable({ tags }) {
  if (!tags?.length) {
    return <p className="tw:px-4 tw:py-8 tw:text-center tw:text-[var(--wt-text-faint)]">No tags.</p>
  }

  return (
    <table className="tw:w-full">
      <tbody className="tw:divide-y tw:divide-[var(--wt-border)]">
        {tags.map((tag) => (
          <tr key={tag.label}>
            <td className="tw:w-32 tw:px-3 tw:py-1.5 tw:align-top tw:text-[var(--wt-text-muted)]">{tag.label}</td>
            <td className="tw:px-3 tw:py-1.5 tw:break-all">{tag.value}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}
