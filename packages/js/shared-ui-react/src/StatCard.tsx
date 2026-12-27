import type { ReactNode } from 'react'
import { IconPill } from './IconPill'

type Props = {
  /** Etiqueta secundaria (ej: "Ventas totales"). */
  label: ReactNode
  /** Valor protagonista (ej: "95k", "82%"). Acepta string o ReactNode. */
  value: ReactNode
  /** Icono, en un recuadro suave a la derecha. */
  icon?: ReactNode
  /** Variación porcentual respecto a un periodo anterior (positiva o negativa). */
  deltaPct?: number
  /** Texto del periodo de comparación (ej: "vs mes anterior"). */
  deltaPeriod?: string
  /** @deprecated Sin efecto: la cifra va en el color del texto. */
  gradient?: boolean
  /** Tamaño visual del valor. */
  size?: 'sm' | 'md' | 'lg'
  className?: string
}

const valueSize: Record<NonNullable<Props['size']>, string> = {
  sm: 'text-2xl',
  md: 'text-3xl',
  lg: 'text-4xl',
}

/**
 * Tarjeta de indicador: etiqueta, cifra, icono opcional y variación.
 *
 *   <StatCard label="Emails" value="95k" deltaPct={12} deltaPeriod="vs sem anterior" />
 */
export function StatCard({
  label,
  value,
  icon,
  deltaPct,
  deltaPeriod,
  size = 'md',
  className = '',
}: Props) {
  const hasDelta = typeof deltaPct === 'number' && Number.isFinite(deltaPct)
  const positive = hasDelta && (deltaPct as number) > 0
  const negative = hasDelta && (deltaPct as number) < 0
  return (
    <div
      className={[
        'rounded-2xl border border-ui-border-l dark:border-ui-dark-border-l',
        'bg-ui-card dark:bg-ui-dark-card shadow-card',
        'px-[18px] py-4 flex flex-col gap-1.5',
        className,
      ].join(' ').trim()}
    >
      <div className="flex items-start justify-between gap-2">
        <span className="min-w-0 truncate text-sm font-medium text-text-secondary dark:text-text-dark-secondary">
          {label}
        </span>
        {icon ? <IconPill>{icon}</IconPill> : null}
      </div>
      <div
        className={[
          'font-display font-bold tracking-[-0.025em] leading-tight tabular-nums',
          'text-text-primary dark:text-text-dark-primary',
          valueSize[size],
        ].join(' ')}
      >
        {value}
      </div>
      {hasDelta ? (
        <div
          className={[
            'mt-1 inline-flex items-center gap-1.5 text-xs font-semibold',
            positive ? 'text-success' : '',
            negative ? 'text-danger' : '',
            !positive && !negative ? 'text-text-secondary dark:text-text-dark-secondary' : '',
          ].join(' ').trim()}
        >
          <span aria-hidden>{positive ? '▲' : negative ? '▼' : '–'}</span>
          <span>{Math.abs(deltaPct as number).toFixed(1)}%</span>
          {deltaPeriod ? (
            <span className="font-normal text-text-muted dark:text-text-dark-muted">
              {deltaPeriod}
            </span>
          ) : null}
        </div>
      ) : null}
    </div>
  )
}
