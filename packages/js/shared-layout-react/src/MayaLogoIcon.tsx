/**
 * Logo Maya por defecto — cuadro azul con "M" en blanco.
 * Sirve como fallback cuando el consumidor no aporta `brandLogoUrl`.
 */
export function MayaLogoIcon({ size = 32 }: { size?: number }) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 32 32"
      role="img"
      aria-label="Maya"
      xmlns="http://www.w3.org/2000/svg"
    >
      <rect x="0" y="0" width="32" height="32" rx="9" fill="#002FA7" />
      <path
        d="M8.5 22.5V10.5h2.6l4.4 7.6 4.4-7.6h2.6v12h-2.4v-7.5l-3.6 6.1h-2l-3.6-6.1v7.5z"
        fill="#FFFFFF"
        fillOpacity="0.96"
      />
    </svg>
  )
}
