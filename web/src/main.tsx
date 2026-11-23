import '@fontsource-variable/onest/index.css'
import { createRoot } from 'react-dom/client'
import App from './App'
import { init } from './analytics'
import './styles.css'

const root = createRoot(document.getElementById('root')!)

if (location.pathname === '/admin' || location.pathname.startsWith('/admin/')) {
  // Админка — отдельный чанк: код и стили подгружаются только здесь, статистика посетителей не запускается.
  import('./admin/AdminApp').then(({ default: AdminApp }) => root.render(<AdminApp />))
} else {
  init()
  root.render(<App />)
}
