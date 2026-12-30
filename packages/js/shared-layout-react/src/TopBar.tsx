import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { MayaLogoIcon } from './MayaLogoIcon'
import { HamburgerIcon } from './navIcons'

interface TopBarProps {
  brandName: string
  /** URL de imagen del logo. Si no se aporta, se usa `<MayaLogoIcon />`. */
  brandLogoUrl?: string
  sidebarCollapsed: boolean
  /** Pliega o despliega el menú lateral (escritorio). */
  onToggleSidebar: () => void
  mobileOpen: boolean
  /** Abre o cierra el menú lateral (móvil). */
  onToggleMobile: () => void
  /** Notificaciones (típicamente <NotificationsBell />). */
  notificationsSlot?: ReactNode
  /** Menú de usuario. */
  userSlot: ReactNode
}

const toggleClass =
  'items-center justify-center w-9 h-9 shrink-0 rounded-md border border-ui-border dark:border-ui-dark-border ' +
  'text-text-secondary dark:text-text-dark-secondary hover:text-odoo-purple hover:bg-ui-sidebar-hover dark:hover:bg-white/8 ' +
  'transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-odoo-purple/40'

/**
 * Barra superior fija: botón del menú, marca, notificaciones y usuario.
 * Su altura es `--topbar-h` (definida en shared-styles).
 */
export function TopBar({
  brandName,
  brandLogoUrl,
  sidebarCollapsed,
  onToggleSidebar,
  mobileOpen,
  onToggleMobile,
  notificationsSlot,
  userSlot,
}: TopBarProps) {
  const { t } = useTranslation('common')

  return (
    <header className="fixed inset-x-0 top-0 z-[110] h-[var(--topbar-h,3rem)] flex items-center gap-3 px-3 bg-ui-topbar dark:bg-ui-dark-topbar border-b-2 border-odoo-purple dark:border-ui-dark-border text-text-primary dark:text-text-dark-primary shadow-topbar">
      <button
        type="button"
        onClick={onToggleMobile}
        aria-expanded={mobileOpen}
        aria-label={
          mobileOpen
            ? t('layout.collapseSidebarMenu', { defaultValue: 'Collapse side menu' })
            : t('layout.openSidebarMenu', { defaultValue: 'Open side menu' })
        }
        className={`inline-flex md:hidden ${toggleClass}`}
      >
        <HamburgerIcon />
      </button>
      <button
        type="button"
        onClick={onToggleSidebar}
        aria-expanded={!sidebarCollapsed}
        aria-label={
          sidebarCollapsed
            ? t('layout.expandSidebarMenu', { defaultValue: 'Expand side menu' })
            : t('layout.collapseSidebarMenu', { defaultValue: 'Collapse side menu' })
        }
        className={`hidden md:inline-flex ${toggleClass}`}
      >
        <HamburgerIcon />
      </button>

      <span className="flex min-w-0 items-center gap-2.5">
        {brandLogoUrl ? (
          <img src={brandLogoUrl} alt="" className="w-7 h-7 shrink-0 object-contain" />
        ) : (
          <MayaLogoIcon size={26} />
        )}
        <span className="truncate text-base font-bold tracking-tight">{brandName}</span>
      </span>

      <div className="ml-auto flex shrink-0 items-center gap-2">
        {notificationsSlot}
        {userSlot}
      </div>
    </header>
  )
}
