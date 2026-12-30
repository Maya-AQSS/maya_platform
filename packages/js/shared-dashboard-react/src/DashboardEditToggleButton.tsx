import { useTranslation } from 'react-i18next'

interface Props {
  editable: boolean
  onToggle: () => void
  /** Texto del botón cuando NO está en modo edit. Si no se pasa, usa i18n. */
  editLabel?: string
  /** Texto del botón cuando SÍ está en modo edit. Si no se pasa, usa i18n. */
  exitLabel?: string
}

/**
 * Botón compartido para entrar/salir del modo edición de los paneles
 * dashboard.
 *
 * Texto y estilo idéntico en las 4 apps Maya:
 * - Modo lectura: azul primario + label de i18n
 * - Modo edit:    fondo verde + label de i18n
 *
 * En viewports < sm el texto se oculta y queda solo el icono (forma circular).
 */
export function DashboardEditToggleButton({
  editable,
  onToggle,
  editLabel,
  exitLabel,
}: Props) {
  const { t } = useTranslation('common')
  const label = editable
    ? (exitLabel ?? t('dashboard.exitEdit', { defaultValue: 'Done' }))
    : (editLabel ?? t('actions.edit', { defaultValue: 'Edit' }))

  return (
    <button
      type="button"
      onClick={onToggle}
      aria-pressed={editable}
      aria-label={label}
      title={label}
      className={[
        // Mismo radio y altura que los botones del resto de la app (Button.tsx).
        'inline-flex items-center justify-center h-9 px-4 rounded-md',
        'text-sm font-medium',
        'transition-colors',
        'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-odoo-purple/40',
        editable
          ? 'bg-success hover:bg-success-dark text-text-inverse border border-transparent'
          : 'bg-gradient-primary bg-gradient-primary-hover text-text-inverse border border-transparent',
      ].join(' ')}
    >
      {label}
    </button>
  )
}
