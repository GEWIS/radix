# Type declarations for the type check

`make typecheck` reads these; nothing here is served or compiled.

- The declarations of the packages in `importmap.php` are installed by `typescript:types:install`, which `make
  typecheck` and the CI job run before `tsc`. They are written to the project-root `node_modules/` directory and are
  not in version control. The command also writes `tsconfig.importmap.json` at the project root, which `tsconfig.json`
  extends for the `paths` of the installed packages. Both files are kept up to date with `importmap.php`; the
  installer is only re-run when `importmap.php` changes.
- The files here cover modules the installer cannot supply: `bootstrap.d.ts` for the Bootstrap bundle loaded as a
  classic script, and `ckeditor5.d.ts` for the locally built CKEditor modules. Extend them when `assets/` starts using
  more of those modules. When a controller imports a package that `typescript:types:install` reports as not found,
  declare only what `assets/` uses of it here.
- `@symfony/ux-live-component` is a local importmap entry; `symfony-ux-live-component.d.ts` maps it to the
  declarations Composer installs in `vendor/symfony/`.
