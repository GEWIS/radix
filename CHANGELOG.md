# Changelog

radix is the merger of two applications, and this file is the merger of their release histories. Its own releases come
first; below them, the releases of GEWISWEB and of GEWISDB are kept apart, each under its own heading, because they
were made by separate applications on separate schedules and reading them as one timeline would be a fiction.

## radix

The releases of the merged application. Tags and links point at this repository.

### Unreleased

### [v5.12.1](https://github.com/GEWIS/radix/tree/v5.12.1) (2027-01-01)

#### Fixed
* Fixed an issue where fireworks changed shape when the viewport changed size, for example when a mobile browser toolbar appeared or disappeared.
* Fixed an issue where the GEWIS logo firework appeared horizontally compressed in Firefox. <!-- highlight -->
* Fixed an issue where the fireworks were only shown to signed-in visitors.
* Fixed an issue where the release notes were not appearing in production. <!-- highlight -->
* Fixed an issue where the warning that TU/e data is no longer checked automatically disappeared from prospective member approval after 2026.
* Fixed an issue where the snow on mobile floated above the browser toolbar.

### [v5.12.0](https://github.com/GEWIS/radix/tree/v5.12.0) (2026-12-31)

#### Added
* Added versioned API contracts with per-version OpenAPI documents and a generated TypeScript client.
* Added a What's new page, and a one-time overview that shows the highlighted changes of the releases a member has not seen. <!-- highlight -->

#### Fixed
* Fixed an issue where the snow on mobile was drawn behind the browser toolbar. <!-- highlight -->
* Fixed an issue where members were signed out after receiving a new role. <!-- highlight -->
* Fixed an issue where members were signed out after enabling MFA. <!-- highlight -->
* Fixed the API changes for the v5.10.0 contract being published without a matching contract version.

#### Internal
* Replaced the custom TypeScript declaration download with `typescript:types:install` from `sensiolabs/typescript-bundle`.
* Updated FrankenPHP to v1.14.3.
* Improved the browser test suite to switch between shared accounts correctly.
* Updated dependencies.

### [v5.11.2](https://github.com/GEWIS/radix/tree/v5.11.2) (2026-12-25)

#### Fixed
* Fixed an issue where the 2FA code field was not recognised as such by password managers for autofill.

### [v5.11.1](https://github.com/GEWIS/radix/tree/v5.11.1) (2026-12-25)

#### Changed
* Improved the snow effect, which now accumulates with more variation across desktop and mobile, wraps over panel corners, and includes periodic snowstorms.
* Improved the fireworks, which now use a canvas and offer more burst shapes, including the GEWIS logo.

#### Fixed
* Fixed an issue where settled snow detached from panels when the page was overscrolled.
* Fixed an issue where the snow edge appeared too dark in the light winter theme.

### [v5.11.0](https://github.com/GEWIS/radix/tree/v5.11.0) (2026-12-24)

#### Added
* Added winter themes for December 24 to 31, which replace the day and night themes with winter colours.
* Added the student number to the member projection and a stored query to list expiring studying members for renewal verification.

#### Changed
* Changed the admin activity overview to always be scoped to the member and the bodies they are installed in.
* Moved saved queries out of the register, which requires a manual data migration when deploying.
* Improved the snow effect, which now settles on panels and at the bottom of the viewport, pauses when the page is hidden or unfocused, and can be brushed away with the pointer.
* Improved the festive effects to respect the reduced motion setting.
* Improved the pagination of saved-query results and the untranslated-decision queue, which now updates without reloading the page.

#### Removed
* Removed the Mailman integration.

#### Fixed
* Fixed an issue where the empty state icon was not square.

#### Internal
* Updated dependencies.

### [v5.10.0](https://github.com/GEWIS/radix/tree/v5.10.0) (2026-12-18)

#### Added
* Added discussions to meeting documents, with tags, a deadline and Agree/Disagree reactions.
* Added videos and images to company and vacancy descriptions.
* Added a badge to albums with recently updated sub-albums.
* Added a Merchandise link to the navbar.

#### Changed
* Changed the public archive sync from SFTP to Nextcloud WebDAV, as the old file server is being decommissioned.
* Moved the API principals out of the register, which requires a manual data migration when deploying.
* Improved the admin overviews with a common page header, and pagination and search on the remaining tables.
* Improved the sudo window, which now expires an hour after the last admin action instead of outright after two hours.

#### Removed
* Removed company accounts, which allowed companies to manage their own profile and vacancies.
* Removed the IP filter from the register, as multi-factor authentication makes it unnecessary.

#### Fixed
* Fixed an issue where the privacy policy was not correctly referenced in the privacy widget.
* Fixed an issue where the privacy widget could show multiple states at the same time.
* Fixed inconsistencies in the admin section's sidebar menu, breadcrumbs and wording.
* Fixed the admin member search to ignore accents.
* Fixed an issue where a vacancy edit would not return to its company's vacancy overview.
* Fixed an issue where the last edited timestamp of a custom page did not update when it was saved.
* Fixed an issue where birthdays after February 29 were shown a day late in a leap year.
* Fixed an issue where a Pwned Passwords API failure showed an error page instead of a form error.
* Fixed an issue where the album scroll position was lost when closing the photo viewer.
* Fixed an issue where the decision export did not work.
* Fixed an issue where member deletion, mailing list deletion, address removal and membership extension used the old confirmation form instead of the confirmation modal.

#### Internal
* Updated dependencies (Symfony 8.2, FrankenPHP 1.14, Matomo 6).

### [v5.9.1](https://github.com/GEWIS/radix/tree/v5.9.1) (2026-11-21)

#### Changed
* Improved the dev stack by removing Matomo, MariaDB, and PhpMyAdmin.

#### Removed
* Removed the script for data migration from MariaDB to PostgreSQL.
* Removed support for MariaDB.

#### Fixed
* Fixed an issue where future meetings would include meetings from yesterday.

#### Internal
* Updated dependencies (addresses PHP vulnerabilities from 2026-11-19).

### [v5.9.0](https://github.com/GEWIS/radix/tree/v5.9.0) (2026-11-21)

#### Added
* Added label management for committees.
* Added a script for data migration from MariaDB to PostgreSQL.

#### Fixed
* Fixed an issue where the navbar would cover two rows due to small screens.
* Fixed an issue where modals would not scroll.
* Fixed deprecation warnings.

#### Internal
* Updated dependencies.

### [v5.8.1](https://github.com/GEWIS/radix/tree/v5.8.1) (2026-11-14)

#### Fixed
* Fixed an issue where Mercure requests were unauthorised due to mismatching issuer and audiences.

### [v5.8.0](https://github.com/GEWIS/radix/tree/v5.8.0) (2026-11-14)

#### Added
* Added the option to e-mail expected admittees and the waiting list of first-come-first-serve lists.
* Added the Kaneo integration for photographers and GEFLITST.
* Added a sign-up badge to activities for which the member has already registered.

#### Changed
* Changed the master's programme from IST to Cybersecurity.
* Changed the Mercure protocol from v0.x to v1.1, with a temporary compatibility layer during the transition.
* Changed the navigation by moving wellbeing up one level.
* Changed sanitisation to keep `<details>` and `<summary>` HTML elements.
* Improved the development experience with devcontainers, an AI policy, a pull request template, `AGENTS.md`, and a split of the `Report` domain.
* Improved member search in the database to ignore accents.
* Restored form field autofocus for member and decision search.

#### Removed
* Removed the Planka integration for photographers and GEFLITST.

#### Fixed
* Fixed the hyperlink behaviour of photo albums by disabling Turbo on them.
* Fixed executing a query without saving it by disabling Turbo on it.
* Fixed bulk renewal by disabling Turbo on it.
* Fixed deselecting sign-ups after selecting all.

### [v5.7.0](https://github.com/GEWIS/radix/tree/v5.7.0) (2026-10-21)

#### Added
* Added a focus view for viewing meeting documents.
* Added functionality to clear all notifications at once, while marking them as read remains possible.

#### Changed
* Changed the default value for new activity sign-up lists so that only GEWIS members can subscribe.

#### Fixed
* Fixed an issue where a body could not be loaded when there were revisions, but no live revisions.
* Fixed deprecation warnings in Twig templates that produced gigabytes of log files.
* Fixed the reference to the corporate identity, which can now be found on the wiki.
* Fixed the redirect after entering a decision.
* Fixed viewing company pages with many vacancies.

### [v5.6.0](https://github.com/GEWIS/radix/tree/v5.6.0) (2026-09-23)

#### Added
* Added read access to the member pages of the register for every board member.
* Added a re-run of a form submission that a lapsed sudo grant refused.
* Added a share card to an activity, drawn when a revision is approved.
* Added meta tags to every public page.
* Added a link from an album to the activity its photos were taken at.
* Added a suggestion of the next meeting number to the form that records a meeting.
* Added management of the labels of an activity, on the same base as the labels of a vacancy.
* Added a colour vision palette for the marks of a revision review to the general settings.
* Added a warning before a page is left while a form on it has unsaved changes.

#### Changed
* Improved the sudo grant, which now extends on continued use instead of expiring a fixed half hour after the password was entered.
* Improved the display of the date options of the activity calendar and rejected a range of days on an option that is not for multiple days.
* Changed the navigation to Turbo Drive, so that every page is fetched and swapped in rather than loaded.
* Changed the closing day of a vacancy to the day from which it is no longer shown.
* Changed the renewal and payment links that the register mails to the split token the password reset already uses.
* Changed the opcache parameters to the values Symfony now recommends.

#### Fixed
* Fixed an issue where the sub-albums of an album were listed newest first instead of oldest first.
* Fixed an issue where the public archive showed the metadata files that Explorer and Finder create on the share it mirrors.
* Fixed an issue where Turbo's prefetch of a link on hover was recorded as the address to return to after a sign-in.
* Fixed an issue where the language a visitor had chosen was forgotten on the next visit to `/` or `/join`.
* Fixed an issue where a member's birth date was hidden from the members who may see it.
* Fixed an issue where the filter on the organising body of an activity showed every body that ever organised a published activity.
* Fixed an issue where the inline edits of the meeting administration and of the reference library were rejected by the client.
* Fixed an issue where the reminder that a sign-up list is closing showed only the name of the list.

### [v5.5.1](https://github.com/GEWIS/radix/tree/v5.5.1) (2026-09-11)

#### Changed
* Changed the migrations of both databases into a single base each. Both production databases have to be rolled up before this release migrates them.
* Changed the calls that Doctrine, Twig and Symfony deprecate, none of which behaves differently.

#### Fixed
* Fixed an issue where a placeholder in the message to the sign-ups of an activity was sent as written, because the composer escapes the underscore in its name.
* Fixed an issue where the decision export and the query export contained HTML entities, as a macro does not inherit the escaping of the block it is written in.

### [v5.5.0](https://github.com/GEWIS/radix/tree/v5.5.0) (2026-09-10)

#### Added
* Added a security log, which records sign-ins, terminated sessions, password changes and second-factor changes, since the application log discards everything below `warning` unless the request failed. It omits user agents, tokens and session identifiers, and an event is deleted after 180 days.
* Added placeholders to the message an organiser sends to the sign-ups of an activity, which was one text for everybody. `{{PLACEHOLDER}}` takes its value from the activity, the organising body, the sign-up list, or a question on that list, which gives each recipient their own answer.
* Added "Admitted, not present" as a group a message can be addressed to, offered once admission is settled, as a limited list whose draw is still open admits nobody.
* Added a report of the scheduled tasks that are no longer running to the dashboard, as a schedule that stops dispatching produces the same empty queues as one with nothing due. It reads the compiled schedule, so a new `#[AsCronTask]` is covered without registering it.
* Added a sudo grant that survives impersonation, resolved through `SwitchUserToken` to the administrator's own account, as an administrator does not know the password of the member they impersonate.
* Added the administrative activity overview to the activities menu, which linked to the option calendar and the form to create an activity but not to the overview of the activities a member organises.

#### Changed
* Improved the loading of the Stimulus controllers, which were all downloaded on every page and are now fetched when their `data-controller` first appears. Modulepreloads per page drop from 67 to 10.
* Improved the fonts, four of the seven preloaded ahead of the stylesheet rendering nothing. Lato and Raleway are removed, and the icon font with them, as only the logo was used and it is inlined as a mask.
* Improved the document head, which asked for three stylesheets and two blocking scripts, by compiling the styles into `app.scss`, dropping Font Awesome's v4 shims and inlining or deferring both scripts. The frontpage critical path goes from 80 requests and about 554 KB gzipped to 13 and about 121 KB.
* Improved the queries the layout makes on every page by caching the maintenance window, the announcements and the featured company package by the day and narrowing them to the instant in PHP, which a query against the instant made impossible.
* Improved the counts on the career menu and the badges on the administration sidebar, which were computed on every page and are now cached until a write or until the earliest package or vacancy date that changes them. The committee list goes from 7 queries to 2.
* Improved the administration's user list, where each row read two collections that were not loaded, at two queries per member. Both are loaded for the whole page instead, which takes it from 38 queries to 20.
* Improved the fetching of the photo of the week, which loaded the photo and its album as separate queries part-way through the frontpage render. Both are now joined.
* Improved the reading of a setting, which was a query each time, by caching the answers for the request alone, since one of them is the lock the mailing-list synchronisation takes.
* Changed the row of a failed message to show the command line rather than the class, which reported twenty-eight scheduled jobs as the same `RunCommandMessage`.

#### Fixed
* Fixed an issue where roughly two in three runs of every daily and weekly scheduled task never happened, as the scheduler worker rebuilds its triggers every ten minutes and a rebuild between the cron minute and the jittered dispatch advanced the task to its next cron date. The jitter is removed.
* Fixed an issue where a second tab dropped the sudo grant, as a session is read at the start of a request and written back at the end, so a request that read it before the grant was recorded overwrote it. The grant is written to a key of its own instead.
* Fixed an issue where a request that changed nothing rewrote the session every second to update the last-used timestamp, which `metadata_update_threshold` now prevents.
* Fixed an issue where the sudo grant outlived the session it was granted in, once it was keyed separately. `SudoMode::revokeSession()` removes it when a session is terminated.
* Fixed an issue where the altcha widget disappeared from the sign-up form, which re-renders on a change to any field. The form theme renders it in a container with the field's id instead.
* Fixed an issue where paging the pending activities on the administrative overview moved the page number but not the rows, as that table wrote its own paging. `AbstractPaginatedOverview` pages any number of tables instead, which moves its page in the address from `pendingPage` to `pages[pending]`.
* Fixed an issue where the approved activities table printed a page number above the last page, as it read the number off the raw prop rather than off the component.
* Fixed an issue where an activity could be cancelled after it had taken place, which froze the draw and the role assignment that stay open until a day after the end and left a list that was never drawn without admission or attendance.

### [v5.4.0](https://github.com/GEWIS/radix/tree/v5.4.0) (2026-09-07)

#### Added
* Added priority modifiers to a sign-up list, so an activity with fewer places than sign-ups can admit the members it is meant for before everyone else. A list can order by membership type, study phase, or cohort, or reserve seats for the members installed in the organising body. The membership types that are admitted together share a rank, so a list that sets no order behaves as it did before.
* Added roles that an activity cannot go ahead without, each with a guaranteed number of seats. The organiser assigns them after sign-up has closed, and the draw then fills only the shortfall that is left. Such a list is drawn by hand, because two of the three cutoff rules trigger before the list closes.
* Added storage of the position the draw assigned to every sign-up, admitted or not, so the waiting list keeps that order instead of being recalculated later against a pool that has changed since.
* Added a separate step for each part of a sign-up list: an overview, followed by the basics, the allocation, and the questions of each list. Submitting and approving are blocked while a part is incomplete, so a list without a name or a window can no longer reach the board.
* Added the study a member follows to the projection, which previously recorded it in the register only. Existing rows read `Unknown` until the register next writes the member, or immediately if the projection is rebuilt with `app:decision:generate`.
* Added the initials, name, e-mail address, and date of birth of a member to the profile as the board sees it, which the board may be asked by the member to look up or to pass on to a third party. Addresses remain visible to the member alone.
* Added `--force` to `app:application:delete-stale-revisions`, which also removes abandoned activities that have sign-ups on their lists. These activities were never approved, so neither they nor their sign-ups can be reached from the site, and they were skipped by every nightly run. Votes, comments, sold packages, and representative accounts are still never removed.

#### Changed
* Improved the review of a revision, which was a single long page of panels, by splitting it into the steps the author filled in, one at a time, each with a count of how much changed. Every domain that revises something now uses the same outline.
* Improved the sign-ups page of an activity, which showed a separate panel per list and nothing that compared them. It now shows one list at a time, selected from a set of cards, or everyone on the activity side by side with one row per person and one column per list. The selected list, view, and filter are kept in the address.
* Improved the stepper of every multi-step form, which only offered the steps already completed, so returning to a form meant walking through it from the start. A step is now offered as soon as every step before it is valid, and finishing the form reports which step is incomplete.
* Improved the loading of localised texts, which were lazy and cost a query per name; the review screen made twenty round trips before rendering anything. They are now loaded together with the record they belong to.
* Improved the speed of seeding, which generated around a thousand photos where fifty in each size and colour are enough for the albums to reuse.
* Changed the review of a revision to compare against the live revision rather than against the one it was created from, which after a round of changes is a draft that was never published. The revision it was created from is offered alongside, for checking whether the author did what was asked.
* Changed the development ports of the application and Matomo to be configurable, as a rootless Docker daemon cannot bind the ports below 1024 that both used. The addresses pointing at the stack are derived from `APP_URL`.
* Changed the development Mailman to run on MariaDB, which is what it uses in production and the only one of the two databases it supports.

#### Removed
* Removed the legacy storage migrators now that the migration is complete: `app:storage:migrate` and `app:page:migrate-images`, the journal that made them resumable, the `/data/{path}` route that caught old bookmarks, and the two tables containing the flat meeting documents and minutes from GEWISWEB.

#### Fixed
* Fixed an issue where the sign-up lists of an activity were emptied by leaving their step and returning, as they were edited on the revision, which is rebuilt on every request, instead of on the data object that is carried between the steps.
* Fixed an issue where the sign-up lists showed the Dutch and English fields side by side regardless of the language the activity was written in, and where a language that is switched off had its text cleared instead of kept.
* Fixed an issue where the settings required by an allocation method were validated on the server but not marked as required, and where a number question was not validated against its bounds at all.
* Fixed an issue where discarding a draft with sign-up lists failed on a foreign key, because the audit trail added an entry to the revision that the same flush was deleting.
* Fixed an issue where generating the address of a member's profile threw an error on PCRE versions older than 10.43, which read the `{,4}` in the member number requirement literally instead of as `{0,4}`.

### [v5.3.2](https://github.com/GEWIS/radix/tree/v5.3.2) (2026-09-02)

#### Fixed
* Fixed an issue where the link to the books in the welcome e-mail for new members was missing the language prefix, which every page on the website requires.

### [v5.3.1](https://github.com/GEWIS/radix/tree/v5.3.1) (2026-09-02)

#### Fixed
* Fixed an issue where the IP databases included in the image could not be read by the user the application runs as, so device recognition and the location in a security notice had no data until the twice-weekly refresh had written its own copy.

### [v5.3.0](https://github.com/GEWIS/radix/tree/v5.3.0) (2026-09-02)

#### Added
* Added recognition of the devices an account has signed in from, so coming back on one of them no longer sends a security notice. A device is known by a long-lived cookie, and where that is refused or cleared by the browser family, the operating system family and the languages the request asks for, with the network taken separately and at the level of the autonomous system. Every address in `TUE_IP_RANGES` reduces to one campus network first, because the internal side of the university's NAT reaches us on shared space that no database names and whose prefixes rotate.
* Added `app:user:update-ip-databases`, which refreshes the address databases twice a week. With `MAXMIND_ACCOUNT_ID` and `MAXMIND_LICENSE_KEY` set it fetches the GeoLite ASN and City editions, which puts "Eindhoven, The Netherlands" in a security notice rather than the country alone; without them it keeps to IPLocate's free files, which know no cities. The dashboard says how old the databases are and turns red when the runs are failing or the files are missing, and the security page credits both sources, as their licences ask.
* Added an image browser to the editor for custom pages, so an image uploaded for a page can be found again instead of being lost the moment it is taken back out of the text. An image can only be placed once the sizes the website serves have been rendered, which a worker reports over Mercure, and removing one throws away its cached variants as well. `app:page:migrate-images` files the images of the pages that already exist, and `app:page:prune-images` clears out daily what was uploaded to a page that was never finished.
* Added `meeting:` to the decision search, which takes a meeting number and optionally a point and a decision number, and puts the meeting it asks for at the top of the results.
* Added deletion of a stored query to the register, and reworked the way the stored queries are listed and picked.
* Added the English text of a free-text decision as a required field, since there was never a way to submit one and every such decision was read in English as the notice that the secretary had not done their job. Existing decisions without a translation can be filled in from the same form.
* Added keyboard navigation to tagging a photo. The arrows move through the suggestions and `Enter` takes the highlighted one, `Shift` and `Enter` goes to placing instead, where the arrows move a crosshair over the photo. A letter each for the rest of the toolbar while a photo is open, and `Escape` now backs out of the suggestions and then out of the field before it closes the viewer.
* Added a notice to an administrator reading the website while maintenance is on, which says whether the site is closed or read-only for everybody else and links to the maintenance page. It stands in place of the usual administrator notice rather than beside it.
* Added the rainbow navigation bar back for the board, in colours of its own in the dark theme so that it is not a wall of neon.
* Added a mark on the photo of the week in the album grids: a gold ring, a star in the corner and a sheen that sweeps over the thumbnail every few seconds, where the old website gave it a bigger thumbnail.

#### Changed
* Improved sudo mode by asking for it once for everything under `/{_locale}/admin` rather than per controller and per method, and by granting it for a while on signing in, as GitHub does.
* Improved the realtime notifications by keeping one connection per browser instead of one per tab. Whichever tab wins a Web Lock opens the connection and passes what arrives to the rest over a `BroadcastChannel`, so a notification is drawn once and dismissing it dismisses it everywhere. Closing that tab hands the connection to the next one without either of them arranging anything, and a tab on its way into the back/forward cache stands down.
* Improved seeding, which drops and rebuilds both schemas so that it returns a clean state rather than whatever was left of the previous one.
* Improved the image handling in CI, which tested against GD while every other environment runs libvips.
* Improved the caching of the migration check in CI, which cached one of the two things it was asked to.
* Changed the Mercure authorization to be granted per URI template instead of being written fresh on every render, so a second tab on another page no longer replaces the topics the first one is listening to. It can also be refreshed without reloading the page.

#### Fixed
* Fixed an issue where the topic a device listened on to be signed out remotely was the remember-me series itself, which is not something to publish.
* Fixed an issue where a device with more than one tab open read as a replayed remember-me cookie and was signed out of every device the account was signed in on. The token a rotation replaces is now accepted for another minute, and a rotation only writes when the row still contains the token that was read.
* Fixed an issue where the sudo grants of both firewalls were kept in one place with nothing to tell them apart.
* Fixed an issue where the other sessions of an account were left open when the way into that account changed.
* Fixed an issue where resetting a password over email left every device recognised, although that is the way in somebody takes when they think their account has been reached. Changing the password from the security page and turning a second factor on or off already forgot them.
* Fixed an issue where a device stopped being recognised the moment its session lapsed, so an account signing in again after ninety days of daily use was told about a new device.
* Fixed an issue where a session that had not been used for thirty days was kept until the ninety-day cleaning.
* Fixed an issue where the front page and the poll archive showed the poll closing furthest away and dropped the rest, although approving a poll is also scheduling it and nothing stops the board from agreeing to a second question while the first one is open. Both now show every poll that is still running, the one closing first at the front.
* Fixed an issue where the poll panel on the front page rendered nothing at all when no poll was running, which left the page without a way through to the archive. It falls back to the question that closed most recently and how it went.
* Fixed an issue where the board could not keep its own meetings. The agenda, the documents filed under a meeting and its minutes are the board's; what was decided in it stays with the register.
* Fixed an issue where the checker refused a Sports Council founded in a General Members Meeting, and where it confined a key code granted before 2020 to a term of at most a year.
* Fixed an issue where a house number of more than two parts was refused.
* Fixed an issue where the board functions of a member were not shown on their profile, which was missed in the move to Symfony.
* Fixed an issue where a birthday photo linked to the album it came from rather than to the album of the member it is of, and where the photos were shown in the same order every time.
* Fixed an issue where the link for ordering a book was wrong.
* Fixed an issue where user-visible messages were written where the extractor cannot see them, which left them untranslated.
* Fixed an issue where the Mercure hub kept a history of what it had sent.
* Fixed an issue where the development environment named the Mercure hub at an address it does not answer on.
* Fixed a number of styling issues on the dashboard, the navigation bar, the profile and the photo pages, among them elements that overlapped in the wrong order and a few that did not render correctly in the dark theme.

### [v5.2.1](https://github.com/GEWIS/radix/tree/v5.2.1) (2026-08-27)

#### Added
* Added `failed_fallback` on RabbitMQ for a failure that cannot be written to the database, which `app:messenger:recover-failures` moves back into `failed` every ten minutes. Losing an envelope now takes both stores being unreachable at once.
* Added a connection timeout to both database connections, which bounds the attempt to connect but cannot end a query that has already started.

#### Changed
* Improved the workers, which no longer end their process when the broker goes away: a receive that throws yields nothing, so the worker sleeps and asks again in the process it already has. Only receiving is caught, as a failing acknowledgement has to stay an error or a message the broker will hand out again is reported as handled.
* Improved the entrypoint, which no longer exits on an unreachable database, so a container restarted during an outage comes up to serve the maintenance page instead of crash-looping. It records that it did not migrate and leaves a retry behind, and the healthcheck stays red until both databases answer with nothing left to migrate.
* Improved the restart of a worker by keeping an opcache file cache, so it no longer costs a full recompile.
* Changed `/health` to answer the container's own probe over the loopback and nothing else, as it opens both connections on every request and during an outage that is two connect timeouts occupying one of the eight FrankenPHP worker threads.
* Changed the production log to the shared `data` volume, with a copy on stderr, because `var/` belongs to a single container and is orphaned with it.

#### Fixed
* Fixed an issue where a scheduled command whose retries were spent took the website and the host under it down. The failure was written to `failed`, which is the database that was unreachable, the exception left the worker loop, `messenger:consume` exited before the message was rejected, and RabbitMQ handed it straight back to the container Docker had just restarted.

### [v5.2.0](https://github.com/GEWIS/radix/tree/v5.2.0) (2026-08-26)

#### Added
* Added a queue overview to the administration, which reports what each transport contains and lists the messages that failed, without acknowledging, retrying or removing any of them.
* Added an official warning and a suspension as decisions about a member of their own, each naming the member it is about, rather than being written as free text.
* Added a decision putting candidates forward for a coming board, with one sub-decision per candidate and the constitutional order carried by the order of those sub-decisions.
* Added a decision telling a body that it may continue to exist, which refers to the foundation the body already has instead of founding it a second time.
* Added a link from a decision to the virtual decision that is its counterpart, so the decision search answers with the one taken in the real meeting and folds its counterparts away underneath instead of returning both.
* Added an explanation of the password requirements wherever a password is set, which reads the length bounds off the policy and says why we count guesses rather than character classes.
* Added a search over the name and both descriptions of a mailing list.
* Added a red asterisk to the label of every required form input.

#### Changed
* Improved the multi-step forms by moving them onto Symfony's form flow, so a step is validated on the server as it is handed in rather than everything at the end. The sign-up, an external application, a custom page, a body's page, a company profile, a vacancy and an activity all go through it.
* Improved `app:image:pregenerate`, which now only walks storage and dispatches, leaving the encoding to the image workers instead of doing it in the container that serves requests, and which gained `--force` for a changed variant set, quality or encoder.
* Improved the overviews by giving all of them the same pagination, which asks for rows and a total rather than for a Doctrine paginator, and by turning the four admin tables that paged by hand into components.
* Improved the public overviews that grow their list rather than paging it by giving them one step of twenty-four, which leaves no half-finished row at any width the site's grids are laid out in.
* Improved the bodies and mailing list overviews, which rendered everything they had, by paging them.
* Improved the questions asked before something irreversible by putting all of them through the two shared modals, one for a single action and one serving a whole table.
* Improved the removal of a decision, which is confirmed on the meeting itself instead of on a page of its own, and which says there why the register turned it down.
* Improved the register's addresses by naming a meeting throughout by the abbreviation every decision cites it with. The website keeps its own token, as those addresses are printed, bookmarked and linked to.
* Improved the length of a sudo grant, which lasts thirty minutes rather than ten, so a longer job no longer asks for the password again halfway through.
* Improved the gates on external applications and API principals, both of which are credentials that can authenticate as somebody else and now ask for sudo, and opened the API principals to an administrator rather than to the register's administrator alone.
* Changed the activity form to ask for the organising body, the company and the category rather than opening each of them on whatever came first in the list.
* Changed the forms for a budget, a financial statement and a body regulation to turn down a date later than the meeting that approved it, and the checker to report the ones already recorded.
* Changed the removal of a decision that names a deleted member to be refused, since that record is kept for the sake of the decisions naming it.

#### Removed
* Removed three capped member searches that nothing calls any more, among them the one that answered `GET /api/members` with the first thirty-two members and said nothing about the rest.

#### Fixed
* Fixed an issue where changing the page on the meetings overview and on both account overviews left the rows of the previous page in place.
* Fixed an issue where the page, the search and the sort of those overviews were missing from the address, so a page could not be linked to and a reload went back to the first one.
* Fixed an issue where a body's members and e-mail address were shown only on a full authentication, so a member returning on a remembered session was told to sign in on a page they were already signed in to.
* Fixed an issue where the page that records a new decision never resolved, because the point and the decision number overwrote the wrong part of the address.
* Fixed an issue where the page that records a decision died on a collection prototype the form had already rendered itself.
* Fixed an issue where walking away from a half-filled form and starting again came back to the abandoned one with everything still in it.
* Fixed an issue where the check for an address the application already answers to looked at the first segment alone, which refused every custom page under `association`.
* Fixed an issue where the join form named the pillars of GEWIS without 'personal'.
* Fixed an issue where the infimum in the footer was more intrusive than it should be.
* Fixed an issue where the asterisk on the login forms sat a space away from the label it belongs to.

### [v5.1.1](https://github.com/GEWIS/radix/tree/v5.1.1) (2026-08-25)

#### Fixed
* Fixed an issue where (re)setting passwords was not possible due to an incorrect pwned passwords API call.
* Fixed an issue where the birthday picture carousel did not update its links.

### [v5.1.0](https://github.com/GEWIS/radix/tree/v5.1.0) (2026-08-25)

#### Added
* Added restriction of the register to the association's own network; `ROLE_DATABASE_ADMIN` and `ROLE_DATABASE_READ_ONLY` are only granted to requests coming from `REGISTER_IP_RANGES`.
* Added a 'Decisions' tab to the meeting management component, which reads the decisions of a meeting straight from the register and knows the next free numbers.
* Added `app:image:pregenerate` to fill the image variant cache ahead of time, at a paced rate.
* Added lapsing of abandoned revisions for companies, vacancies, bodies, and polls, instead of only for activities.
* Added cleanup of the files a lapsed revision named, such as company logos and body images, once the removal is committed.

#### Changed
* Improved serving of image variants by moving the encoding off the request path onto a bounded queue, which re-enables the images that were disabled in v5.0.3.
* Improved scheduling of recurring work by merging the three schedules into one and dispatching every task onto the `cron`, `gdpr`, or `maintenance` transport, so that consumers can be scaled and a failed run is kept.
* Improved the safety of scheduled commands by giving each of them a lock that is shared between containers, rather than relying on there being a single worker.
* Improved resource usage by bounding what each container may take from the host and by sizing FrankenPHP's threads and workers explicitly.
* Improved `app:education:flatten-documents`, which now rasterises in its own process at a bounded pace (`--delay`, `--limit`) instead of queueing the whole backlog at once.
* Improved the migration of legacy meeting documents, which now rebuilds them into the agenda point and version model, skips what has already been migrated, and reports how many rows are left after every run.
* Improved the serving of regulations from the Public Archive by reading the current version from the folder of the policy itself, so approving a new version no longer changes the address it is downloaded from.
* Improved access to regulations for visitors who are not logged in, such as those signing up for a public activity.
* Improved the e-mail a prospective member receives when the secretary approves them, which still described the membership number and activation link of GEWISWEB.
* Improved the responsiveness of the register by queueing its e-mails instead of sending them during the request, which could cause Stripe to send the same event again.
* Improved the GitHub issue templates.
* Changed when a revision lapses: everything that is not approved now lapses after thirty days, and only once the activity, vacancy, or poll it belongs to is in the past.
* Changed `app:activity:delete-stale-drafts` to `app:application:delete-stale-revisions`, as it is no longer an activity command.

#### Removed
* Removed the panel that spoke of synchronising a meeting, as the projection follows the register within the same request.
* Removed the requirement on the LDAP extension, which is no longer used.

#### Fixed
* Fixed an issue where the commit hash was not available in production.
* Fixed an issue where the link to the Confidential Peer Support page still used the old term (CCP).
* Fixed an issue where the editor for custom pages did not use the background of the page itself, so an author did not see the content as it would be read.
* Fixed an issue where the option calendar painted a day white in the dark theme.
* Fixed an issue where the brand red was used as the emphasis colour of Bootstrap's `primary`, resulting in red text on a blue fill.
* Fixed an issue where the tests for the register's network check were not isolated from the trusted proxy setting.
* Fixed an issue where the access log recorded the full `Permissions-Policy` and `Content-Security-Policy` header on every single response.

### [v5.0.3](https://github.com/GEWIS/radix/tree/v5.0.3) (2026-08-24)

#### Changed
* Temporarily disabled the serving of image variants, as a page of uncached thumbnails was enough to saturate the host.

### [v5.0.2](https://github.com/GEWIS/radix/tree/v5.0.2) (2026-08-24)

#### Changed
* Improved the transactional e-mails by setting the facts of a notice out as a labelled block and by giving every e-mail the same button and fallback link.
* Changed production mail to be relayed through Postfix instead of Mailpit, so that a message is accepted into a local queue and retried.

#### Fixed
* Fixed an issue where the proxies the deployment is reached through were not named, so every visitor was recorded as the proxy. This left the exam archive open to everyone, kept the July registration window open, and made the rate limiters share a single bucket.
* Fixed an issue where read-only maintenance refused everything that was not a safe HTTP method, which refused signing in and stopped live components from paging, filtering, sorting, and loading more.
* Fixed an issue where the dropdown menus in dark mode used the styling of the light mode.
* Fixed an issue where the panels on the frontpage were too narrow on semi-large mobile devices.

### [v5.0.1](https://github.com/GEWIS/radix/tree/v5.0.1) (2026-08-23)

#### Changed
* Improved the layout of the career overview, where the closing date of a vacancy now sits below the vacancy on narrow screens instead of beside it.
* Changed `report:generate:full` to `app:decision:generate`, so that it carries the `app:` prefix every other command has.

#### Fixed
* Fixed an issue where the read-only maintenance banner could not be closed, hiding the page behind it.
* Fixed an issue where the hero on the frontpage grew out over the navigation bar on short phones.

### [v5.0.0](https://github.com/GEWIS/radix/tree/v5.0.0) (2026-08-23)

#### Security
* Put the member records and the query tool behind sudo. A member's record carries their address, telephone number, date of birth, student number and mailing list subscriptions, and the query tool reads the register directly; both were reachable for as long as a session lasted.

#### Added
* Added radix as the first release of the merged application, the largest either application has ever had. Both applications were rewritten from Laminas MVC onto Symfony and then merged, and nothing was tagged on either side after GEWISWEB v4.9.1 and GEWISDB v4.7.0, so this entry covers the whole rewrite as well as the merge.
* Added two roles of its own to the register, worked out from the board's own decisions rather than written down against an account: `ROLE_DATABASE_ADMIN` for whoever is secretary right now, and `ROLE_DATABASE_READ_ONLY` for one who has been relieved but whose year is not yet discharged, so the questions their report raises can still be asked. Neither is granted before multi-factor authentication is enrolled.
* Added drag-and-drop ordering of sign-up questions and the options of a choice question, and marking one option as the default.
* Added reading of EXIF metadata from uploads and deriving the album's date range from it.
* Added a setting for a member to hide the photos they are tagged in from their own photo page (none of them, the ones they pick, or all of them), alongside their other privacy preferences.
* Added an account and identity for every company representative instead of one shared login. Invitations carry a hashed split token valid for a week, an address can belong to only one representative, and administrators can reissue or withdraw an invite, assign the primary contact, invalidate sessions, and suspend or remove an account.
* Added the members area, and reworked meeting documents into a master document with versioned files, filed under free-form numbered agenda points. Minutes are versioned the same way.
* Added member settings for privacy and cosmetics.
* Added self-service data export: a member asks for their data and is e-mailed a link when it is ready, with the notification centre saying so as well.
* Added a real-time layer over Mercure: one application-wide connection, a private per-session topic, a private per-user topic and a public broadcast topic, with toasts rendered by cloning the existing markup so server flashes keep working unchanged.
* Added site-wide announcements and an application-level maintenance mode, so everyone currently online can be reached.
* Added versioning to the API contract. New endpoints ask for version 5.0.0, named either in the `Accept` header or in `X-Api-Version`.

#### Changed
* Changed the two applications into one Symfony application, radix, with a single `src/`, `config/`, `templates/` and `composer.json`.
* Changed the version numbering to 5.0.0, as GEWISWEB stood at v4.9.1 and GEWISDB at v4.7.0 and neither of them is the application that continues here.
* Replaced the twice-hourly synchronisation between the two applications with two entity managers in one kernel: the register on PostgreSQL, and the website's own data and its projection of the register on MariaDB.
* Retired the separate report database, keeping the projection alongside the rest of the website's data and regenerating it from the register.
* Moved the register into the administration under `/{_locale}/admin` with the rest of it, and grouped the sidebar by subject rather than by application. A meeting used to be described twice, by its decisions in one place and by its documents in the other, and a body likewise had its composition in one and its page in the other. Each is one record now, with one owner. The website's own URLs are unchanged.
* Changed the sign-up, checkout and renewal pages to use the site's own navigation bar and footer, and gave them the language in their address like every other page. `/join` still answers and sends the visitor into whichever language they are already reading.
* Replaced the two legacy storage migrations with a single resumable command, `app:storage:migrate`, which moves every inherited file out of the flat content-addressed pool and into the `data/` layout: photos, company and body images, course documents, the images embedded in custom pages, and the flat meeting documents. It journals each item as it commits, so an interrupted run continues where it stopped rather than starting over.
* Migrated both applications from Laminas MVC to Symfony 8.1, as Laminas MVC could not be maintained sustainably after the decline in upstream contributions.
* Rebuilt the frontend on Bootstrap 5 with Symfony UX, Stimulus and Live Components. jQuery is gone, SCSS is compiled with `dart-sass` and TypeScript with `swc`, and the website has a dark theme.
* Changed the application to be served from FrankenPHP rather than NGINX with PHP-FPM, alongside Mercure, RabbitMQ for messages and scheduled tasks (`high_priority`, `normal_priority` and `bulk` workers, plus `default` and `gdpr` schedulers) and Valkey for caching.
* Rebuilt authentication and account security on Symfony's security components: per-device remember-me tokens that are signed and rotate, every active session listed under `/security` and terminable on its own, TOTP two-factor authentication with single-use backup codes stored encrypted, and a sudo mode in front of anything sensitive. Board members and administrators are stripped of their roles until they enrol.
* Replaced the legacy "unapproved" copies of activities, companies and vacancies with one immutable revision lifecycle on `symfony/workflow`: draft, submitted, in review, changes requested, rejected, approved, closed. An approved revision is live and is never edited; editing writes the next one.
* Put a body's own page through the same workflow, and polls with it. A poll is never edited: a question members have started answering cannot be rewritten underneath them, so asking again after a rejection writes a new revision that carries the previous wording over, for the board to read side by side. Approving a question is also scheduling it, so the closing date is filled in on the decision screen; taking a poll down early moves that date to today, and nothing that was asked is thrown away.
* Changed revision review notifications to write to the reviewer when a revision is handed in: internal affairs for an activity, a poll or a body's page, external affairs and C4 together for a company profile or a vacancy. Nothing is sent when the person who handed it in has the role that reviews it, which is what made the old website's version easy to ignore.
* Rebuilt the activity overview as a live component: search by name, filter by category, labels, organising body, open sign-up and date range, loading more on scroll instead of paginating, with a year selector and a search that looks across every association year at once.
* Redesigned the activity listing around a stacked date badge, month dividers, and a sign-up deadline that always names the next list still to close, so a deadline no longer disappears once an earlier list has closed.
* Made a category mandatory on every activity, replacing the `isMyFuture` flag with a `career` category that the MyFuture logo now follows.
* Rebuilt the option calendar so that nothing is written down per body. How many activities a body may propose is worked out when it is asked for, so a body founded after a period was opened is no longer shut out of it by a row nobody wrote. A period keeps its two windows apart (when proposals may be handed in, and which days they may fall on), and limits are exceptions, either standing for a body or for one period.
* Changed an activity to ask GEFLITST and the treasurer for a facility as soon as the box is ticked on a draft rather than when the activity is submitted, because both have people and equipment to arrange and the board may take days to decide.
* Changed an activity abandoned with the board or already decided against to lapse after three months, the way a draft lapses after thirty days. An activity whose sign-up lists carry sign-ups is still never deleted.
* Rebuilt the photo module on namespaced file storage and a `libvips` image pipeline. Variants are pre-generated asynchronously over Messenger and served with day-signed URLs and `X-Sendfile`. Glide is gone; the application authorises every image itself.
* Gave the album manage view a masonry grid, and album search a pass across every association year.
* Rebuilt the public career pages: a companies overview with a featured spotlight, a company page with its open positions and its upcoming activities in a sidebar, and a vacancies overview whose filters sync to the query string.
* Replaced the free-form vacancy categories with a fixed set (jobs, internships, traineeships, student jobs and thesis projects), each carrying its own labels and badge colour.
* Gave the Career menu its own Companies entry, so a company stays reachable when it has no active vacancies.
* Changed companies to provide two logos, one square-ish and one rectangular-ish, and fit each whole into the box where it belongs, with a monogram fallback that lands in exactly the same box so lists line up either way.
* Rebuilt the exam and summary archive. An uploaded document is rasterised once, into a JPEG per page, and downloads are built from those pages: the old site rasterised on every single download, which is how it ran out of time and memory on a long exam.
* Restored both kinds of watermarking, now built off the request thread at around 50 ms per page.
* Paginated the queue of documents waiting to become downloadable, and stopped naming a summary's author to a reader who may not download it.
* Moved recurring documents into an association-wide reference library that a meeting selects from, and gave meetings a local time and place and an audit log of their own.
* Redesigned the member profile into panels that adapt to who is looking: your own information and a link to your security settings for you, the membership end date and keycode status for the board, and the public committee history and photos for everyone else.
* Turned the administration's full-red sidebar into a white surface on a soft grey page, opened its dropdowns to the side rather than over the items beneath them, and made it stick to the top of the viewport the way the breadcrumbs already did.
* Changed external applications to authenticate members and to give every one of them the `sub` claim whatever their signature scheme, ahead of the deprecated `lidnr` claim being removed before the end of 2026.
* Rebuilt the register's own screens: a paginated and filterable member list, the member record laid out as panels, an overview and a readable detail page for registrations, a five-step registration flow, a dashboard built around what needs someone, and a query console built around its editor. A decision reads as one text rather than a line per subdecision.
* Improved the register's status, which now has one reader and one home. The admin sidebar's two badges ran a dozen queries on every page of the administration to print two numbers; they are counted on their own now, cached for a minute, and what the register needs doing is shown in the member notification centre to whoever may act on it.
* Changed the notification centre to group on what a notification says and when it happened, rather than collapsing every consecutive notification of one kind. Two sign-ins from different devices are two lines, and a line reaches back at most a day from its newest notification.
* Paginated the overviews that listed everything they could find (polls, news, education and pending activities), and gave the course and album overviews the infinite scroll the career, activity, body and news overviews already use.
* Moved the API onto API Platform. Almost every endpoint is a resource in `src/ApiResource` fed by a state provider in `src/State`; the legacy endpoints are byte-identical, with the member payload's key order and wire names frozen on the DTO.

#### Fixed
* Fixed annulment to propagate: annulling a decision reverts or removes each subdecision it made, so a body founded at a board switch and later annulled no longer lingers in the projection because the entity behind it was never removed.
* Fixed the replay where it walks into the parts of the register the old per-type generation never looked at. A decision put right by turning the original into a textual one and taking it again is now replaced by what the register actually says, and what it brought about is reverted first, so the body member it discharged is a member again.
* Fixed submenus on dropdowns, which were lost in the move from Bootstrap 3 to 5.
* Fixed unknown `/api` paths to answer the `error-router-no-match` that `openapi.yaml` has always documented and that the catch-all was swallowing.
* Fixed the order of `GET /api/members`, which carries a limit of 32 and had no `ORDER BY`, so it returned an arbitrary 32 of the eligible members, and a different arbitrary 32 on the next call.

#### Internal
* Upgraded to Doctrine ORM 3, and wrote seeders and fixtures that produce a register the checker passes.
* Moved the translations to XLIFF.

---

## GEWISWEB

The releases of the GEWIS website, up to the merge. Tags and links point at the archived
[GEWIS/gewisweb](https://github.com/GEWIS/gewisweb) repository.

### [v4.9.1](https://github.com/GEWIS/gewisweb/tree/v4.9.1) (2026-05-12)

* Fixed an issue where viewing voting committees would result in 404 errors.
* Updated dependencies.

### [v4.9.0](https://github.com/GEWIS/gewisweb/tree/v4.9.0) (2026-05-12)

* Added the ability to reorder meeting documents via drag-and-drop.
* Added Zettle as an option for activity facilities.
* Added a splash screen for the browser console.
* Added autofocus to the album and decision search bars.
* Added promoted ordering of sign-up lists.
* Added the requested facility to activity email subjects.
* Improved poll option spacing.
* Improved tutor link handling.
* Fixed multiple issues in attendance mode, including incorrect dialog rendering and default values.
* Fixed an issue where thumbnails would not resize correctly when the layout changed.
* Fixed an issue where inline drag-and-drop events would not function.
* Fixed an issue where the console splash relied fully on external resources.
* Fixed an issue with missing installation functions (e.g. `Inkoper`) and incorrect mappings.
* Fixed issues with enum conversion (`PostalRegions`) and application language handling.
* Fixed missing migrations for course documents.
* Fixed improper membership checks for public BM/GMM body pages.
* Updated dependencies.
* Updated security-related files and disclosure policy references.
* Updated various reference models, board functions, mailing lists, and association data from GEWISDB.

### [v4.8.0](https://github.com/GEWIS/gewisweb/tree/v4.8.0) (2025-02-11)

* Added ❄️🎆❄️🎆❄️🎆.
* Added the option for the board to hide a Photo of the Week from anonymous users.
* Added sign-up list deadlines to the activity overview.
* Added functionality to mark participants of an activity as present/not present (thanks to @LuukBlankenstijn).
* Improved activity overview time diff element.
* Improved codebase for future development.
* Improved handling of access privileges on custom pages.
* Improved layout of Photos of the Week.
* Improved error pages.
* Improved navbar layout.
* Improved naming of fields in activity creation form.
* Fixed an issue where diagnostics were not properly reported.
* Fixed an issue where submenus would not properly close on mobile phones.
* Fixed an issue where the card layout would break when no footer was present.
* Fixed an issue where a company could be created without a logo resulting in an error when viewing the company profile.
* Fixed an issue where the contract number for a company package was not indicated as mandatory.
* Fixed an issue where it was not possible to toggle the language of a company profile while editing the profile.
* Fixed an issue where there was a disconnect between the year and week for Photos of the Week resulting in incorrect combinations (e.g. "Week 1 of 2024" in 2025).
* Fixed an issue where automatic GDPR removal of old sign-ups was not working as expected.
* Fixed an issue where admins could subscribe external participants to a sign-up list while the sign-up list was not open.
* Fixed an issue where the Photo of the Week on the homepage would link to the wrong photo.
* Fixed an issue where the new proxies were incorrectly recognised as client devices.
* Updated dependencies.

### [v4.7.1](https://github.com/GEWIS/gewisweb/tree/v4.7.1) (2024-12-16)

* Fixed an issue where the time diff calculation for activities was off when there was only a whole number of weeks left.

### [v4.7.0](https://github.com/GEWIS/gewisweb/tree/v4.7.0) (2024-12-16)

* Added link to historical overview of BM/GMM bodies.
* Added link to public BM/GMM body profile from the advanced overview.
* Added search for photo albums.
* Added 🎈🎈🎈.
* Improved icon for sharing links of photos.
* Improved card and grid system for BM/GMM bodies, companies, and jobs.
* Improved activity overview with more information about the activity and time till activity/for how long the activity still lasts.
* Improved layout of photo albums.
* Improved rendering of album covers by using Glide.
* Fixed an issue where there was no backlinking for GMM bodies in breadcrumbs.
* Fixed an issue where abrogated bodies would still show (potential) upcoming activities on their public profile.
* Fixed an issue where the translation for abrogation date was incorrect in the overview of abrogated bodies.
* Fixed an issue where the name of a BM/GMM body could lead to XSS.
* Fixed an issue where the two panels on the education page used incorrect styling.
* Fixed an issue where the year selector for activities and photos would not show selection.
* Fixed an issue where the comparisons for discharges and abrogations could be wrong.
* Fixed an issue where the public profile of a BM/GMM body was not formatted with Markdown.
* Fixed an issue where the activity/album year selectors were incorrectly styled.
* Updated dependencies.

### [v4.6.0](https://github.com/GEWIS/gewisweb/tree/v4.6.0) (2024-11-27)

* Added an overview for all types of GMM bodies to make it easier to view them.

### [v4.5.1](https://github.com/GEWIS/gewisweb/tree/v4.5.1) (2024-11-20)

* Fixed an issue where the URL for the CPS page was incorrect in the navbar.

### [v4.5.0](https://github.com/GEWIS/gewisweb/tree/v4.5.0) (2024-11-13)

* Added administrative user overview.
* Added plankAPI integration for activities.
* Added links to GitHub in global footer.
* Improved mixing of activities in the news feed.
* Improved handling of permissions for the admin interface.
* Improved linking to current version of the website.
* Improved viewing of poll comment authors for the board.
* Improved development setup of the project by adding migrations and proper data seeding.
* Improved security of connections to the databases.
* Fixed an issue where poll approval dates could be confusing.
* Fixed an issue where extra slashes could be added to URLs that were invalid.
* Fixed an issue where permissions for `active_member` could be make it look like more permissions were granted than was the case.
* Updated dependencies.

### [v4.4.1](https://github.com/GEWIS/gewisweb/tree/v4.4.1) (2024-08-31)

* Updated `security.txt`

### [v4.4.0](https://github.com/GEWIS/gewisweb/tree/v4.4.0) (2024-08-24)

* Added link to upload meeting documents directly from meetings.
* Added informational messages for authorizations.
* Improved language-aware link management.
* Improved account registration process (now only called "activation").
* Changed the method of revoking authorizations to a modal to require additional confirmation.
* Changed frequency of syncs with GEWISDB (when healthy and syncs are not paused).

### [v4.3.2](https://github.com/GEWIS/gewisweb/tree/v4.3.2) (2024-07-31)

* Fixed an issue (again) where the URLs generated to redirect after login would explode.
* Fixed an issue where certain routes would throw an exception if it were the first request in a session.

### [v4.3.1](https://github.com/GEWIS/gewisweb/tree/v4.3.1) (2024-07-28)

* Fixed an issue where URLs starting with `index.php` would result in all URLs on that page being broken.
* Fixed an issue where the alternate hreflangs would miss a slash if the language was not present in the URL.

### [v4.3.0](https://github.com/GEWIS/gewisweb/tree/v4.3.0) (2024-07-28)

* Added list of inactive fraternity members to fraternity pages.
* Improved layout of public body pages by moving (and adding new) details to a sidebar.
* Improved layout of activity details when viewing an activity.
* Fixed an issue where debug logging caused excessive storage utilisation.
* Fixed an issue where installations of board members were incorrectly sorted.
* Fixed an issue where the API routes were language-aware.
* Fixed an issue where the URLs generated to redirect after login would cause unnecessary indexing by search engines.
* Fixed an issue where it was possible to directly use `index.php` for routing.
* Fixed an issue where company/job attachments/links would always be shown due to faulty logic.
* Fixed an issue where wrapping of words in Markdown context was broken.

### [v4.2.1](https://github.com/GEWIS/gewisweb/tree/v4.2.1) (2024-06-27)

* Added automatic 🎈🎈🎈 so @tomudding can sleep.
* Added automatic removal of old login attempts in accordance with privacy policy.
* Improved wording of the disabled account notice.
* Improved wording of registration requirements.

### [v4.2.0](https://github.com/GEWIS/gewisweb/tree/v4.2.0) (2024-06-23)

* Added 'Last Modified' timestamp to files in the Public Archive.
* Added proper Markdown support to company descriptions and jobs.
* Added meeting type filters to meeting overview.
* Added historical overview for abrogated committees.
* Added notice when you are not allowed to download education documents.
* Added the option to edit existing subscriptions without having to resubscribe to activities.
* Added warnings when leaving certain pages while an upload is in progress.
* Added automatic removal of old activity data in accordance with privacy policy.
* Improved admin interface for managing photos.
* Improved qualitify of Photo of the Week pictures.
* Improved watermarking of education documents.
* Improved rendering of Markdown in certain places.
* Improved (historical) body information viewing.
* Improved automatic redirect after login to previous page.
* Increased number of activities shown for bodies from `3` to `5`.
* Changed occurrences of 'Bylaws' to 'Articles of Association'.
* Fixed issue where exporting GDPR data subject requests failed.
* Fixed issue where photos would be deleted even when still present in another album.
* Fixed issue where photo URLs generated by Glide would be accessible indefinitely.
* Fixed issue where logging in without an e-mail address was still possible.
* Fixed issue where image injection in Markdown was possible.
* Fixed issue where album name validation was too strict.
* Fixed issue where functions in bodies were incorrectly ordered.
* Fixed issue where authorizations would not be shown for past meetings.
* Fixed issue where viewing very old activities would result in a fatal exception.
* Fixed issue where pagination of historic polls in the admin interface did not work.
* Fixed issue where zeroth meetings were not viewable.
* Fixed issue where future installations or discharges would already be effective.

### [v4.1](https://github.com/GEWIS/gewisweb/tree/v4.1) (2023-12-31)

* Added information on tutoring to the education page.
* Added overview for similar courses.
* Added links to directly submit/search infima on the Supremum website.
* Added fail-safe for manually assigned roles to let them automatically expire.
* Added proper Markdown support to `Activity`, `NewsItem`, and `OrganInformation`.
* Added highlights to search terms in the results of a decision search.
* Added functionality to assist with GDPR data subject requests.
* Improved searching for specific meetings by allowing the English initialism of the meetings.
* Improved course document display by separating exams & summaries and ordering by date.
* Improved wording on the privacy widget to prevent confusing analytics with tracking.
* Improved activity creation form by moving it to the more spacious administration section of the website.
* Improved activity overview page by not removing structure and simple styling from descriptions.
* Improved activity sign-up process.
* Improved separation of concerns by splitting `board` and `admin` privileges.
* Removed links to education pages that are behind a login.
* Fixed issue where cropping images resulted in an incorrect aspect ratio.
* Fixed issue where requesting an infimum around midnight resulted in an exception.
* Fixed issue where the sign-up overview was not responsive on mobiles.
* Fixed issue where activities did not appear in the news section of the front page.
* Fixed issue where injection of HTML in activity descriptions was possible.
* Fixed issue where existing custom pages had URLs longer than the limit.

---

### [v4.0.2](https://github.com/GEWIS/gewisweb/tree/v4.0.2) (2023-09-13)

* Fixed issue where (sub)decisions removed in GEWISDB were not removed during synchronisation.

---

### [v4.0.1](https://github.com/GEWIS/gewisweb/tree/v4.0.1) (2023-09-11)

* Added the option to mark a sign-up list field as sensitive. Sensitive fields are only viewable by the organiser or the board.
* Added tooltip to meeting documents to show when the meeting document was uploaded.
* Improved activity admin approval view by preserving structure of activity descriptions.
* Improved sign-up form by adding asterisks to denote required fields.
* Fixed issue where the navbar was grey instead of GEWIS red.
* Fixed issue where it was possible to use special path characters for custom routes.
* Fixed issue where sub-albums did not display the 'NEW' tag if they were recently created.
* Fixed issue where photos in the admin album overview would not load.
* Fixed issue where the 'Text' sign-up list field was never validated when signing up.
* Fixed issue where activities that were not yet approved could be viewed by everyone.

---

### [v4.0](https://github.com/GEWIS/gewisweb/tree/v4.0) (2023-08-30)

* Added notice for `administrator`s to warn them about their powers.
* Added history of board positions to member profiles of board members.
* Added option to mark course documents as `scanned` to improve quality of watermarked PDF.
* Added option for organisers of activities to view sign-up list details up to a month after the activity ended.
* Added more detailed suggestions to failed searches to help with getting results.
* Added notice to polls to prevent personal data from appearing in polls.
* Added horizontal watermark to course documents to help with automatic OCR detection.
* Added button to historical poll overview to go to the current poll.
* Added language aware router for localised URLs (e.g. [gewis.nl/en/](https://gewis.nl/en/)).
* Added localisable routes to custom pages.
* Changed how historical polls are displayed and interacted with.
* Changed coding standard to catch issues before they make it to production.
* Changed map provider for photo locations from Google Maps to OpenStreetMap.
* Changed how translations are compiled.
* Changed localisation of polls.
* Changed validation of poll questions to always require them to end with a question mark.
* Improved support for password managers to autofill and change passwords.
* Improved `diff` display for proposed updates to activities and vacancies.
* Improved selecting required viewing privileges for custom pages by exchanging the text field with a list.
* Improved consistency of page headings for custom pages.
* Improved synchronisation script for GEWISDB by replacing not dropping all data at once.
* Improved layout of album overview when albums have long titles.
* Fixed issue where long poll options were not split across multiple lines.
* Fixed issue where it was not possible to update a `JobCategory`.
* Fixed issue where poll question was not shown on the frontpage.
* Fixed issue where renaming a `MeetingDocument` would redirect away from the current page.
* Fixed issue where it was not possible to unsubscribe from an activity.
* Fixed issue where body functions where displayed for the wrong body due to incorrect deduplication and ordering of body hashes.
* Fixed issue where e-mails with a `Reply-To` with special characters resulted in an exception.
* Fixed issue where MariaDB healthcheck did no longer work.
* Fixed issue where birthdays of expired memberships/graduate statuses were shown on July 1. 
* Fixed issue where it was not possible to view activity update proposals when the organiser was removed in the update.
* Fixed issue where it was possible to approve activity update proposals without having the proper privileges.
* Fixed issue where it was possible to comment on old or unapproved polls.
* Fixed issue where certain sign-up list fields would not show when selected.
* Fixed issue where errors in the synchronisation script for GEWISDB could result in (temporary) loss of data.
* Fixed issue where it was not possible to close a dropdown that was open by default on mobile devices.
* Fixed issue where (un)collapsing the main navbar would also (un)collapse the admin navbar.
* Updated dependencies.

---

### [v3.0.5](https://github.com/GEWIS/gewisweb/tree/v3.0.5) (2023-04-08)

* Changed text under active polls on the frontpage to be more descriptive.
* Removed notices regarding the changed password requirements.
* Fixed issue where adding spaces around poll content (e.g., comments) would circumvent length checks.

---

### [v3.0.4](https://github.com/GEWIS/gewisweb/tree/v3.0.4) (2023-03-28)

* Added bylaws and internal regulations to list of policies on the members page.
* Fixed issue where uploading a meeting document for a specific meeting would be uploaded to another meeting.

---

### [v3.0.3](https://github.com/GEWIS/gewisweb/tree/v3.0.3) (2023-03-25)

* Added sender and recipient names to e-mails.
* Fixed issue where keyholders were not correctly synced.
* Fixed issue where the 90-day reminder logic was inverted preventing external authentication.
* Fixed issue where the approver of an activity would be lost preventing being able to reset the approval status of the activity.
* Fixed issue where e-mails would not be sent if the recipient's name contains unicode characters.

---

### [v3.0.2](https://github.com/GEWIS/gewisweb/tree/v3.0.2) (2023-02-28)

* Added support for keyholders.
* Added `base-uri` to Content Security Policy to prevent hijacking of relative URLs.
* Changed website title from `GEWIS Website` to `Study Association GEWIS` (`Studievereniging GEWIS` when Dutch is selected as language).
* Changed sender of e-mails to `Study Association GEWIS`.
* Removed unused `photo_guest` role.
* Fixed issue where viewing retired fraternities could result in an error in certain cases.
* Fixed issue where going to an external application would fail if the 90-day reminder dialog was shown.

---

### [v3.0.1](https://github.com/GEWIS/gewisweb/tree/v3.0.1) (2023-02-14)

* Changed title of the "My Information"-page to prevent being able to track users through collected analytics.
* Changed login form validation messages to prevent account enumeration attacks.
* Changed login form redirects to prevent open redirects.
* Fixed issue where `graduate`s could be incorrectly assigned `active_member` privileges.

---

### [v3.0](https://github.com/GEWIS/gewisweb/tree/v3.0) (2023-02-10)

* Added support for marking sign-up lists as having limited capacity.
* Added support for adding a representative to a company (this is different from a company contact).
* Added `CompanyUser`s (i.e. representatives) that can manage company profiles.
* Added the GEWIS Career Platform where company representatives can log in to manage their company.
* Added support for company representatives to propose new jobs in the company's job package(s).
* Added support for company representatives to propose updates to existing jobs in the company's job package(s).
* Added support for company representatives to transfer jobs from expired job packages to non-expired job packages.
* Added support for company representatives to delete jobs.
* Added elementary support for company representatives to update their company's profile.
* Added the option to add a contract number to company packages.
* Added an approval queue for company profile and job (update) proposals.
* Added support for approving or rejecting job proposals (rejections may include a message that is shown to the company representative).
* Added support for applying or cancelling job update proposals (cancellations may include a message that is shown to the company representative).
* Added checks for passwords against the [GEWIS-hosted version of Pwned Passwords](https://pwned-passwords.gewis.nl). If a password is leaked in a public data breach, the user must reset their password before they can log in. When (re)setting passwords, this check is also performed and "pwned" passwords cannot be used.
* Added the Alcohol Policy to publicly available policies.
* Added timestamps to `SignUp`s to track when people signed up to a sign-up list.
* Added support for searching for specific decisions.
* Added timestamps to `Album`s to add a "NEW"-tag to recently uploaded albums.
* Added support for recording when a user has changed their password, this is used to see which users comply with new password requirements.
* Added support for renaming `MeetingDocument`s after being uploaded.
* Added timestamps to `MeetingDocument`s and `MeetingMinutes` to track when they are uploaded.
* Changed `AV` to `ALV` to adhere to the terminology from the bylaws.
* Changed the minimum required length of passwords to `12` for `User`s.
* Changed the career admin to move job categories and labels to separate sections, leaving more space to interact with companies.
* Changed most of the e-mail templates to use the new e-mail template from Stijl.
* Changed the default state of new jobs to be `published` (when approved).
* Changed the agreement text when subscribing to an activity to include the Alcohol Policy in accordance with changes to the Activity Policy.
* Changed the maximum number of decisions returned when searching to `100` (from `50`).
* Changed how decisions are displayed after searching or on meeting pages to improve readability.
* Changed the default duration of activation and password reset links to `24h` (from `∞`).
* Changed the default cookie `SameSite` directive to `Lax`.
* Improved several translations.
* Upgraded to PHP 8.2.
* Fixed issue where exams and summaries would still be inaccessible from the university's NAT'd Wi-Fi network.
* Fixed issue where the Content Security Policy was too lenient on what content was allowed.
* Fixed issue where cookies where incorrectly shared with sub-domains.
* Fixed issue where the privacy widget could appear after it was already dismissed.
* Fixed issue where a (limited) SQL injection was possible through the decision search field.
* Fixed issue where searching for decisions using only a meeting number would not return any decisions.
* Fixed issue where form validation on the login form was not applied.
* Fixed issue where proposing an update to an activity could silently fail.
* Fixed issue where selecting a meeting that shares its meeting number with another meeting of another type would prevent uploads of `MeetingDocument`s.
* Fixed issue where `deleted`, `expired`, or `hidden` members could still request a password reset.
* Updated dependencies.

---

### [v2.9.1](https://github.com/GEWIS/gewisweb/tree/v2.9.1) (2022-12-18)

* Added generation of members to the admin sign-up list participants overview.
* Improved the way upcoming meetings are displayed when multiple are planned.
* Improved several translations.
* Fixed issue where exams and summaries would be inaccessible from the university's NAT'd Wi-Fi network.
* Fixed issue where e-mails could be incorrectly classified as spam due to a missing `Message-Id` value.
* Updated dependencies.

---

### [v2.9](https://github.com/GEWIS/gewisweb/tree/v2.9) (2022-11-19)

* Added elementary support for remote member information update requests.
* Added support for editable courses.
* Added support for the deletion of courses and course documents.
* Changed option calendar to always start on Mondays regardless of used locale.
* Changed how options for activities can be proposed (this includes the ability to propose in different periods at the same time).
* Improved associations between members and resources to allow for easier removal of member data.
* Improved translations of all things related to meetings.
* Improved validation of the option proposal form.
* Improved ordering of album years in the photo admin dashboard.
* Improved distinction between normal folders and `Archive`d folders in the public archive.
* Fixed issue where the generation of an album cover would fail it the album only contained sub-sub-albums with photos.
* Fixed issue where course documents could not be downloaded due timeouts.
* Fixed issue where incorrectly filling out the option proposal form resulted in an error.

---

### [v2.8.9](https://github.com/GEWIS/gewisweb/tree/v2.8.9) (2022-10-12)

* Added the option to revoke an authorization that was made on the website.
* Improved the hiding of `deleted` members.
* Removed references to the `Web Commissie` and replaced them with `ApplicatieBeheerCommissie`.
* Removed last reference to `SuSOS`.
* Fixed issue where an invalid JWT cookie could lead to unauthenticated loops.

---

### [v2.8.8](https://github.com/GEWIS/gewisweb/tree/v2.8.8) (2022-10-02)

* Added a historical overview of body memberships on a member's page.
* Added breadcrumbs for bodies that are not listable.
* Added a button to GEWIKI on the Members page.
* Improved separation between sub-albums and photos in an album.
* Improved the performance of the `/career` page by reducing the number of executed queries.
* Improved loading of infima on the home page.
* Fixed issue where the privacy widget would not work as expected.
* Fixed issue where hidden members would appear in the results of a member search.
* Updated CKEditor.

---

### [v2.8.7](https://github.com/GEWIS/gewisweb/tree/v2.8.7) (2022-09-12)

* Added a switch to hide members from birthdays, search results, and logins.
* Added functionality to allow `graduates` to see their own photos and albums they are tagged in.
* Added a default cover for non-existing covers.
* Fixed issue where it was not possible to enable translatable fields in forms.
* Fixed issue where the Content Security Policy would break in production.
* Fixed issue where the Glide cache would need to be repopulated.
* Fixed issue where viewing bodies with inactive members resulted in an error.
* Fixed issue where viewing an album without start and/or end date resulted in an error.
* Fixed issue where execution of automated tasks was delayed.
* Updated CKEditor.

---

### [v2.8.6](https://github.com/GEWIS/gewisweb/tree/v2.8.6) (2022-08-30)

* Added a stricter Content Security Policy (CSP), mitigating multiple cross-site scripting (XSS) attacks.
* Changed `SuSOS` to `SudoSOS` and updated the associated links.
* Updated CKEditor.

---

### [v2.8.5](https://github.com/GEWIS/gewisweb/tree/v2.8.5) (2022-08-17)

* Added support for inactive body members.
* Changed abbreviation of audit committee to `KCC`.
* Removed gender from members.
* Fixed issue where uploading meeting documents could fail.
* Fixed issue where text that was supposed to be localised was not actually being localised.
* Fixed issue where custom pages could be deleted without the required privileges.
* Fixed issue where images could be uploaded without the proper privileges.

---

### [v2.8.4](https://github.com/GEWIS/gewisweb/tree/v2.8.4) (2022-08-03)

* Fixed issue where an incorrect runtime configuration was used, resulting in reduced performance.
* Fixed issue where performing a password reset resulted in an error.
* Updated dependencies.

---


### [v2.8.3](https://github.com/GEWIS/gewisweb/tree/v2.8.3) (2022-07-25)

* Added a link to the Housing page in the useful information menu.
* Fixed issue where a photo could not be deleted if it was used as a profile photo.

---

### [v2.8.2](https://github.com/GEWIS/gewisweb/tree/v2.8.2) (2022-07-13)

* Updated membership types.
* Updated rate limit lockouts.
* Changed `chairman` to `chair`.
* Added additional ACL checks for `graduate` members, access to member information and photos is now limited.
* Improved logic to determine if a board member is currently a board member.
* Removed duplicate e-mail addresses for `User`s.
* Removed legacy login service.
* Removed legacy member API for REX.
* Fixed issue where using the authentication process for external applications failed if the membership type claim was used.
* Fixed issue where `Board` was incorrectly translated as a specific board.
* Fixed issue where the menu would not switch between English and Dutch when changing languages.
* Fixed issue where logging in was not possible due to improper rate limit lockout configuration.
* Fixed issue where a CSP violation in Chromium based browsers broke the initial authorization with external applications.
* Fixed issue where redirecting after a failed login would not redirect to the correct page.
* Fixed issue where board members would not have `admin` privileges in the first year of the association year.
* Fixed issue where viewing specific body type without providing a body abbreviation could result in an error.
* Fixed issue where using two trailing slashes could result in an error.
* Fixed issue where viewing a job category for a specific company without a job slug provided could result in an error.
* Updated dependencies.

---

### [v2.8.1](https://github.com/GEWIS/gewisweb/tree/v2.8.1) (2022-06-07)

* Added the link to an activity in the description of the Google Calendar event creation tool.
* Added all internal regulations to the members page.
* Added link to the Confidential Contact Person (CCP) page in the useful information menu.
* Improved retrieval of photo aspect ratios by calculating them on persistence instead of on-the-fly.
* Removed COVID-19 information for activities in the activity menu.
* Fixed issue where newly elected board members would already have `admin` privileges while their term had not started.
* Fixed issue where the date of a normal photo album would incorrectly be shown as just a year instead of the full date.
* Fixed issue where the tree navigation for pages and photo albums would not behave as expected.

---

### [v2.8](https://github.com/GEWIS/gewisweb/tree/v2.8) (2022-05-29)

* Added a pop-up in the photo viewer for Photos of the Week to shown when they were voted 'Photo of the Week'.
* Added membership type to profile page for administrative purposes.
* Added membership type to the activity admin sign-up list overview.
* Added more claims to the JWT authentication for external applications to use; `email`, `family_name`, `given_name`, `is_18_plus`, `membership_typ`, and `middle_name`.
* Added an overview of external application authentications to the user's profile.
* Improved external authentication process by showing which claims will be available to the external application and allowing the user to deny the authorization. If the user has not used an external application for more than 90 days, they will get a reminder of what information is shared with the external application when trying to authenticate.
* Improved the warning and confirmation process when a member tries to grant an authorisation to another member who already has received 2 or more authorizations.
* Improved the 'Photos of the Week' page by creating virtual albums for each association year.
* Improved performance of album pages by dynamically loading tags and voted status for each photo.
* Improved performance of album pages by not repeatedly performing ACL checks for viewing metadata.
* Fixed issue where the button the button to set a photo as your profile photo would always be shown, even when you were not tagged in a photo.
* Fixed issue where anonymous votes on polls were not preserved.
* Fixed issue where external participants of an activity could not be signed off.
* Fixed issue where thumbnails of photos with EXIF rotation would not be correctly rotated resulting in incorrect aspect ratios.
* Fixed issue where sharing an already shared image would incorrectly structure the URL, resulting in unexpected behaviour.
* Fixed issue where album pages would fail to load if there existed a tag that belonged to an old member.
* Fixed issue where body names would be incorrectly capitalised.
* Fixed issue where long activity names could overflow the agenda panel of the frontpage.
* Fixed issue where viewing a non-existent body could result in a crash.
* Fixed issue where albums with sub-albums that did not have a cover photo could not be viewed.
* Fixed issue where sub-albums could not be made full albums again.
* Fixed issue where meeting minutes were called meeting "notes".
* Fixed issue where the ordering of functions within a body was wrong in English.
* Updated dependencies.

---

### [v2.7](https://github.com/GEWIS/gewisweb/tree/v2.7) (2022-03-27)

* Added a button to go from a photo in a member album to the actual album.
* Added automatic scrolling to the last viewed photo when you close the photo viewer.
* Added global error page to improve UX when an unrecoverable failure has occurred.
* Improved the ordering of the activity archive.
* Fixed issue where an error occurred while trying to view companies and jobs without a slug.
* Fixed issue where the album overview would not be accessible if an album did not have a cover photo.
* Fixed issue where an album could not be deleted if it did not have a cover photo.
* Fixed issue where it was impossible to type the letter `z` in the tag field.
* Fixed issue where using the arrow keys while tagging would inadvertently switch to the previous/next photo.
* Fixed issue where tag suggestions would not automatically have the first option selected.
* Fixed issue where a fully matching tag suggestion would not be automatically tagged.
* Fixed issue where tags would not be persisted in the DOM between PhotoSwipe sessions.
* Fixed issue where the user's identity was loaded for each photo in an album resulting in performance issues.
* Fixed issue where certain fonts and images were not cacheable.
* Fixed issue where Matomo was not accessible.
* Updated dependencies.

---

### [v2.6.1](https://github.com/GEWIS/gewisweb/tree/v2.6.1) (2022-02-13)

* Changed default site language to English.
* Added functionality to automatically infer the user's language preference.
* Added alternate URLs for pages.
* Changed default encoding of images from `jpg/png` to `webp`.
* Improved caching of resources (images, fonts, etc.).
* Fixed issue where an error was displayed even though an authorization was successful.
* Fixed issue where it was possible to authorize multiple people.
* Fixed issue where the frontpage panorama would not be the correct resolution.

---

### [v2.6](https://github.com/GEWIS/gewisweb/tree/v2.6) (2022-02-06)

* Added a button to the photo viewer to set a photo as your profile photo.
* Changed the activity option calendar, with improved controls for approving/deleting proposed options.
* Improved the layout of the course overview page.
* Preloaded required resources to improve future load time.
* Fixed issue where an activity could start after it had ended.
* Fixed issue where the member search page was visible to non-logged in members.
* Fixed issue where trying to set a non-existent photo as your profile picture would cause a crash.
* Fixed issue where loading fonts would be blocking, now swapped when ready.

---

### [v2.5.4](https://github.com/GEWIS/gewisweb/tree/v2.5.4) (2022-02-04)

- Changed Google Fonts to be hosted locally, to prevent violating GDPR.
- Removed final remnants from the old OASE integration.
- Fixed issue where the option calendar would not be visible in Chromium-based browsers.
- Fixed issue where "My Activities" was not accessible.
- Fixed issue where "Today's Birthdays" would be empty.
- Fixed issue where viewing a non-existent poll would fail.

---

### [v2.5.3](https://github.com/GEWIS/gewisweb/tree/v2.5.3) (2022-01-28)

- Added automatic generation of code documentation at [gewis.github.io/gewisweb](https://gewis.github.io/gewisweb/).
- Upgraded `laminas/laminas-form` to protect against a [potential reflected XSS vector](https://getlaminas.org/security/advisory/LP-2022-01).

---

### [v2.5.2](https://github.com/GEWIS/gewisweb/tree/v2.5.2) (2022-01-03)

- Added `Referrer-Policy` to restrict referrer information on cross-origin requests.
- Added `Permissions-Policy` to restrict access to web APIs which are not used by the website.
- Fixed issue where the activity notice on career activities would link to the CIB instead of the CEB.
- Fixed issue where the activity notice would show information about unsubscribing when no sign-up list was available.
- Updated dependencies.
- Updated the `$year` variable to `2022`.

---

### [v2.5.1](https://github.com/GEWIS/gewisweb/tree/v2.5.1) (2021-12-28)

- Added GitHub Actions for automated analysis and feedback of proposed changes.
- Added initial framework for (automated) unit testing.
- Updated the Public Archive to use the new file server.
- Switched to stricter type checking to set a baseline for code style and improved error checking.
- Fixed issue where pulsing attention dot would not get removed while navigating between photos.
- Fixed issue where albums with long names would create unnatural layouts.
- Fixed issue where albums with children would not be accessible.
- Fixed several other bugs while adding strict type checks.

---

### [v2.5](https://github.com/GEWIS/gewisweb/tree/v2.5) (2021-12-22)

- Added a privacy widget where users can set their tracking preferences.
- Improved the new photo viewer.
- Upgraded to PHP 8.1.
- Removed the old photo viewer.

---

### [v2.4.12](https://github.com/GEWIS/gewisweb/tree/v2.4.12) (2021-12-03)

- Added the ability to change sub-albums to normal albums.
- Added button to Supremum website in Members section.
- Remove defunct Microsoft Dreamspark/Imagine integration.

---

### [v2.4.11](https://github.com/GEWIS/gewisweb/tree/v2.4.11) (2021-11-29)

- Added security policy and [security.txt](https://gewis.nl/.well-known/security.txt).
- General improvements. 

---

### [v2.4.10](https://github.com/GEWIS/gewisweb/tree/v2.4.10) (2021-11-22)

- Improved accessibility by replacing `<i></i>` and `<b></b>` tags with more appropriate alternatives where necessary.
- Fixed issue where old, already approved, options would be considered 'overdue'.

---

### [v2.4.9](https://github.com/GEWIS/gewisweb/tree/v2.4.9) (2021-11-17)

- Fixed issue where it was not possible to create or edit job or banner packages for companies.

---

### [v2.4.8](https://github.com/GEWIS/gewisweb/tree/v2.4.8) (2021-11-17)

- Fixed issue where it was impossible to comment on polls. 
- Fixed issue where it was impossible to subscribe to a sign-up list when it contained sign-up options.

---

### [v2.4.7](https://github.com/GEWIS/gewisweb/tree/v2.4.7) (2021-11-16)

- Added admin interface to allow for management of activity calendar option periods.
- Added approve button to the activity calendar slide-out and fixed colour of original approve button.
- Improved option data in the activity calendar by displaying option type instead of creation time.
- Updated dependencies and removed the jQuery datetimepicker.
- Changed "lunch lecture" option type to "lunch break".
- Fixed issue where "My Activities" was shown to users who were not logged in.
- Fixed issue where the background of approved options in the activity calendar was not correctly coloured.
- Fixed issue where incorrectly encoded characters where displayed in imported or old data.

---

### [v2.4.6](https://github.com/GEWIS/gewisweb/tree/v2.4.6) (2021-11-06)

- Updated design and layout of the administration pages.
- Improved distinguishability of options in the activity option calendar.
- Switched from `utf8` to `utf8mb4`, allowing proper use of the full Unicode range (including new emojis).
- Privileges from old boards are automatically removed after July 1.
- Updated dependencies and removed unused dependencies.
- Fixed issue where visiting non-existent meetings would result in an exception.
- Fixed issue where the public archive would not be up-to-date.

---

### [v2.4.5](https://github.com/GEWIS/gewisweb/tree/v2.4.5) (2021-10-19)

- Improved layout of the main navbar, fixes overlap between members link and user's name.
- Fixed issue where most pages under `/member` were very slow. This significantly speeds up member lookups.

---

### [v2.4.4](https://github.com/GEWIS/gewisweb/tree/v2.4.4) (2021-10-12)

* Fixed issue where creation of a body profile was not possible.

---

### [v2.4.3](https://github.com/GEWIS/gewisweb/tree/v2.4.3) (2021-10-09)

* Added the activity language system to companies, this allows for easier management of companies and vacancies.
* Updated layout and styling of company admin pages (forms).
* Updated layout and styling of company profiles.
* Fixed issue where body pages did not show mutations.
* Several bug fixes and speed improvements.

---

### [v2.4.2](https://github.com/GEWIS/gewisweb/tree/v2.4.2) (2021-09-30)

* Added watermarking system to give downloaded exams and summaries a unique watermark.
* Added some more 🌈
* Changed datepicker to always start on Monday instead of Sunday.
* Fixed issue where videos on company profile did not work due to restrictive CSP.

---

### [v2.4.1](https://github.com/GEWIS/gewisweb/tree/v2.4.1) (2021-08-17)

* Fixed issue where users were unable to log out.
* Fixed issue where updating a company profile would delete it's language profiles.
* Several bug fixes and stability improvements.

---

### [v2.4](https://github.com/GEWIS/gewisweb/tree/v2.4) (2021-07-21)

* Upgraded to PHP 8.0 🎉.
* Several bug fixes.

---

### [v2.3](https://github.com/GEWIS/gewisweb/tree/v2.3) (2021-07-16)

* Upgraded to Laminas MVC.
* Several bug fixes.

---

### [v2.2.3](https://github.com/GEWIS/gewisweb/tree/v2.2.3) (2021-07-16)

* Re-added Infima.
* Fixed issue where sessions were not correctly persisted.

---

### [v2.2.2](https://github.com/GEWIS/gewisweb/tree/v2.2.2) (2021-07-07)

* Person who (dis)approved an activity is now shown in the admin details page.
* Fixed issue with activities breaking body pages.
* Fixed issue when trying to upload large photos.
* Fixed issue with Decisions not actively syncing.
* Fixed issue with Photo of the Week generation.

---

### [v2.2.1](https://github.com/GEWIS/gewisweb/tree/v2.2.1) (2021-06-29)

* Patched ORM to fix issues with Decisions not showing.
* Several bug fixes.

---

### [v2.2](https://github.com/GEWIS/gewisweb/tree/v2.2) (2021-06-27)

* Added Matomo to gather website analytics (tracking and performance).

---

### [v2.1](https://github.com/GEWIS/gewisweb/tree/v2.1) (2021-06-25)

* Hotfix for several major bugs after Docker deployment and Activity module update.

---

### [v2.0](https://github.com/GEWIS/gewisweb/tree/v2.0) (2021-06-24)

* Moved to Docker for deployment.
* Updated the Activity module; includes sign-up lists, activity categories, and bug fixes.
* Bug fixes.

---

### [v1.8](https://github.com/GEWIS/gewisweb/tree/v1.8) (2020-08-21)

* Made the new photo viewer the main photo viewer
* Allowed for adding labels to jobs
* Various other improvements to the Company module
* Added activity policy agreement to activity signup
* Various UI improvements
* Various bugfixes

---

### [v1.7-beta](https://github.com/GEWIS/gewisweb/tree/v1.7-beta) (2020-02-10)

* Changed website icons to fontawesome
* Added functionality for manually sorting meeting documents
* Various UI improvements
* Various bugfixes

---

### [v1.6-beta](https://github.com/GEWIS/gewisweb/tree/v1.6-beta) (2019-11-02)

* Implemented a new photo viewer next to the old photo viewer
* Improved the jobs overview
* Improved user registration
* Improved exception logging
* Various UI improvements
* Various bugfixes

---

### [v1.5.3](https://github.com/GEWIS/gewisweb/tree/v1.5.3) (2019-09-26)

* Various UI improvements
* Various bugfixes

---

### [v1.5.2](https://github.com/GEWIS/gewisweb/tree/v1.5.2) (2019-09-19)

* Improved option calendar
* Used more informative title for emails to GEFLITST
* Various bugfixes

---

### [v1.5.1](https://github.com/GEWIS/gewisweb/tree/v1.5.1) (2019-09-02)

* Implemented RFC2324
* Updated dependencies
* Various UI improvements
* Various bugfixes

---

### [v1.5.0](https://github.com/GEWIS/gewisweb/tree/v1.5.0) (2019-06-25)

* Revised the option calendar system
* Addded option for users to select profile pictures
* Added social media references
* Various UI improvements
* Various bugfixes

---

### [v1.4.2](https://github.com/GEWIS/gewisweb/tree/v1.4.2) (2019-05-10)

* Added ability to add documents to VV's
* Addded option for users to select profile pictures
* Profile pictures are now cached
* Automatic profile picture selection has been improved
* Various UI improvements
* Various bugfixes

---

### [v1.4.1](https://github.com/GEWIS/gewisweb/tree/v1.4.1) (2019-03-21)

* Sort meeting documents on number
* Add profile picture to user profile
* Add overview of users subscribed activities
* Various UI improvements
* Various bugfixes

---

### [v1.4.0](https://github.com/GEWIS/gewisweb/tree/v1.4.0) (2019-02-06)

* Redesigned the members page!
* Authorizations now send confirmation emails
* A warning will be displayed when authorizing someone with 2 authorizations
* Disclaimer on educational material
* Various UI improvements
* Various bugfixes

---

### [v1.3.2](https://github.com/GEWIS/gewisweb/tree/v1.3.2) (2018-03-02)

* Added page to browse the Public Archive to the website
* Various UI improvements
* Various bugfixes

---

### [v1.3.1](https://github.com/GEWIS/gewisweb/tree/v1.2.3) (2017-12-23)

* Added ability to browse member photos as an album
* Added job categories
* Show GPS location for photos
* Automatically email GEFLITST for new activities
* Various UI improvements
* Various bugfixes

---

### [v1.3](https://github.com/GEWIS/gewisweb/tree/v1.2.3) (2017-12-09)

* Completely redesigned homepage!
* Added an activity archive
* Company banners can now be shown on the homepage
* Automatically email GEFLITST for new activities
* Various UI improvements
* Various bugfixes

---

### [v1.2.3](https://github.com/GEWIS/gewisweb/tree/v1.2.3) (2017-04-26)

* Added a page for career related activities

---

### [v1.2.2](https://github.com/GEWIS/gewisweb/tree/v1.2.2) (2017-04-21)

* External participants can now subscribe to activities on their own
* Photos can now only be viewed by logged in members
* The list of activity participants can now be hidden for non-members
* The changelog is now displayed in the website admin
* Various bugfixes and UI improvements

---

### [v1.2.1](https://github.com/GEWIS/gewisweb/tree/v1.2.1) (2017-01-10)

* Various bugfixes

---

### [v1.2](https://github.com/GEWIS/gewisweb/tree/v1.2) (2017-01-09)

* External participants can now be subscribed to activites through the activity admin
* Images on committee/fraternity pages now look normal
* Activities can now be edited :tada: (#594)
* Improved the activity administrator interface (#642)
* Made the navigation on the members page less confusing (#676)
* Improved the activity list view (#685)
* Allow empty poll options to be deleted (#599)
* Add a contact name to companies (#654)
* Clarified the activity creation UI
* Improved the photo UI on the members page
* Emails are sent on the creation of polls and body information (#512)
* Various bugfixes and improvements (#700, #487, #506, #648, #529, #599, #683, #578, #610, #498)

---

### [v1.1](https://github.com/GEWIS/gewisweb/tree/v1.1) (2016-09-12)

* Many bugfixes and stability improvements

---

### [v1.0](https://github.com/GEWIS/gewisweb/tree/v1.0) (2016-02-06)

* Initial release, lots of great features

---

## GEWISDB

The releases of the GEWIS decision and membership database, up to the merge. Tags and links point at the archived
[GEWIS/gewisdb](https://github.com/GEWIS/gewisdb) repository.

### [v4.7.0](https://github.com/GEWIS/gewisdb/tree/v4.7.0) (2026-08-17)
* Introduce bulk renewal form for memberships
* Introduce attention overview for members
* Fix NGINX routing for CBC network migration
* Migration from TU/e usernames to student numbers
* Added CI pipeline for migration validity check
* Upgrade dependencies

### [v4.6.1](https://github.com/GEWIS/gewisdb/tree/v4.6.1) (2026-06-20)
* Switch to PHP 8.4
* Upgrade dependencies
* Introduce audit entries for mailing list changes
* Allow for storing future memberships: membership information is now stored in `membership` entity

### [v4.6.0](https://github.com/GEWIS/gewisdb/tree/v4.6.0) (2026-06-01)
* Allow for founding bodies with members that have >1 function on foundation
* Introduces Listmonk mailing list sync functionality (to replace Mailman)
* Allow changing study of Member
* Remove TU/e integration for verifying study status
* Development environment improvements: upgrade to Psalm 6, allow rootless docker

### [v4.5.2](https://github.com/GEWIS/gewisdb/tree/v4.5.2) (2026-05-12)

* Add Digital Innovation Officer, deprecate Community Development Officer

### [v4.5.1](https://github.com/GEWIS/gewisdb/tree/v4.5.1) (2026-05-06)

* Fix body generation when purpose is `null`

### [v4.5.0](https://github.com/GEWIS/gewisdb/tree/v4.5.0) (2026-05-05)

* Add option for certain bodies (currently voting committees) to have a purpose

### [v4.4.2](https://github.com/GEWIS/gewisdb/tree/v4.4.2) (2026-05-03)

* Updated dependencies
* Prevent warnings about missing home directory of `www-data` user in crond
* Change email template for graduate renewal to regular template

### [v4.4.1](https://github.com/GEWIS/gewisdb/tree/v4.4.1) (2026-03-09)

* Fix generation of financial budget/statement subdecisions

### [v4.4.0](https://github.com/GEWIS/gewisdb/tree/v4.4.0) (2026-02-15)

* Internal changes to class setups
* Build/CI changes for stability and more complete testing
* Introduce API endpoints for functions (board/other bodies)
* Remove mailing list subscriptions when deleting member (fix)
* Introduce time limit for mailman sync locking mechanism to bypass intermittent failures

### [v4.3.6](https://github.com/GEWIS/gewisdb/tree/v4.3.6) (2025-10-09)

* Internal orm changes

### [v4.3.5](https://github.com/GEWIS/gewisdb/tree/v4.3.5) (2025-10-08)

* Ordering of body name in various lookups/overviews

### [v4.3.4](https://github.com/GEWIS/gewisdb/tree/v4.3.4) (2025-09-01)

* Change wording of failed payment emails to avoid confusion
* Key decisions can be >1 year in line with change to key policy

### [v4.3.3](https://github.com/GEWIS/gewisdb/tree/v4.3.3) (2025-08-18)

* Allow more (legal) house numbers
* Remove subscription fee payment amount from email

### [v4.3.2](https://github.com/GEWIS/gewisdb/tree/v4.3.2) (2025-08-10)

* Performance improvement for mailman sync when verifying members

### [v4.3.1](https://github.com/GEWIS/gewisdb/tree/v4.3.1) (2025-08-08)

* Update for new membership fee
* Explain mailing lists more clearly on join page after changes in v4.3.0

### [v4.3.0](https://github.com/GEWIS/gewisdb/tree/v4.3.0) (2025-08-07)

* Mailman API integration for synchronisation of mailing list memberships
* Improved Docker images and build process

### [v4.2.1](https://github.com/GEIWS/gewisdb/tree/v4.2.1) (2025-07-02)

* Fix wrong error message being displayed when deleting annulling decision
* Fix generation of body regulation subdecision

### [v4.2.0](https://github.com/GEIWS/gewisdb/tree/v4.2.0) (2025-06-29)

* Added foundation decision for GMM voting committees
* Added new Community Development Officer board function
* Fix body regulation using wrong field for abbreviation
* Fix member count on homepage
* Fix only pausing sync if a decision was saved

### [v4.1.1](https://github.com/GEIWS/gewisdb/tree/v4.1.1) (2025-06-04)

* Fix decision statutory content on export

### [v4.1.0](https://github.com/GEIWS/gewisdb/tree/v4.1.0) (2025-05-22)

* Added new public URL for graduate status renewal (and future features)
* Fix generating decisions for annulment
* Fix proxy IP ranges due to university WAF

### [v4.0.1](https://github.com/GEIWS/gewisdb/tree/v4.0.1) (2025-04-30)

* Fix legacy board installation function for Education position
* Fix showing created decision in application language

### [v4.0.0](https://github.com/GEIWS/gewisdb/tree/v4.0.0) (2025-04-23)

* Added migrations
* Removed (board) installation function configuration
* Fix house numer regex still being too restrictive

### [v3.2.0](https://github.com/GEWIS/gewisdb/tree/v3.2.0) (2024-10-18)

* Added validity checks for TU/e usernames
* Fix house number regex being too restrictive
* Updated dependencies

### [v3.1.0](https://github.com/GEWIS/gewisdb/tree/v3.1.0) (2024-09-01)

* Update Stripe API
* Fix bodies not clickable due to incorrect templating
* Fix extra spaces being allowed in many data fields

### [v3.0.4](https://github.com/GEWIS/gewisdb/tree/v3.0.4) (2024-08-31)

* Fix keyholder decisions expiring one day too early

### [v3.0.3](https://github.com/GEWIS/gewisdb/tree/v3.0.3) (2024-08-24)

* Changed GEWISWEB account registration URL
* Fix inconsistency in API response

### [v3.0.2](https://github.com/GEWIS/gewisdb/tree/v3.0.2) (2024-08-19)

* Fix missing information in checkout status notice for deferred payments

### [v3.0.1](https://github.com/GEWIS/gewisdb/tree/v3.0.1) (2024-08-18)

* Improved API return states
* Fix hardcoding names in e-mails
* Fix URLs for GEWIS' regulations

### [v3.0.0](https://github.com/GEWIS/gewisdb/tree/v3.0.0) (2024-07-10)

* API changes to health endpoint
* Added "proper" alternative content for `Other` subdecision
* Added English translations
* Added `Reappointment` subdecision for installations in bodies
* Added `deleted` flag to members to ensure they are filtered from any checks
* Added `key_grant` and `key_withdraw` subdecisions
* Added birth date API functionality & email permissions
* Added button to allow decisions to be copied directly
* Added cronjobs to prepare for deployment
* Added functionality for searching for meetings.
* Added membership type to API and details for `/members` endpoint
* Added missing concurrency check to unit test action
* Added non-official translations for all decisions
* Added option for "Other" type of change introduced in the PR
* Added body regulation decision
* Added reproducible builds by building through GitHub actions
* Added selectable postal regions to prevent people from using different formats for their address
* Added template for pull requests
* Added validation for birth date in enrolment form
* Allow KCC to have body regulations
* Allow navigation back to meeting after deleting decision
* Also require sorting of .pot files
* Changed `AV` to `ALV`, including the taskforce and committee bodies
* Changed `SubDecision` `number` property to `sequence`
* Changed audit committee abbreviation to KCC
* Changed how renewal works for existing external members
* Changed translation compilation to multi-stage building process
* Check against `expiration` instead of `membershipEndsOn`
* Clarification in payment email
* Clarify what will happen to existing body membership during graduate renewal
* Count expired members/graduates separately
* Database query improvements
* Dependencies 2022-12
* Disable enrollment form
* Disable registration for GEWIS through join.gewis.nl in July
* Don't show historic body installations for simple members
* Enforce version constraints for development environment
* Ensure correct timezone for all Docker containers
* Extra guarantees on member approval and database-constraint update
* Feature/minutes decision
* Filter member search in decisions
* Fix GH-291, member must be able to keep own email
* Fix GH-360, first week of new year
* Fix TU/e-username lookup route not working
* Fix XSS in decision content
* Fix `$member` being `null` or already a `Member`
* Fix `Checker` being unable to send e-mails
* Fix `REMOTE_ADDR` not being actual remote addr behind reverse proxy
* Fix `membershipEndsOn` not updating when making `Member` `external`
* Fix approving members with formerly failed checkout
* Fix being unable to delete `Organ` `SubDecision`s
* Fix bug that prevented approving memberships
* Fix closing h4 tag for prospective member
* Fix e-mails not being sent when headers contain unicode
* Fix handling of expired but recovered checkout sessions
* Fix member enrolment form and related problems
* Fix missing parentheses
* Fix not creating third or later `CheckoutSession` after recovery
* Fix query exports
* Fix redirect for Stripe
* Fix removal query to find fully expired Checkout Sessions
* Fix restarting Checkout Sessions and handling of events after paying
* Fix several UI issues
* Fix some issues with boards and their decisions
* Fix sorting of installations on install form
* Fix spelling of Romania
* Fix successful and failed payment ordering
* Fix typo PHP-FPM config
* Fix typos in board member release codes
* Generate a `Message-Id` for e-mails
* Grammar graduate renewal
* Handle manual approval of prospective members and potential refunds
* Hidden members
* Implement API for getting data from other systems
* Implement API principal management
* Implement LDAP authentication
* Implement active members & body membership API endpoints
* Implement audit logs for renewal
* Implement dynamic configuration service
* Implement graduate member renewal
* Implement member notes
* Improve subscribe form and update translation file structure
* Improved e-mail address filtering
* Inactive member body members and fixes to installation/discharge UX
* Integrate TU/e data into manual check & membership approval proccess
* Integrated Stripe payment flow for enrolment form
* Invalidate renewal link on membership update
* Language binary files no longer in repo
* Make `SubDecision` hash collision proof
* Make member name clickable in body overview
* Make membership type changes retroactive again
* Mark API token as sensitive to prevent it from appearing in logs
* Member updates from external sources
* Members that became active today are also active
* More and better typing
* Move any `Member` association to `SubDecision` itself
* Move body related forms to single tab and Added inverted subtabs
* Move to unified GEWISPHP Coding Standards
* PHP8 Constructor Promotion
* Reduce chance on invalid direct debits
* Registration confirmation GEWIS mailings template
* Remove audit entries when clearing member and improve flash messenger messages
* Remove deprecated properties for CLI commands
* Rename `Destroy` and `Reckoning` sub-decisions
* Send welcome email after membership approval
* Show commit in UI
* Signal through the API that modifications are being made
* Split membership checks
* Split unpaid and paid members on index page
* Switch to Alpine based images
* Switch to `actions/checkout@v3`
* Unable to delete `Foundation` installation
* Update Docker registry
* Update `doctrine/orm` to `v2.14.0` and remove patch for `Enum`s in association mapping
* Update dependencies
* Update dependencies and fix language switching enrolment form
* Update graduate renewal e-mail templates with new secretary
* Update member welcome email
* Update studies on registration page
* Update translations and fix `translate-helper`
* Updated dependencies
* Upgrade to PHP 8.2.0
* Upgrade to PHP 8.3.2
* Use meeting date for comparisons on key granting and withdrawal
* Various API fixes
* [API] Multiple extensions member typing fix GH-385
* [WIP] Upgrade to PHP 8.1 and Laminas Framework
* feat: do not show deleted members in API

### [v2.0.0](https://github.com/GEWIS/gewisdb/tree/v2.0.0) (2022-07-01)

* Dockerized gewisdb similar to the Dockerization approach of gewisweb
* Added prospective Github workflows for phpunit, phpcs, phpstan, psalm, and docs
