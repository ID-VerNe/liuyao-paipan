import ErrorBoundary from './components/ErrorBoundary'
import HomePage from './components/organisms/HomePage'

function App() {
  return (
    <ErrorBoundary>
      <HomePage />
    </ErrorBoundary>
  )
}

export default App