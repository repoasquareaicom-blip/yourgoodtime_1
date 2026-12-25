import { useEffect } from 'react'
import { useLocation } from 'react-router-dom'
import config from '../../config/config'
import { createWebsitePageTracker } from '../../utils/websiteTraffic'

const trackPage = createWebsitePageTracker((...args) => fetch(...args), config.apiUrl)

export default function WebsiteTraffic({ customer = false }) {
  const { pathname } = useLocation()

  useEffect(() => {
    void trackPage(pathname, customer)
  }, [pathname, customer])

  return null
}
