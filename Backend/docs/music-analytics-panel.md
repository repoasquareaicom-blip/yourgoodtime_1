# Music Analytics panel

## Release

1. Include the files below with the current Horoscope and Raaga application. Some files are untracked in this workspace. A tracked-only diff will miss them.
2. Publish the Laravel backend first. Refresh the route cache if enabled and reload persistent PHP workers. The new admin-only GET endpoint is /api/admin/music/recommendation-analytics. No SQL, migrations, additional dependency installation or horoscope cache clearing is required for this change.
3. From Frontend, run `npm run build` with the project's installed dependencies. Publish dist together with its generated assets.
4. Sign in as an administrator. Check the dashboard and Website Analytics for the same seven-day Music range. Compare the shared totals against the default /api/admin/website-traffic?period=last7 response. The frontend opts out of the legacy embedded totals with include_music=0 to avoid scanning the audit history twice.
5. Verify View All, empty results, custom dates and the partial snapshot note. To roll back, restore the previous frontend and backend releases.

## Reading the figures

The panel uses successful public retrievals and excludes admin actors, lab rows and retests. It counts each distinct number once per retrieval for frequency and cumulative totals. Unique coverage counts distinct Melakarta numbers from 1 through 72 across the whole period. Unique horoscopes count saved calculation IDs.

The range includes both selected IST calendar dates. All time starts at the first qualifying retrieval. The trend displays up to 31 days at a time with earlier and later navigation. Life concerns contribute to the total only, even when they reference cached charts. Current-period entries without a recorded origin are left unclassified. Video totals include only saved counts. Names and Tamil question labels come from the master tables. No current recommendation rules or video mappings are used to fill historical gaps.

## Changed files

Backend

- app/Http/Controllers/AdminWebsiteTrafficController.php
- app/Http/Controllers/MusicAnalyticsController.php
- app/Services/RagaRetrievalReport.php
- routes/api.php
- tests/Feature/PersonalizedMusicTest.php
- docs/music-analytics-panel.md

Frontend

- src/components/common/AdminStatisticsDashboard.jsx
- src/components/common/AdminStatisticsDashboard.css
- src/components/common/MusicRetrievalTotals.jsx
- src/components/common/MusicAnalytics.css
- src/pages/AdminWebsiteAnalyticsPage.jsx
- src/services/adminService.js
- src/utils/musicAnalytics.js
- src/utils/musicAnalytics.test.js
- tests/music_analytics.py

## Verification

From Backend, with the project's SQLite in-memory test configuration

```powershell
php artisan test --filter="PersonalizedMusicTest|Raga.*Test|WebsiteTrafficTest|AdminStatisticsTest|MusicAnalyticsTest"
```

From Frontend, with Python Playwright and Chromium installed for the offline tests

```powershell
node --experimental-vm-modules --test src/utils/*.test.js
npm run build
python tests/music_analytics.py
python tests/personalized_music.py dist
```

