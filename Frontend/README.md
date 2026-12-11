# React + Vite

This template provides a minimal setup to get React working in Vite with HMR and some Oxlint rules.

Currently, two official plugins are available:

- [@vitejs/plugin-react](https://github.com/vitejs/vite-plugin-react/blob/main/packages/plugin-react) uses [Oxc](https://oxc.rs)
- [@vitejs/plugin-react-swc](https://github.com/vitejs/vite-plugin-react/blob/main/packages/plugin-react-swc) uses [SWC](https://swc.rs/)

## React Compiler

The React Compiler is not enabled on this template because of its impact on dev & build performances. To add it, see [this documentation](https://react.dev/learn/react-compiler/installation).

## Expanding the Oxlint configuration

If you are developing a production application, we recommend using TypeScript with type-aware lint rules enabled. Check out the [TS template](https://github.com/vitejs/vite/tree/main/packages/create-vite/template-react-ts) for information on how to integrate TypeScript and Oxlint's TypeScript related rules in your project.

## Google Analytics 4

The production Vite build reads `VITE_GA_MEASUREMENT_ID` from `.env.production`. Tracking requires affirmative analytics consent on `https://yourgoodtime.in` or `https://www.yourgoodtime.in`. The home footer and Privacy Policy link to the inline Analytics preferences in Settings. The app uses this opt-in policy for all visitors because it has no reliable regional consent signal.

Before deploying, open the GA4 web stream for `G-M13J966HFH` and turn off Enhanced Measurement. React Router supplies page views, and automatic events can include form, download, or outbound-link data. Disable automatic user-provided data collection in the Google tag settings if it was enabled. [Google's page-view configuration](https://developers.google.com/analytics/devguides/collection/ga4/views) and [Enhanced Measurement settings](https://support.google.com/analytics/answer/9216061).

For server-side purchases, set `GA_MEASUREMENT_ID=G-M13J966HFH` and `GA_API_SECRET` in the Laravel production environment. Create the secret under **Admin → Data streams → Web stream → Measurement Protocol API secrets**. Apply the analytics migration, rebuild Laravel's config cache, and run the existing Laravel scheduler each minute. It runs `analytics:send-purchases` and retries temporary delivery failures within the Measurement Protocol backdating window. [Measurement Protocol reference](https://developers.google.com/analytics/devguides/collection/protocol/ga4/reference).

The sender reads captured gateway transactions and verified QR or manual payments linked to a consenting browser through the customer checkout. Admin-entered payments without that link are omitted. Withdrawals stop queued purchase delivery once the API records them.
