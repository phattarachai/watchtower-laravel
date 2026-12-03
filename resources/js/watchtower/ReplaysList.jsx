import { CARD, Chip } from './badges'
import { Pagination, Select } from './IssuesList'
import { cx, formatDateTime, relativeTime, withId, withQuery } from './lib'
import { durationLabel } from './replay/clock'

/**
 * Stored Session Replays, most recently active first. The entry URL shows as
 * a path; filtering is a full navigation so the URL describes the screen.
 */
export function ReplaysList({ replays, filters, projects, endpoints }) {
  const rows = replays?.data ?? []
  const go = (changes) => window.location.assign(withQuery(endpoints.replays, { ...filters, page: null, ...changes }))

  return (
    <div className="tw:flex tw:flex-col tw:gap-4">
      <div className="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
        <form
          className="tw:min-w-56 tw:flex-1"
          onSubmit={(event) => {
            event.preventDefault()
            go({ user: new FormData(event.currentTarget).get('user') })
          }}
        >
          <input
            name="user"
            defaultValue={filters?.user ?? ''}
            placeholder="User id, email or username"
            className="tw:w-full tw:rounded-md tw:border tw:border-[var(--wt-border)] tw:bg-[var(--wt-bg)] tw:px-2.5 tw:py-1.5 tw:text-xs tw:outline-none"
          />
        </form>
        <Select
          value={filters?.project_id ?? ''}
          onChange={(value) => go({ project_id: value })}
          placeholder="All projects"
          options={(projects ?? []).map((project) => ({ value: project.id, label: project.name }))}
        />
        <Select
          value={filters?.type ?? ''}
          onChange={(value) => go({ type: value })}
          placeholder="On error and sessions"
          options={[
            { value: 'buffer', label: 'On error (buffer)' },
            { value: 'session', label: 'Whole session' },
          ]}
        />
      </div>

      <div className={cx(CARD, 'tw:overflow-x-auto')}>
        {rows.length === 0 ? (
          <p className="tw:px-4 tw:py-10 tw:text-center tw:text-xs tw:text-[var(--wt-text-muted)]">
            No replays yet. Turn a project's replay switch on under Settings, and start the browser SDK's
            replayIntegration().
          </p>
        ) : (
          <table className="tw:w-full tw:text-xs">
            <thead className="tw:bg-[var(--wt-header)] tw:text-left tw:text-[11px] tw:text-[var(--wt-text-muted)]">
              <tr>
                <th className="tw:px-4 tw:py-2 tw:font-medium">Recorded</th>
                <th className="tw:px-3 tw:py-2 tw:font-medium">Length</th>
                <th className="tw:px-3 tw:py-2 tw:font-medium">Page</th>
                <th className="tw:px-3 tw:py-2 tw:font-medium">User</th>
                <th className="tw:px-3 tw:py-2 tw:font-medium">Device</th>
                <th className="tw:px-3 tw:py-2 tw:font-medium">Env</th>
                <th className="tw:px-3 tw:py-2 tw:text-right tw:font-medium">Errors</th>
              </tr>
            </thead>
            <tbody className="tw:divide-y tw:divide-[var(--wt-border)]">
              {rows.map((replay) => {
                const href = withId(endpoints.replay, replay.id)

                return (
                  <tr key={replay.id} className="tw:hover:bg-[var(--wt-hover)]">
                    <td className="tw:px-4 tw:py-2.5 tw:whitespace-nowrap">
                      <a href={href} className="tw:font-medium tw:text-[var(--wt-text)] tw:hover:underline" title={formatDateTime(replay.started_at)}>
                        {relativeTime(replay.started_at)}
                      </a>
                      <span className="tw:ml-2">
                        <Chip>{replay.type === 'session' ? 'session' : 'on error'}</Chip>
                      </span>
                    </td>
                    <td className="tw:px-3 tw:py-2.5 tw:tabular-nums">{durationLabel(replay.duration_s)}</td>
                    <td className="tw:max-w-64 tw:truncate tw:px-3 tw:py-2.5 tw:font-mono" title={replay.path ?? ''}>
                      {replay.path ?? '—'}
                    </td>
                    <td className="tw:max-w-48 tw:truncate tw:px-3 tw:py-2.5">{replay.user ?? '—'}</td>
                    <td className="tw:px-3 tw:py-2.5 tw:whitespace-nowrap tw:text-[var(--wt-text-muted)]">{replay.device ?? '—'}</td>
                    <td className="tw:px-3 tw:py-2.5 tw:text-[var(--wt-text-muted)]">{replay.environment ?? '—'}</td>
                    <td
                      className="tw:px-3 tw:py-2.5 tw:text-right tw:tabular-nums"
                      style={replay.error_count > 0 ? { color: 'var(--wt-level-error)', fontWeight: 600 } : undefined}
                    >
                      {replay.error_count}
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        )}
      </div>

      <Pagination meta={replays?.meta} filters={filters} endpoint={endpoints.replays} />
    </div>
  )
}
