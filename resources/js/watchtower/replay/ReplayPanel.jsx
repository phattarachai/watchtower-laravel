import { useEffect, useMemo, useRef, useState } from 'react'

import { CARD } from '../badges'
import { cx } from '../lib'
import { clock } from './clock'
import { indexAt, shortUrl } from './events'
import { MARKER_COLOR } from './markers'

const TABS = [
  { key: 'activity', label: 'Breadcrumbs' },
  { key: 'network', label: 'Network' },
  { key: 'console', label: 'Console' },
  { key: 'errors', label: 'Errors' },
  { key: 'tags', label: 'Tags' },
]

export function ReplayPanel({ meta, currentMs, playing, tags, onSeek }) {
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
