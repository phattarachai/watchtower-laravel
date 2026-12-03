import { CARD, Chip } from './badges'
import { cx, formatDateTime } from './lib'
import { durationLabel } from './replay/clock'
import { ReplayPlayer } from './replay/ReplayPlayer'

/** One replay: a header modelled on Sentry's Replay Details, then the player beside its panel. */
export function ReplayDetail({ replay, player, tags, endpoints }) {
  const facts = [
    replay.user,
    replay.device,
    replay.environment,
    replay.release,
    `${replay.segment_count} segment${replay.segment_count === 1 ? '' : 's'}`,
  ].filter(Boolean)

  return (
    <div className="tw:flex tw:flex-col tw:gap-4">
      <div className={cx(CARD, 'tw:p-4')}>
        <a href={endpoints.replays} className="tw:text-[11px] tw:text-[var(--wt-text-muted)] tw:hover:underline">
          ← Back to replays
        </a>
        <div className="tw:mt-2 tw:flex tw:flex-wrap tw:items-center tw:gap-2">
          <Chip>{replay.type === 'session' ? 'whole session' : 'on error'}</Chip>
          {replay.project && <Chip>{replay.project}</Chip>}
          {replay.truncated_reason && <Chip>stopped: {replay.truncated_reason}</Chip>}
        </div>
        <h1 className="tw:mt-1.5 tw:font-mono tw:text-sm tw:font-semibold tw:break-all">{replay.path ?? replay.id}</h1>
        <div className="tw:mt-1 tw:flex tw:flex-wrap tw:gap-2 tw:text-[11px] tw:text-[var(--wt-text-muted)]">
          <span>{formatDateTime(replay.started_at)}</span>
          <span>· {durationLabel(replay.duration_s)}</span>
          <span style={replay.error_count > 0 ? { color: 'var(--wt-level-error)' } : undefined}>
            · {replay.error_count} error{replay.error_count === 1 ? '' : 's'}
          </span>
          {facts.map((fact) => (
            <span key={fact}>· {fact}</span>
          ))}
        </div>
      </div>

      <ReplayPlayer config={player} endpoints={endpoints} tags={tags} panel />
    </div>
  )
}

/** The issue page's replay card: the linked replay, opened 5 s before the error. */
export function IssueReplay({ replay, endpoints }) {
  if (!replay) {
    return null
  }

  return (
    <div className="tw:flex tw:flex-col tw:gap-2">
      <div className="tw:flex tw:flex-wrap tw:items-center tw:gap-2 tw:text-xs">
        <span className="tw:font-semibold">Session Replay</span>
        <span className="tw:text-[var(--wt-text-muted)]">
          {replay.type === 'session' ? 'whole session' : 'on error'} · {durationLabel(replay.duration_s)}
          {replay.is_selected_event ? '' : ' · from another event of this issue'}
        </span>
        <a href={replay.player.url} className="tw:ml-auto tw:text-[var(--wt-accent)] tw:hover:underline">
          Open replay →
        </a>
      </div>
      <ReplayPlayer config={replay.player} endpoints={endpoints} />
    </div>
  )
}
