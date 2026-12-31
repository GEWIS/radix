# Frontend assets

- Stimulus controllers live in `assets/controllers/<domain>/` as `*_controller.ts`. **Write new controllers in TypeScript, never plain JS.** The single exception is `assets/controllers/csrf_protection_controller.js`, which is recipe-managed by Symfony Flex; leave it as JS so recipe updates apply cleanly.
- **SWC strips types but does not type-check.** `make typecheck` runs `tsc` over `assets/` (strict, `tsconfig.json`), in the `app` container and in CI. Fix what it reports rather than silencing it with `any` or `@ts-ignore`. It checks types only, so still verify changed behaviour in a browser (a real one against the seeded stack, or the browser suite; see `tests/AGENTS.md`).
- The vendored packages carry no declarations. `make typecheck` runs `typescript:types:install` to download the declarations of every package in `importmap.php`, at the pinned versions, into the project-root `node_modules/`; `assets/types/` holds declarations for what that cannot supply. See `assets/types/README.md`.
- No npm. Third-party JS is vendored under `assets/vendor/`.
- Dev watches `assets/` and rebuilds Sass and the asset map; no manual build step.
