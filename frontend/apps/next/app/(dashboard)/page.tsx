import { SetPageTitle } from '@/components/page-title'
import { HomeScreen } from '@/features/home/HomeScreen'

export default function HomePage() {
  return (
    <>
      {/* Sin esto el encabezado conservaba el título de la página anterior al
          volver a Inicio (p. ej. tras la redirección de las listas viejas de
          vínculos, spec 007). */}
      <SetPageTitle title="Inicio" />
      {/* Spec 017 (T007): resumen de pendientes por rol; reemplaza el panel provisional. */}
      <HomeScreen />
    </>
  )
}
