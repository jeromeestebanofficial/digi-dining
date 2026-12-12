# DigiDining frontend

The SvelteKit frontend provides the restaurant workspace, customer ordering, and platform administration. The same frontend is packaged for Android with Capacitor.

See the [repository guide](../../README.md) for setup, runtime configuration, scripts, and deployment. Run the frontend scripts from the repository root with `pnpm --filter frontend run <script>`.

Routes and layouts are in `src/routes`. Shared components, API clients, and application state are in `src/lib`. Offline storage and synchronization are under `src/lib/offline`. Browser tests are in `e2e`, and the Capacitor Android project is in `android`.
