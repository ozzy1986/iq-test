import '@fontsource-variable/onest/index.css'
import { createRoot } from 'react-dom/client'
import App from './App'
import { init } from './analytics'
import './styles.css'

init()
createRoot(document.getElementById('root')!).render(<App />)
