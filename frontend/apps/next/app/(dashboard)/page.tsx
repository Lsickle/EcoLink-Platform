import { SetPageTitle } from '@/components/page-title'
import { WelcomeScreen } from '@/features/home/WelcomeScreen'

export default function HomePage() {
  return (
    <>
      {/* Sin esto el encabezado conservaba el título de la página anterior al
          volver a Inicio (p. ej. tras la redirección de las listas viejas de
          vínculos, spec 007). */}
      <SetPageTitle title="Inicio" />
      <WelcomeScreen />
    </>
  )
}
