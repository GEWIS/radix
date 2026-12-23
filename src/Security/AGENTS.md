# Security & authorization

The firewalls are in `config/packages/security.yaml`. `^/api` is stateless; the interactive firewall signs members in through Symfony 8.2's native `oidc_login` authenticator against Authentik. There is no local password, second factor, remember-me handler or managed session table; Authentik owns credentials and MFA.

## Two kinds of user

Any new authorization logic MUST reason about which one it has. Never assume `$this->getUser()` is a member.

- `App\Entity\User\User`: website members, keyed by `lidnr` (membership number); roles derived from member type, explicit `UserRole` rows, and self-assigned role.
- `App\Entity\User\ApiPrincipal`: principals and tokens for machine access.

## The register has no accounts of its own

It is reached with a member's own `User`. Who may read or change it is decided by roles granted for as long as somebody is board member, derived in `User::getRoles()` from board installations rather than written against an account:

- `UserRoles::RegisterAdmin` (`ROLE_REGISTER_ADMIN`) follows a serving secretary.
- `UserRoles::RegisterReadOnly` (`ROLE_REGISTER_READ_ONLY`) a secretary who has been relieved but whose year is not yet discharged.
- `UserRoles::RegisterMemberReadOnly` the current board.

Authentik enforces MFA for board members and administrators. The app does not store or enrol a second factor. `App\Security\User\MfaRequirement` names the protected roles (administration, board and the three register roles). `App\EventListener\User\MfaRoleFilterListener` withholds them from an OIDC token whose `amr` claim or authentication proofs do not include `mfa`, both at login and on each request; the member keeps their ordinary roles and is told to enable MFA in their GEWIS account before signing in again. The same requirement is applied to sudo step-up. `MFA_ENFORCEMENT` defaults to true and development sets it false so seeded accounts can sign in without a configured Authentik device; set it to true in `.env.local` to exercise the gate locally.

`App\Security\User\UserChecker` blocks login for deleted, hidden or expired members and members without an email. Authorization beyond roles lives in voters under `src/Security/`.

Interactive sessions are persistent PHP sessions in Valkey. The `GWS_SESSION` cookie and the Valkey entry have the
same 30-day lifetime (`app.session_lifetime`) and the cookie survives browser restarts; activity refreshes the storage
expiry, while `App\EventListener\User\SessionLifetimeListener` enforces the absolute 30-day limit from the first
sign-in so SUDO re-authentication cannot extend it. The cookie is HttpOnly, SameSite=strict and Secure=auto; there is
no separate remember-me cookie. The development Authentik provider session lasts 7 days and remembers MFA validation
for 16 hours; it is independent of the 30-day application session. Back-channel logout is intentionally not enabled:
the application session outlives the provider session, and Authentik accounts are driven by SCIM from the register,
so revocation is local and `user_checker_on_refresh` refuses a hidden, deleted or expired member on the next request.
Symfony carries authentication proofs across a same-user re-authentication; the MFA listeners therefore accept a
carried MFA proof during the 16-hour validation window, after which Authentik requires MFA again. Provider access and
refresh tokens are not refreshed because the application does not call provider APIs after login.

## Sudo

A time-bounded grant. `App\Security\User\SudoVoter` gates the `SUDO` attribute; `App\Security\User\SudoMode` keeps it in Valkey, scoped to the firewall, account and session it was given on. One sliding TTL (3600 s, `app.sudo_ttl`), extended by every guarded write; a GET does not extend it.

`SudoVoter` asks the vote for a re-authentication on denial, and `App\Security\User\SudoReAuthenticationEntryPoint` is wired as `re_authentication_entry_point` on the interactive firewall. It stores the return address and any refused write in the session, then sends the member to `user_sudo_reauth`. That controller forces the OIDC provider to authenticate again with `prompt=login` through `App\Security\User\OidcReAuthenticationStarter`. `App\EventListener\User\SudoGrantOnLoginListener` grants the mode only when the returned ID token carries a fresh `auth_time`; for protected roles it also requires the `mfa` authentication method in `amr`. A refusal therefore has to carry an `AccessDecision`; `denyAccessUnlessGranted()` and `#[IsGranted]` already do, and the three custom refusals build one explicitly.

- Whole areas are behind the grant, not lists of actions. `App\EventListener\User\SudoEnforcementListener` requires it on every address `App\Security\User\SudoArea` names (`/{_locale}/{admin, user/settings}`), so a new controller in either needs no `#[IsGranted(SudoVoter::ATTRIBUTE)]`.
- Deliberately **outside** the area: signing in and sudo step-up (under `/user` but outside the guarded areas, so someone without a grant can still get one); the live components an admin page is built from (under `/{_locale}/_components`, which carry the attribute themselves); and `/user/cosmetics`, which every page `fetch`es.
- Two places keep the attribute because the rule is about the object, not the URL: the review screens in `AbstractRevisionReviewController` and the administrative actions on `ProspectiveMemberController`.
- `App\Security\User\SudoController::complete` consumes the pending re-authentication, replays the stashed write when there is one, or returns to the stashed page. A failed or stale step-up leaves no grant and warns the member.
- **An XHR endpoint inside a guarded area returns a `401` and a step-up URL for a lapsed grant, not a redirect**, because `fetch` follows a redirect and would report the provider page as a result. Check this before putting a new `fetch` target inside one of these areas.

## Security logging

`App\Service\User\SecurityEventLogger` is the only way to record that something happened to an account (sign-in, sign-out, sudo grant or refusal, an administrator acting as somebody else).

- Call `record()` with a case of `App\Entity\User\Enums\SecurityEventType`. The address, browser, signed-in user and request are gathered there, so two places reporting the same event cannot describe it differently. Never use the plain logger for these, and pass a case, not a sentence: the administration filters on the cases and a data export names them.
- It writes twice. The `security` monolog channel is never buffered, so its copy survives a request that later failed and rolled back. `App\Entity\User\SecurityLog` is the queryable copy, read by `/admin/users/security-log` and the member data export.
- Rows are personal data: keep the columns to what recognises an event, flat and scalar. Never a token, a cookie or a session identifier. `app:user:prune-security-log` enforces retention.
- Every record carries the context the processors in `config/packages/monolog.yaml` add (`App\Monolog\Processor\RequestIdProcessor` among them).
