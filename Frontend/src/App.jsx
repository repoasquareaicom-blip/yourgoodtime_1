import { Navigate, Route, Routes, useLocation } from 'react-router-dom'
import HomePage from './pages/HomePage'
import SettingsPage from './pages/SettingsPage'
import VideoLibraryPage from './pages/VideoLibraryPage'
import MusicPage from './pages/MusicPage'
import LoginPage from './pages/LoginPage'
import AccountPage from './pages/AccountPage'
import AccountLoadingPage from './pages/AccountLoadingPage'
import AdminPage from './pages/AdminPage'
import AdminEmailPage from './pages/AdminEmailPage'
import AdminPromotionsPage from './pages/AdminPromotionsPage'
import AdminUserAccountPage from './pages/AdminUserAccountPage'
import AdminPaymentTransactionsPage from './pages/AdminPaymentTransactionsPage'
import AdminWebsiteAnalyticsPage from './pages/AdminWebsiteAnalyticsPage'
import AdminMusicPage from './pages/AdminMusicPage'
import AdminRagaRecommendationPage from './pages/AdminRagaRecommendationPage'
import AdminGalleryVideoPreviewPage from './pages/AdminGalleryVideoPreviewPage'
import AdminLoginPage from './pages/AdminLoginPage'
import DailyPage from './pages/DailyPage'
import AshtakavargaTestPage from './pages/AshtakavargaTestPage'
import PastPredictionPage from './pages/PastPredictionPage'
import LegalDocumentPage from './pages/LegalDocumentPage'
import ProtectedRoute from './components/common/ProtectedRoute'
import AdminProtectedRoute from './components/common/AdminProtectedRoute'
import ChatbotWidget from './components/common/ChatbotWidget'
import Analytics from './components/common/Analytics'
import WebsiteTraffic from './components/common/WebsiteTraffic'
import './App.css'

function App() {
  const location = useLocation()
  const backgroundLocation = location.state?.backgroundLocation
  const activeLocation = backgroundLocation || location
  const homeRedirect = { pathname: '/home', search: activeLocation.search, hash: activeLocation.hash }
  const chatbotHiddenPaths = ['/splash', '/language', '/intro', '/login', '/admin-login', '/admin', '/ashtakavarga-test']
  const shouldShowChatbot = !backgroundLocation && !chatbotHiddenPaths.some((path) => (
    location.pathname === path || location.pathname.startsWith(`${path}/`)
  ))

  return (
    <div className="app-shell">
      <Analytics />
      <WebsiteTraffic />
      <Routes location={activeLocation}>
        <Route path="/" element={<Navigate to={homeRedirect} replace />} />
        <Route path="/splash" element={<Navigate to={homeRedirect} replace />} />
        <Route path="/language" element={<Navigate to={homeRedirect} replace />} />
        <Route path="/intro" element={<Navigate to={homeRedirect} replace />} />
        <Route path="/home" element={<HomePage />} />
        <Route path="/login" element={<LoginPage />} />
        <Route path="/admin-login" element={<AdminLoginPage />} />
        <Route path="/account-loading" element={<ProtectedRoute><AccountLoadingPage /></ProtectedRoute>} />
        <Route path="/account" element={<ProtectedRoute><AccountPage /></ProtectedRoute>} />
        <Route path="/dashboard" element={<ProtectedRoute><AccountPage /></ProtectedRoute>} />
        <Route path="/profile" element={<ProtectedRoute><AccountPage initialSection="profile" /></ProtectedRoute>} />
        <Route path="/my-predictions" element={<ProtectedRoute><AccountPage initialSection="predictions" /></ProtectedRoute>} />
        <Route path="/future" element={<ProtectedRoute><AccountLoadingPage /></ProtectedRoute>} />
        <Route path="/remedy" element={<ProtectedRoute><AccountPage initialSection="remedies" /></ProtectedRoute>} />
        <Route path="/appointment" element={<ProtectedRoute><AccountPage initialSection="appointments" /></ProtectedRoute>} />
        <Route path="/admin" element={<AdminProtectedRoute><AdminPage /></AdminProtectedRoute>} />
        <Route path="/admin/email" element={<AdminProtectedRoute><AdminEmailPage /></AdminProtectedRoute>} />
        <Route path="/admin/promotions" element={<AdminProtectedRoute><AdminPromotionsPage /></AdminProtectedRoute>} />
        <Route path="/admin/payment-transactions" element={<AdminProtectedRoute><AdminPaymentTransactionsPage /></AdminProtectedRoute>} />
        <Route path="/admin/website-analytics" element={<AdminProtectedRoute><AdminWebsiteAnalyticsPage /></AdminProtectedRoute>} />
        <Route path="/admin/music" element={<AdminProtectedRoute><AdminMusicPage /></AdminProtectedRoute>} />
        <Route path="/admin/raga-recommendations" element={<AdminProtectedRoute><AdminRagaRecommendationPage /></AdminProtectedRoute>} />
        <Route path="/admin/users/:userId/account" element={<AdminProtectedRoute><AdminUserAccountPage /></AdminProtectedRoute>} />
        <Route path="/admin/gallery-videos/:id/preview" element={<AdminProtectedRoute><AdminGalleryVideoPreviewPage /></AdminProtectedRoute>} />
        <Route path="/daily" element={<DailyPage />} />
        <Route path="/videos/:videoId/:slug" element={<VideoLibraryPage />} />
        <Route path="/videos/:videoId" element={<VideoLibraryPage />} />
        <Route path="/videos" element={<VideoLibraryPage />} />
        <Route path="/music" element={<MusicPage />} />
        <Route path="/past-prediction" element={<PastPredictionPage />} />
        <Route path="/ashtakavarga-test" element={<AshtakavargaTestPage />} />
        <Route path="/settings" element={<SettingsPage />} />
        <Route path="/terms-and-conditions" element={<LegalDocumentPage type="terms" />} />
        <Route path="/privacy-policy" element={<LegalDocumentPage type="privacy" />} />
        <Route path="/refund-policy" element={<LegalDocumentPage type="refund" />} />
        <Route path="/disclaimer" element={<LegalDocumentPage type="disclaimer" />} />
        <Route path="*" element={<Navigate to={homeRedirect} replace />} />
      </Routes>

      {backgroundLocation ? (
        <Routes>
          <Route path="/login" element={<LoginPage />} />
          <Route path="/past-prediction" element={<PastPredictionPage />} />
        </Routes>
      ) : null}

      {shouldShowChatbot ? <ChatbotWidget /> : null}
    </div>
  )
}

export default App
