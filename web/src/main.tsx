import { createRoot } from 'react-dom/client'
import App from './App'
import { init } from './analytics'
import './styles.css'

const root = createRoot(document.getElementById('root')!)

if (location.pathname === '/admin' || location.pathname.startsWith('/admin/')) {
  // Админка — отдельный чанк: код и стили подгружаются только здесь, статистика посетителей не запускается.
  // Она остаётся светлой: класс переключает токены оформления (styles.css, html.adm) до первого рендера.
  document.documentElement.classList.add('adm')
  import('./admin/AdminApp').then(({ default: AdminApp }) => root.render(<AdminApp />))
} else {
  init()
  root.render(<App />)
}
