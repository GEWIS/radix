# Type declarations for the type check

`make typecheck` reads these; nothing here is served or compiled. The packages in `assets/vendor/` are the minified
builds jsDelivr serves, which carry no declarations, so the declarations come from here instead.

- `vendor/@hotwired/stimulus/` is `dist/types/` from the npm package at the version pinned in `importmap.php`. It is not
  in version control: `fetch.sh` downloads it, and downloads it again when the importmap version changes.
  `make typecheck` and the CI job both run that script first.
- The other files declare only what `assets/` uses of a package that ships no declarations in a usable form. Extend
  them when a controller starts using more of the package.
- `@symfony/ux-live-component` is resolved from `vendor/symfony/`, which Composer keeps at the installed version.
