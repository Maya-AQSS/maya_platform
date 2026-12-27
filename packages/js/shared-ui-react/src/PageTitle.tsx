import type { ReactNode } from 'react'
import { BackButton } from './BackButton'

type Props = {
  title: ReactNode
  /** Descripción opcional bajo el título. */
  subtitle?: ReactNode
  /** Acción/es a la derecha (botones, selectores). */
  actions?: ReactNode
  /** Si se aporta, muestra una flecha de volver a la izquierda del título. */
  onBack?: () => void
  /** Texto accesible del botón volver. Default: i18n `actions.back` ("Volver"). */
  backLabel?: string
  /** Si se aporta, se inserta como bloque adicional (filtros, tabs) bajo título. */
  meta?: ReactNode
  className?: string
  /** @deprecated Sin efecto: el título siempre es texto. */
  image?: { src: string; alt?: string }
  /** @deprecated Sin efecto: el título va alineado a la izquierda. */
  centerOnMobile?: boolean
}

/**
 * Encabezado de página: volver, título y descripción a la izquierda; acciones a
 * la derecha; línea inferior que lo separa del contenido.
 *
 *   <PageTitle title="Roles" actions={<Button>+ Nuevo</Button>} />
 *   <PageTitle title="Detalle" onBack={() => navigate(-1)} />
 */
export function PageTitle({
  title,
  subtitle,
  actions,
  onBack,
  backLabel,
  meta,
  className = '',
}: Props) {
  return (
    <header
      className={`w-full mb-5 pb-4 border-b border-ui-border dark:border-ui-dark-border ${className}`.trim()}
    >
      <div className="flex flex-wrap items-center gap-x-4 gap-y-3 min-h-[2.25rem]">
        {/* Si al título le quedan menos de 14rem, las acciones bajan de línea. */}
        <div className="flex min-w-0 flex-[1_1_14rem] items-center gap-2">
          {onBack ? <BackButton onClick={onBack} label={backLabel} className="-ml-2 shrink-0" /> : null}
          <div className="min-w-0">
            <h1 className="m-0 font-display text-2xl font-[650] leading-tight text-text-primary dark:text-text-dark-primary break-words">
              {title}
            </h1>
            {subtitle ? (
              <p className="m-0 mt-1 text-sm text-text-secondary dark:text-text-dark-secondary">
                {subtitle}
              </p>
            ) : null}
          </div>
        </div>

        {actions ? (
          <div className="flex flex-wrap items-center justify-end gap-2">{actions}</div>
        ) : null}
      </div>
      {meta ? <div className="mt-4">{meta}</div> : null}
    </header>
  )
}
