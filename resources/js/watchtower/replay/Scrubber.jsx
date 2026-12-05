import { useEffect, useRef, useState } from 'react'

import { cx } from '../lib'
import { clock } from './clock'
import { MARKER_COLOR, markerTitle } from './markers'

export function Scrubber({ disabled, currentMs, totalMs, markers, onSeek }) {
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
