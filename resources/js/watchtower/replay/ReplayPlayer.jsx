import { useRef, useState } from 'react'

import { CARD } from '../badges'
import { cx } from '../lib'
import { clock } from './clock'
import { shortUrl, urlAt } from './events'
import { bucketMarkers } from './markers'
import { ReplayPanel } from './ReplayPanel'
import { Scrubber } from './Scrubber'
import { useReplayPlayer } from './useReplayPlayer'

const REWIND_MS = 10_000
const SPEEDS = [1, 2, 4, 8]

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

  const { playerRef, state, meta, currentMs, playing, viewportLabel, seek } = useReplayPlayer({ config, endpoints, cardRef, stageRef })
  const [speed, setSpeed] = useState(1)
  const [skipInactive, setSkipInactive] = useState(true)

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
      <ReplayPanel meta={ready ? meta : null} currentMs={currentMs} playing={playing} tags={tags} onSeek={seek} />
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
