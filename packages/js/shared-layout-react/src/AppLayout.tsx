import type { ReactNode } from 'react'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { Outlet } from 'react-router-dom'
import { Sidebar } from './Sidebar'
import { useDarkMode } from './useDarkMode'
import { TopBar } from './TopBar'
import { UserMenu } from './UserMenu'
import type { NavItem } from './types'

type AppLayoutProps = {
  navItems: NavItem[]
  brandName: string
  brandVersion?: string
  /** Imagen del logo de la app (opcional). Si no se aporta, usa logo Maya. */
  brandLogoUrl?: string

  // Datos de usuario (menú de la barra superior)
  userName: string
  userEmail?: string
  userInitials: string
  userAvatarUrl?: string | null
  onLogout: () => void
  onProfile?: () => void

  /** Bloque de favoritos del menú lateral (típicamente <SidebarFavorites />). */
  favoritesSlot?: ReactNode
  /** Notificaciones de la barra superior (típicamente <NotificationsBell />). */
  notificationsSlot?: ReactNode

  /** Si se aporta, renderiza children en lugar de <Outlet />. */
  children?: ReactNode
}

const COLLAPSED_KEY = 'maya-sidebar-collapsed'

function readCollapsed(): boolean {
  try {
    return localStorage.getItem(COLLAPSED_KEY) === '1'
  } catch {
    return false
  }
}

/**
 * Layout principal Maya.
 * - Barra superior fija: botón del menú, marca, notificaciones y usuario (tema,
 *   perfil y cerrar sesión).
 * - Menú lateral plegable con navegación y favoritos; recuerda si estaba plegado.
 * - El contenido renderiza las rutas; cada página gestiona su `<PageTitle>`.
 *
 * Skip-link `#main-content` para WCAG 2.4.1 (Bypass Blocks).
 */
export function AppLayout({
  navItems,
  brandName,
  brandVersion,
  brandLogoUrl,
  userName,
  userEmail,
  userInitials,
  userAvatarUrl,
  onLogout,
  onProfile,
  favoritesSlot,
  notificationsSlot,
  children,
}: AppLayoutProps) {
  const { t } = useTranslation('common')
  const { isDark, toggle: handleToggleDark } = useDarkMode()
  const [sidebarCollapsed, setSidebarCollapsed] = useState(readCollapsed)
  const [mobileOpen, setMobileOpen] = useState(false)

  useEffect(() => {
    try {
      localStorage.setItem(COLLAPSED_KEY, sidebarCollapsed ? '1' : '0')
    } catch {
      // Sin almacenamiento disponible: el menú funciona igual, solo no se recuerda.
    }
  }, [sidebarCollapsed])

  // Exponemos el ancho efectivo del sidebar como CSS variable para que
  // overlays/modales descendientes puedan posicionarse al lado del aside
  // sin cubrirlo. Se actualiza con la transición y respeta el modo móvil.
  const sidebarWidthDesktop = sidebarCollapsed ? '3.75rem' : '15.625rem'

  return (
    <div
      className="min-h-screen bg-app-gradient font-sans"
      style={{ ['--sidebar-w' as string]: sidebarWidthDesktop }}
    >
      {/* Skip-link: visible solo al recibir foco con Tab. WCAG 2.4.1. */}
      <a
        href="#main-content"
        className="
          sr-only focus:not-sr-only
          focus:fixed focus:top-2 focus:left-2 focus:z-[var(--z-index-toast,500)]
          focus:px-3 focus:py-2 focus:rounded-md
          focus:bg-gradient-primary focus:text-text-inverse
          focus:shadow-card-md focus:outline-none focus:ring-2 focus:ring-odoo-purple/35
          text-sm font-semibold
        "
      >
        {t('layout.skipToContent', { defaultValue: 'Skip to main content' })}
      </a>

      <TopBar
        brandName={brandName}
        brandLogoUrl={brandLogoUrl}
        sidebarCollapsed={sidebarCollapsed}
        onToggleSidebar={() => setSidebarCollapsed((prev) => !prev)}
        mobileOpen={mobileOpen}
        onToggleMobile={() => setMobileOpen((prev) => !prev)}
        notificationsSlot={notificationsSlot}
        userSlot={
          <UserMenu
            userName={userName}
            userEmail={userEmail}
            userInitials={userInitials}
            userAvatarUrl={userAvatarUrl}
            onLogout={onLogout}
            onProfile={onProfile}
            isDark={isDark}
            onToggleDark={handleToggleDark}
          />
        }
      />

      <Sidebar
        navItems={navItems}
        brandVersion={brandVersion}
        collapsed={sidebarCollapsed}
        mobileOpen={mobileOpen}
        onMobileClose={() => setMobileOpen(false)}
        favoritesSlot={favoritesSlot}
      />

      <div
        className={`flex flex-col min-h-screen pt-[var(--topbar-h,3rem)] transition-[margin] duration-200 ${
          sidebarCollapsed ? 'md:ml-[3.75rem]' : 'md:ml-[15.625rem]'
        }`}
      >
        <main
          id="main-content"
          tabIndex={-1}
          className="flex-1 p-4 sm:p-6 overflow-x-clip focus-visible:outline-none"
        >
          {children ?? <Outlet />}
        </main>
      </div>
    </div>
  )
}
