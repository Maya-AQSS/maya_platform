import type { ReactNode } from 'react'

export type AlertTone = 'danger' | 'warning' | 'info' | 'success'

type Props = {
  tone?: AlertTone
  title?: ReactNode
  children: ReactNode
  icon?: ReactNode
  className?: string
  /** Se anuncia con role="alert" + aria-live="assertive" cuando tone="danger". */
  live?: boolean
}

const toneClass: Record<AlertTone, string> = {
  danger: 'border-danger/25 bg-danger/6 text-danger-dark dark:text-danger',
  warning: 'border-warning/40 bg-warning/10 text-warning-dark dark:text-warning',
  info: 'border-info/25 bg-info/6 text-info-dark dark:text-info',
  success: 'border-success/25 bg-success/6 text-success-dark dark:text-success',
}

const defaultIcon: Record<AlertTone, string> = {
  danger: '⚠️',
  warning: '⚠️',
  info: 'ℹ️',
  success: '✅',
}

export function Alert({ tone = 'info', title, children, icon, className = '', live }: Props) {
  const isLive = live ?? tone === 'danger'
  const computedIcon = icon ?? defaultIcon[tone]
  return (
    <div
      role={isLive ? 'alert' : 'status'}
      aria-live={isLive ? 'assertive' : 'polite'}
      className={`flex gap-3 rounded-lg border px-3 py-2.5 text-sm ${toneClass[tone]} ${className}`}
    >
      {computedIcon ? <span aria-hidden className="shrink-0 text-base leading-none mt-0.5">{computedIcon}</span> : null}
      <div className="min-w-0 flex-1">
        {title ? <p className="font-semibold leading-tight mb-0.5">{title}</p> : null}
        <div className="leading-relaxed">{children}</div>
      </div>
    </div>
  )
}
