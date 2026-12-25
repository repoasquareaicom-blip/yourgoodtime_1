# Horoscope and Raaga retrieval reporting

## Release checklist

1. Package the existing personalized music feature and the files below together. Several feature files in the working tree are untracked. A patch made only from tracked files will omit them.
2. Confirm the destination already has the music calculation and recommendation history tables with access_source, the rule tables, the published video mappings with source_references, and the existing website traffic setup. No new SQL, migration, cache flush, or history backfill is needed for this change.
3. Release the Laravel files first. Refresh the Composer autoloader if using an authoritative class map. Rebuild the route cache if enabled and reload persistent PHP workers. Keep the existing application key and shared cache so active chart contexts remain usable.
4. Build with `npm run build` in Frontend and publish the generated dist directory as one release.
5. With an admin account, check both traffic reports for the same IST range. Inspect a saved horoscope and validate its recommendation from Recommendation History. These checks require no astrology calls. Monitor application logs for audit write or snapshot query failures.
6. To roll back, restore the previous frontend and backend releases. Leave existing audit rows intact.

## Counting and validation

A successful result with a matching rule counts once per recommendation request, even when there are no published videos. The audit primary key is the recommendation history ID. The parent ID links to the calculation. Current period and Life Concern use DASHA_BHUKTI and QUESTION. Admin calculation and recalculation rows hold a nested current-period snapshot. A partial timeline can still contain a successful recommendation.

Public totals use PUBLIC_MUSIC and exclude admin actors. Each retrieval contributes distinct raga numbers and distinct video IDs. Category totals count each ID once per category and may overlap. A question or timeline selection using an existing horoscope is a cache hit. Standalone manual lab lookups have no horoscope. Retests, history views, validation and timeline loading do not increment horoscope totals.

The original result is retained in result_json. The retrieval field records the listed IDs, ordered ragas, category totals and origin. The expected field freezes a separate database lookup at retrieval time. The admin validation endpoint compares that baseline and the current master separately with the saved result. For a cached chart, the reference is the master at retrieval time, which may differ from the rule when the chart was first calculated. The mapping reference entries contain raga number, category, YouTube ID and source_references.

Older successful snapshots with saved ragas contribute to retrieval and raga totals. Missing video data is reported as unavailable and excluded from video sums. No previous mapping is inferred from today's master. Unknown historical cache status is shown separately. Audit persistence retains the existing best-effort behavior if the database write fails.

## Changed files

Under Backend

- app/Http/Controllers/AdminRagaRecommendationController.php
- app/Http/Controllers/AdminWebsiteTrafficController.php
- app/Http/Controllers/PersonalizedMusicController.php
- app/Services/PublicRagaVideos.php
- app/Services/RagaHistoryAnalyticsService.php
- app/Services/RagaHistoryQueryService.php
- app/Services/RagaLabHistoryService.php
- app/Services/RagaRecommendationAuditService.php
- app/Services/RagaRetrievalReport.php
- app/Services/RagaValidation.php
- routes/api.php
- tests/Feature/PersonalizedMusicTest.php
- docs/raga-retrievals.md

Under Frontend

- src/components/admin/RagaHistoryAuditPanel.jsx
- src/components/common/AdminStatisticsDashboard.jsx
- src/components/common/MusicRetrievalTotals.jsx
- src/pages/AdminRagaRecommendationPage.jsx
- src/pages/AdminWebsiteAnalyticsPage.jsx
- src/services/ragaRecommendationService.js
- tests/personalized_music.py

## Local verification

Use the project's PHPUnit SQLite in-memory configuration and mocked HTTP providers in Backend.

```powershell
php artisan test --filter="PersonalizedMusicTest|Raga.*Test|WebsiteTrafficTest|AdminStatisticsTest"
```

In Frontend, the browser test uses Python Playwright with Chromium and intercepts network requests.

```powershell
node --experimental-vm-modules --test src/utils/*.test.js
npm run build
python tests/personalized_music.py dist
```

