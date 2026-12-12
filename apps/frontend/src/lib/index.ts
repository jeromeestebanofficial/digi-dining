// $lib — SvelteKit auto-alias for src/lib
// Import anything from here using the $lib/* path alias.
// Sub-module barrel exports:
//   $lib/components/ui  — primitive UI components
//   $lib/components/layout — Sidebar, Navbar, PageWrapper
//   $lib/components/shared — DataTable, SearchBar, Pagination, etc.
//   $lib/stores           — Svelte stores (auth, cart, ui, etc.)
//   $lib/services         — API service layer
//   $lib/types            — TypeScript types and interfaces
//   $lib/utils            — Formatting, validation, constants, helpers
//   $lib/hooks            — Svelte actions (use:clickOutside, etc.)
//   $lib/config           — App config, route config, RBAC config

// Direct component re-exports kept for backward compatibility:
export { default as Header } from './components/layout/Header.svelte';
export { default as Footer } from './components/layout/Footer.svelte';
export { default as Hero } from './components/shared/Hero.svelte';
export { default as Features } from './components/shared/Features.svelte';
