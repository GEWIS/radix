import type PhotoSwipeLightbox from 'photoswipe/lightbox';
import type { PhotoSwipeKeydownEvent } from 'photoswipe/lightbox';

interface MemberTag {
    id: number;
    lidnr: number;
    fullName: string;
    x: number | null;
    y: number | null;
    canRemove: boolean;
}

interface BodyTag {
    id: number;
    bodyId: number;
    name: string;
    abbr: string;
    x: number | null;
    y: number | null;
    canRemove: boolean;
}

interface Exif {
    artist: string | null;
    camera: string | null;
    dateTime: string;
    flash: boolean | null;
    focalLength: number | null;
    shutterSpeed: string | null;
    aperture: string | null;
    iso: number | null;
    latitude: number | null;
    longitude: number | null;
}

interface Details {
    memberTags: MemberTag[];
    bodyTags: BodyTag[];
    canTag: boolean;
    canVote: boolean;
    voted: boolean;
    recentVote: boolean;
    taggedSelf: boolean;
    photoOfTheWeek: string | null;
    exif: Exif;
}

interface Body {
    id: number;
    abbr: string;
    name: string;
}

// A member or body picked from the tag search, before it is committed as a tag.
interface Candidate {
    type: 'member' | 'body';
    id: number;
    name: string;
    // Bodies display their abbreviation; the full name is shown as a hover title.
    title?: string;
}

interface ViewerConfig {
    // Each *Template has a placeholder (__PHOTO__, __TAG__ or __LIDNR__) replaced with the id.
    detailsUrlTemplate: string;
    tagUrlTemplate: string;
    tagRemoveUrlTemplate: string;
    voteUrlTemplate: string;
    profileUrlTemplate: string;
    memberSearchUrl: string;
    bodiesUrl: string;
    memberUrlTemplate: string;
    iconSpriteUrl: string;
    labels: Record<string, string>;
}

/**
 * A Font Awesome sprite reference wrapped in PhotoSwipe's own `.pswp__icn` SVG (via `isCustomSVG`), so PhotoSwipe
 * positions and centres it exactly like its built-in zoom and close buttons.
 */
export function spriteIcon(spriteUrl: string, name: string): { isCustomSVG: true; inner: string } {
    // PhotoSwipe wraps this in a 32x32 viewBox. Font Awesome glyphs fill their own viewBox edge to edge, so inset the
    // <use> to a 20-unit box centred in the 32 (padding 6), matching the visual size of the built-in zoom/close icons.
    return {
        isCustomSVG: true,
        inner: `<use href="${spriteUrl}#${name}" x="6" y="6" width="20" height="20"></use>`,
    };
}

/**
 * The panel's structure is built once; only the tag list and button states are updated per slide. That keeps the
 * search field alive across photos, so a member can be tagged in one photo after another without re-focusing it.
 *
 * Every action posts to the backend and re-reads the details, so the panel always reflects the server's state.
 */
export class ViewerInteractions {
    private static readonly exifIcons: Record<string, string> = {
        artist: 'fa-user',
        camera: 'fa-camera',
        dateTime: 'fa-calendar-day',
        flash: 'fa-bolt',
        focalLength: 'fa-ruler-horizontal',
        shutterSpeed: 'fa-stopwatch',
        aperture: 'fa-circle-notch',
        iso: 'fa-film',
        coordinates: 'fa-location-dot',
    };

    // Above this many tags the list collapses behind a count by default, so it does not cover the photo.
    private static readonly tagCollapseThreshold = 6;

    private details: Details | null = null;
    private bodies: Body[] | null = null;
    // Details keyed by photo id, so a photo already visited (or prefetched as a neighbour) renders instantly on swipe.
    private readonly detailsCache = new Map<number, Details>();

    private potwBadge: HTMLElement | null = null;
    private title: HTMLButtonElement | null = null;
    private list: HTMLElement | null = null;
    private form: HTMLElement | null = null;
    private memberTab: HTMLElement | null = null;
    private bodyTab: HTMLElement | null = null;
    private searchInput: HTMLInputElement | null = null;
    private suggestions: HTMLElement | null = null;
    private suggestionRows: HTMLButtonElement[] = [];
    private activeSuggestion = -1;
    private pendingRow: HTMLElement | null = null;
    // The candidate picked from the suggestions but not yet committed (awaiting a Tag or Place action).
    private activeType: 'member' | 'body' = 'member';
    private pending: Candidate | null = null;
    // Whether the collapsible tag list is expanded; a photo with many tags starts collapsed
    // so the chips do not cover it.
    private tagsExpanded = false;

    private voteButton: HTMLElement | null = null;
    private profileButton: HTMLElement | null = null;
    private metadataPanel: HTMLElement | null = null;

    // The overlay that contains the point markers. It fills the PhotoSwipe root; each marker is positioned in pixels
    // from the on-screen image rect (the zoom container itself is zero-sized), and repositioned on zoom/pan/resize.
    private markersLayer: HTMLElement | null = null;
    private readonly onViewerResize = (): void => this.positionMarkers();
    // While placing, the next click on the photo records a normalised point; the next tag added is pinned there.
    private placing = false;
    private pendingPosition: { x: number; y: number } | null = null;
    private placingOverlay: HTMLElement | null = null;
    private placingCursor: HTMLElement | null = null;
    private placingPoint: { x: number; y: number } | null = null;

    constructor(
        private readonly lightbox: PhotoSwipeLightbox,
        private readonly config: ViewerConfig,
    ) {
        this.lightbox.on('uiRegister', (): void => this.registerElements());
        this.lightbox.on('change', (): void => {
            // A new photo starts with the tag list collapsed again; renderPanel re-decides based on the tag count.
            this.tagsExpanded = false;
            void this.refresh();
        });
        // PhotoSwipe handles 'z' and every arrow, and ignores a keydown prevented inside this hook, so the tag panel
        // can intercept the ones it needs.
        this.lightbox.on('keydown', (event: PhotoSwipeKeydownEvent): void => {
            const key = event.originalEvent.key;

            if (this.placing) {
                if ('Enter' === key || 'Escape' === key || key.startsWith('Arrow')) {
                    event.preventDefault();
                }

                return;
            }

            const focused = document.activeElement;

            if (focused === this.memberTab || focused === this.bodyTab) {
                if ('ArrowLeft' === key || 'ArrowRight' === key) {
                    event.preventDefault();
                }

                return;
            }

            const search = this.searchInput;
            if (null !== search && focused === search) {
                // Left and right only once the field has a value, so an empty one still navigates the album.
                if (
                    'z' === key
                    || 'Enter' === key
                    || 'Escape' === key
                    || 'ArrowUp' === key
                    || 'ArrowDown' === key
                    || ('' !== search.value && ('ArrowLeft' === key || 'ArrowRight' === key))
                ) {
                    event.preventDefault();
                }

                return;
            }

            const original = event.originalEvent;
            if (original.ctrlKey || original.altKey || original.metaKey || original.shiftKey) {
                return;
            }

            if (this.runShortcut(key)) {
                event.preventDefault();
                // The DOM event as well as PhotoSwipe's, or the letter that focused the tag field is typed into it.
                original.preventDefault();
            }
        });
        this.lightbox.on('close', (): void => {
            // Closing the viewer mid-placement must not leave the capture overlay on the page, and the markers layer
            // and its resize listener are dropped so the next open starts clean.
            this.stopPlacing();
            window.removeEventListener('resize', this.onViewerResize);
            this.markersLayer?.remove();
            this.markersLayer = null;
        });
    }

    /**
     * One letter each for what the toolbar offers, so a photo can be worked through without reaching for the mouse.
     * A button that is hidden or disabled has nothing to do, so its shortcut returns false.
     */
    private runShortcut(key: string): boolean {
        if ('t' === key) {
            if (null === this.searchInput || true === this.form?.hidden) {
                return false;
            }

            this.searchInput.focus();

            return true;
        }

        const names: Record<string, string> = {
            v: 'vote-button',
            i: 'info-button',
            s: 'share-button',
            d: 'download-button',
            o: 'album-button',
        };

        const name = names[key];
        if (undefined === name) {
            return false;
        }

        const button = this.lightbox.pswp?.element?.querySelector(`.pswp__button--${name}`);
        if (!(button instanceof HTMLElement) || button.hidden || button.hasAttribute('disabled')) {
            return false;
        }

        button.click();

        return true;
    }

    private label(key: string): string {
        return this.config.labels[key] ?? key;
    }

    private currentPid(): number | null {
        const pid = this.lightbox.pswp?.currSlide?.data?.pid;

        return 'number' === typeof pid ? pid : null;
    }

    private registerElements(): void {
        const pswp = this.lightbox.pswp;
        if (undefined === pswp) {
            return;
        }

        const ui = pswp.ui;

        // Reposition the point markers whenever the image moves (zoom/pan) or the window resizes.
        pswp.on('zoomPanUpdate', (): void => this.positionMarkers());
        window.addEventListener('resize', this.onViewerResize);

        ui.registerElement({
            name: 'photo-tags',
            appendTo: 'root',
            onInit: (element: HTMLElement): void => this.buildPanel(element),
        });

        // order 11 is between the built-in zoom and the share button.
        ui.registerElement({
            name: 'metadata-ui',
            appendTo: 'root',
            onInit: (element: HTMLElement): void => this.buildMetadataPanel(element),
        });

        ui.registerElement({
            name: 'photo-of-the-week',
            appendTo: 'root',
            // The photo-of-the-week badge is on its own in the bottom-right corner,
            // outside the bottom-centre tag panel.
            onInit: (element: HTMLElement): void => {
                element.classList.add('pswp__photo-potw');
                element.hidden = true;
                element.innerHTML = '<span class="fa-solid fa-star"></span><span class="pswp__photo-potw-text"></span>';
                this.potwBadge = element;
            },
        });

        ui.registerElement({
            name: 'info-button',
            order: 11,
            isButton: true,
            tagName: 'button',
            title: this.label('information'),
            html: spriteIcon(this.config.iconSpriteUrl, 'circle-info'),
            onInit: (element: HTMLElement): void => {
                element.addEventListener('click', (): void => this.toggleMetadata());
            },
        });

        // Orders above the preloader (7) are placed right of its margin-right:auto; 8 is the first of that group
        // (ahead of album/zoom/info). vote registers before profile, so it sorts first on the shared order.
        ui.registerElement({
            name: 'vote-button',
            order: 8,
            isButton: true,
            tagName: 'button',
            html: spriteIcon(this.config.iconSpriteUrl, 'thumbs-up'),
            onInit: (element: HTMLElement): void => {
                this.voteButton = element;
                // The "you have not voted recently" reminder dot is drawn on top of the icon (the sprite icon
                // replaces the button's inner HTML, so the dot is appended rather than part of the markup).
                const dot = document.createElement('span');
                dot.className = 'pswp__vote-dot';
                element.appendChild(dot);
                element.addEventListener('click', (): void => void this.vote());
            },
        });

        ui.registerElement({
            name: 'profile-photo-button',
            order: 8,
            isButton: true,
            tagName: 'button',
            html: spriteIcon(this.config.iconSpriteUrl, 'image-portrait'),
            onInit: (element: HTMLElement): void => {
                this.profileButton = element;
                // Hidden until the details confirm the viewer is tagged, so it does not flash on open before the
                // first render.
                element.hidden = true;
                element.addEventListener('click', (): void => void this.setProfilePhoto());
            },
        });
    }

    private buildPanel(root: HTMLElement): void {
        root.classList.add('pswp__photo-tags');
        // Keep the wheel to the panel's own scrollable lists; otherwise it bubbles to PhotoSwipe and zooms the photo.
        root.addEventListener('wheel', (event: WheelEvent): void => event.stopPropagation());

        this.title = document.createElement('button');
        this.title.type = 'button';
        this.title.className = 'pswp__photo-tags-title';

        this.list = document.createElement('div');
        this.list.className = 'pswp__photo-tags-list';

        this.form = this.buildAddForm();

        root.append(this.title, this.list, this.form);
    }

    private buildMetadataPanel(root: HTMLElement): void {
        root.classList.add('pswp__photo-metadata');
        root.hidden = true;
        // As with the tag panel, a wheel over the metadata list must scroll it, not zoom the photo underneath.
        root.addEventListener('wheel', (event: WheelEvent): void => event.stopPropagation());
        this.metadataPanel = root;
    }

    private toggleMetadata(): void {
        if (null !== this.metadataPanel) {
            this.metadataPanel.hidden = !this.metadataPanel.hidden;
        }
    }

    private renderMetadata(exif: Exif): void {
        if (null === this.metadataPanel) {
            return;
        }

        const unknown = this.label('unknown');
        const flash = null === exif.flash ? unknown : this.label(exif.flash ? 'yes' : 'no');
        const coordinates =
            null === exif.latitude || null === exif.longitude
                ? unknown
                : `${exif.latitude}, ${exif.longitude}`;
        const rows: [string, string][] = [
            ['artist', exif.artist ?? unknown],
            ['camera', exif.camera ?? unknown],
            ['dateTime', exif.dateTime],
            ['flash', flash],
            ['focalLength', null === exif.focalLength ? unknown : `${exif.focalLength} mm`],
            ['shutterSpeed', exif.shutterSpeed ?? unknown],
            ['aperture', exif.aperture ?? unknown],
            ['iso', null === exif.iso ? unknown : String(exif.iso)],
            ['coordinates', coordinates],
        ];

        const table = document.createElement('table');
        table.className = 'pswp__photo-metadata-table';
        for (const [key, value] of rows) {
            const row = document.createElement('tr');
            const label = document.createElement('th');
            const icon = document.createElement('i');
            icon.className = `fa-solid ${ViewerInteractions.exifIcons[key] ?? 'fa-circle-info'} pswp__photo-metadata-icon`;
            const labelText = document.createElement('span');
            labelText.textContent = this.label(key);
            label.append(icon, labelText);
            const cell = document.createElement('td');
            cell.textContent = value;
            row.append(label, cell);
            table.appendChild(row);
        }

        this.metadataPanel.replaceChildren(table);
    }

    private buildAddForm(): HTMLElement {
        const form = document.createElement('div');
        form.className = 'pswp__photo-tag-add';

        const controls = document.createElement('div');
        controls.className = 'pswp__photo-tag-controls';

        const toggle = document.createElement('div');
        toggle.className = 'pswp__photo-tag-toggle';
        toggle.setAttribute('role', 'tablist');
        this.memberTab = this.typeTab('member', this.label('member'));
        this.bodyTab = this.typeTab('body', this.label('body'));
        toggle.append(this.memberTab, this.bodyTab);
        toggle.addEventListener('keydown', (event: KeyboardEvent): void => this.onToggleKeydown(event));
        this.selectType(this.activeType, false);

        const searchWrap = document.createElement('div');
        searchWrap.className = 'pswp__photo-tag-searchwrap';
        const searchIcon = document.createElement('i');
        searchIcon.className = 'fa-solid fa-magnifying-glass pswp__photo-tag-search-icon';
        this.searchInput = document.createElement('input');
        this.searchInput.type = 'search';
        this.searchInput.className = 'form-control form-control-sm pswp__photo-tag-search';
        this.searchInput.placeholder = this.label('searchMembers');
        this.searchInput.setAttribute('role', 'combobox');
        this.searchInput.setAttribute('aria-autocomplete', 'list');
        this.searchInput.setAttribute('aria-expanded', 'false');
        this.searchInput.setAttribute('aria-controls', 'pswp-tag-suggestions');
        this.searchInput.addEventListener('input', (): void => void this.search());
        this.searchInput.addEventListener('keydown', (event: KeyboardEvent): void => this.onSearchKeydown(event));
        this.suggestions = document.createElement('div');
        this.suggestions.className = 'pswp__photo-tag-suggestions';
        this.suggestions.id = 'pswp-tag-suggestions';
        this.suggestions.setAttribute('role', 'listbox');
        searchWrap.append(searchIcon, this.searchInput, this.suggestions);

        controls.append(toggle, searchWrap);

        // The picked member/body, awaiting a Tag or Place action. Filled by renderPending, hidden until then.
        this.pendingRow = document.createElement('div');
        this.pendingRow.className = 'pswp__photo-tag-pending';
        this.pendingRow.hidden = true;

        form.append(controls, this.pendingRow);

        return form;
    }

    private typeTab(
        type: 'member' | 'body',
        label: string,
    ): HTMLElement {
        const tab = document.createElement('button');
        tab.type = 'button';
        tab.className = 'pswp__photo-tag-toggle-btn';
        tab.textContent = label;
        tab.setAttribute('role', 'tab');
        tab.addEventListener('click', (): void => this.selectType(type));

        return tab;
    }

    private onToggleKeydown(event: KeyboardEvent): void {
        if ('ArrowLeft' !== event.key && 'ArrowRight' !== event.key) {
            return;
        }

        event.preventDefault();
        const type = 'member' === this.activeType ? 'body' : 'member';
        this.selectType(type, false);
        ('member' === type ? this.memberTab : this.bodyTab)?.focus();
    }

    private selectType(
        type: 'member' | 'body',
        focusSearch = true,
    ): void {
        this.activeType = type;

        for (const [tab, tabType] of [[this.memberTab, 'member'], [this.bodyTab, 'body']] as const) {
            const active = tabType === type;
            tab?.classList.toggle('active', active);
            tab?.setAttribute('aria-selected', active ? 'true' : 'false');
            // Roving, so Shift+Tab out of the field stops at the selected tab rather than at both.
            tab?.setAttribute('tabindex', active ? '0' : '-1');
        }

        if (null !== this.searchInput) {
            this.searchInput.value = '';
            this.searchInput.placeholder = this.label('member' === type ? 'searchMembers' : 'searchBodies');
            if (focusSearch) {
                this.searchInput.focus();
            }
        }

        this.clearSuggestions();
        this.clearPending();
        // Bodies are filtered client-side, so make sure they are loaded before the first search.
        if ('body' === type) {
            void this.loadBodies();
        }
    }

    private typeIcon(type: 'member' | 'body'): HTMLElement {
        return this.icon('member' === type ? 'fa-user' : 'fa-users');
    }

    private async refresh(): Promise<void> {
        const pid = this.currentPid();
        if (null === pid) {
            return;
        }

        // A new photo starts with no pending pick, no pending placement, placing off, and an empty search.
        this.stopPlacing();
        this.pendingPosition = null;
        this.pending = null;
        this.renderPending();
        if (null !== this.searchInput) {
            this.searchInput.value = '';
        }

        this.clearSuggestions();

        // Fetching from the server (not a cached or prefetched slide) shows a brief "loading" message instead of the
        // previous photo's tags or an empty state; stale markers are cleared until the new ones render.
        if (!this.detailsCache.has(pid)) {
            this.renderTagsLoading();
            this.markersLayer?.replaceChildren();
        }

        this.details = await this.loadDetails(pid);
        // The slide may have changed again while the request was in flight.
        if (pid !== this.currentPid()) {
            return;
        }

        if (null === this.details) {
            this.renderTagsError();

            return;
        }

        this.renderButtons(this.details);
        this.renderPanel(this.details);
        this.renderMarkers(this.details);
        this.renderMetadata(this.details.exif);

        // Warm the neighbours so the next swipe in either direction shows its tags without a round-trip.
        void this.prefetchNeighbours();
    }

    private async loadDetails(pid: number): Promise<Details | null> {
        const cached = this.detailsCache.get(pid);
        if (cached !== undefined) {
            return cached;
        }

        const details = await this.fetchJson<Details>(this.fill(this.config.detailsUrlTemplate, '__PHOTO__', pid));
        if (null !== details) {
            this.detailsCache.set(pid, details);
        }

        return details;
    }

    private async prefetchNeighbours(): Promise<void> {
        const pswp = this.lightbox.pswp;
        if (!pswp) {
            return;
        }

        for (const offset of [-1, 1]) {
            const data = pswp.getItemData?.(pswp.currIndex + offset);
            const pid = 'number' === typeof data?.pid ? data.pid : null;
            if (null !== pid && !this.detailsCache.has(pid)) {
                // Fire-and-forget: loadDetails caches the result for the eventual swipe.
                void this.loadDetails(pid);
            }
        }
    }

    // A mutating action changes the current photo's details, so drop its cache entry before re-reading.
    private invalidateCurrent(): void {
        const pid = this.currentPid();
        if (null !== pid) {
            this.detailsCache.delete(pid);
        }
    }

    private renderButtons(details: Details): void {
        if (null !== this.voteButton) {
            this.voteButton.hidden = !details.canVote && !details.voted;
            this.voteButton.classList.toggle('pswp__vote-button--voted', details.voted);
            this.voteButton.classList.toggle(
                'pswp__vote-button--nudge',
                details.canVote && !details.voted && !details.recentVote,
            );
            this.voteButton.title = details.voted ? this.label('voted') : this.label('vote');
        }

        if (null !== this.profileButton) {
            this.profileButton.hidden = !details.taggedSelf;
            this.profileButton.title = this.label('setProfilePhoto');
        }
    }

    private renderPanel(details: Details): void {
        if (null === this.title || null === this.list || null === this.form) {
            return;
        }

        if (null !== this.potwBadge) {
            const week = details.photoOfTheWeek;
            this.potwBadge.hidden = null === week;
            const text = this.potwBadge.querySelector('.pswp__photo-potw-text');
            if (null !== week && null !== text) {
                const [year, month, day] = week.split('-').map(Number);
                const iso = this.isoWeek(new Date(year, month - 1, day));
                text.replaceChildren(
                    this.textSpan(this.label('photoOfTheWeek'), 'pswp__photo-potw-title'),
                    this.textSpan(`${this.label('week')} ${iso.week}, ${iso.year}`, 'pswp__photo-potw-week'),
                );
            }
        }

        const chips = [
            ...details.memberTags.map((tag) => this.memberChip(tag)),
            ...details.bodyTags.map((tag) => this.bodyChip(tag)),
        ];
        this.list.replaceChildren(...chips);

        this.renderTagsHeader(details.memberTags.length + details.bodyTags.length);

        // Hide the add form when the viewer may not tag; keep it in the DOM so the search field survives slide changes.
        this.form.hidden = !details.canTag;
    }

    // A single header message (loading / error) with the tag list and badge cleared, so a slide change never flashes
    // the previous photo's tags or an empty "no tags" state.
    private renderTagsMessage(message: string): void {
        if (null === this.title || null === this.list) {
            return;
        }

        this.title.replaceChildren(document.createTextNode(message));
        this.title.classList.remove('pswp__photo-tags-title--toggle');
        this.title.disabled = true;
        this.title.onclick = null;
        this.list.hidden = true;
        this.list.replaceChildren();

        if (null !== this.potwBadge) {
            this.potwBadge.hidden = true;
        }
    }

    private renderTagsLoading(): void {
        this.renderTagsMessage(this.label('loadingTags'));
    }

    private renderTagsError(): void {
        this.renderTagsMessage(this.label('tagsError'));
        // The details did not load, so hide the tagging controls too.
        if (null !== this.form) {
            this.form.hidden = true;
        }
    }

    // Once a photo has more than a handful of tags the header doubles as a collapse toggle, with the list hidden by
    // default so the chips do not cover it. Placed tags still show as dots on the photo regardless.
    private renderTagsHeader(count: number): void {
        if (null === this.title || null === this.list) {
            return;
        }

        if (0 === count) {
            this.title.replaceChildren(document.createTextNode(this.label('noTags')));
            this.title.classList.remove('pswp__photo-tags-title--toggle');
            this.title.disabled = true;
            this.title.onclick = null;
            this.list.hidden = true;

            return;
        }

        const collapsible = count > ViewerInteractions.tagCollapseThreshold;
        const expanded = !collapsible || this.tagsExpanded;

        const label = document.createElement('span');
        label.textContent = `${this.label('inThisPhoto')} (${count})`;
        const children: Node[] = [label];

        if (collapsible) {
            const chevron = document.createElement('i');
            chevron.className = `fa-solid ${expanded ? 'fa-chevron-up' : 'fa-chevron-down'} pswp__photo-tags-chevron`;
            children.push(chevron);
        }

        this.title.replaceChildren(...children);
        this.title.classList.toggle('pswp__photo-tags-title--toggle', collapsible);
        this.title.disabled = !collapsible;
        this.title.setAttribute('aria-expanded', String(expanded));
        this.title.onclick = collapsible
            ? (): void => {
                this.tagsExpanded = !this.tagsExpanded;
                this.renderTagsHeader(count);
            }
            : null;

        this.list.hidden = !expanded;
    }

    private taggedBodyIds(): Set<number> {
        return new Set((this.details?.bodyTags ?? []).map((tag) => tag.bodyId));
    }

    private taggedLidnrs(): Set<number> {
        return new Set((this.details?.memberTags ?? []).map((tag) => tag.lidnr));
    }

    private memberChip(tag: MemberTag): HTMLElement {
        const chip = document.createElement('span');
        chip.className = 'pswp__photo-tag pswp__photo-tag--member';

        const link = document.createElement('a');
        link.href = this.fill(this.config.memberUrlTemplate, '__LIDNR__', tag.lidnr);
        link.textContent = tag.fullName;
        link.className = 'pswp__photo-tag-name';
        // A person icon marks this as a member tag, distinct from the group icon below.
        chip.append(this.icon('fa-user'), link);

        this.decorateChip(chip, tag);

        return chip;
    }

    private bodyChip(tag: BodyTag): HTMLElement {
        const chip = document.createElement('span');
        chip.className = 'pswp__photo-tag pswp__photo-tag--body';
        chip.title = tag.name;
        // A group icon marks this as a body tag; unlike a member tag it is plain text, not a link.
        chip.append(this.icon('fa-users'), this.textSpan(tag.abbr, 'pswp__photo-tag-name'));

        this.decorateChip(chip, tag);

        return chip;
    }

    private decorateChip(
        chip: HTMLElement,
        tag: MemberTag | BodyTag,
    ): void {
        if (null !== tag.x && null !== tag.y) {
            const placed = document.createElement('span');
            placed.className = 'pswp__photo-tag-placed';
            placed.title = this.label('placedOnPhoto');
            chip.append(placed);
        }

        if (tag.canRemove) {
            chip.append(this.removeButton(tag.id));
        }
    }

    private icon(name: string): HTMLElement {
        const icon = document.createElement('i');
        icon.className = `fa-solid ${name} pswp__photo-tag-icon`;

        return icon;
    }

    private textSpan(
        text: string,
        className: string,
    ): HTMLElement {
        const span = document.createElement('span');
        span.className = className;
        span.textContent = text;

        return span;
    }

    private removeButton(tagId: number): HTMLElement {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'pswp__photo-tag-remove';
        button.setAttribute('aria-label', this.label('removeTag'));
        button.innerHTML = '<span class="fa-solid fa-xmark"></span>';
        button.addEventListener('click', (): void => void this.removeTag(tagId));

        return button;
    }

    // Typing clears any pending pick so the two never disagree.
    private async search(): Promise<void> {
        if (null === this.searchInput || null === this.suggestions) {
            return;
        }

        this.clearPending();
        const type = this.activeType;
        const query = this.searchInput.value.trim();
        this.clearSuggestions();
        if (query.length < 2) {
            return;
        }

        let candidates: Candidate[];
        if ('member' === type) {
            candidates = await this.searchMembers(query);
        } else {
            await this.loadBodies();
            candidates = this.searchBodies(query);
        }

        // A newer keystroke or a type switch may have moved on while a member search was in flight.
        if (
            null === this.suggestions
            || type !== this.activeType
            || query !== this.searchInput?.value.trim()
        ) {
            return;
        }

        this.renderSuggestions(candidates);
    }

    private async searchMembers(query: string): Promise<Candidate[]> {
        const members = await this.fetchJson<{ lidnr: number; fullName: string }[]>(
            `${this.config.memberSearchUrl}?q=${encodeURIComponent(query)}`,
        ) ?? [];
        const tagged = this.taggedLidnrs();

        return members
            .filter((member) => !tagged.has(member.lidnr))
            .map((member) => ({
                type: 'member',
                id: member.lidnr,
                name: member.fullName,
            }));
    }

    private searchBodies(query: string): Candidate[] {
        const needle = query.toLowerCase();
        const tagged = this.taggedBodyIds();

        return (this.bodies ?? [])
            .filter((body) =>
                !tagged.has(body.id)
                && (body.name.toLowerCase().includes(needle) || body.abbr.toLowerCase().includes(needle)))
            .slice(0, 6)
            .map((body) => ({
                type: 'body',
                id: body.id,
                name: body.abbr,
                title: body.name,
            }));
    }

    private renderSuggestions(candidates: Candidate[]): void {
        if (null === this.suggestions) {
            return;
        }

        this.suggestionRows = candidates.map((candidate, index) => {
            const row = document.createElement('button');
            row.type = 'button';
            row.className = 'pswp__photo-tag-suggestion';
            row.id = `pswp-tag-suggestion-${index}`;
            row.setAttribute('role', 'option');
            row.title = candidate.title ?? '';
            row.append(
                this.typeIcon(candidate.type),
                this.textSpan(candidate.name, 'pswp__photo-tag-suggestion-name'),
            );
            row.addEventListener('click', (): void => this.setPending(candidate));

            return row;
        });

        this.suggestions.replaceChildren(...this.suggestionRows);
        this.searchInput?.setAttribute('aria-expanded', this.suggestionRows.length > 0 ? 'true' : 'false');
        this.highlightSuggestion(0 === this.suggestionRows.length ? -1 : 0);
    }

    private clearSuggestions(): void {
        this.suggestionRows = [];
        this.activeSuggestion = -1;
        this.suggestions?.replaceChildren();
        this.searchInput?.setAttribute('aria-expanded', 'false');
        this.searchInput?.removeAttribute('aria-activedescendant');
    }

    private highlightSuggestion(index: number): void {
        this.activeSuggestion = index;

        this.suggestionRows.forEach((row, position) => {
            const active = position === index;
            row.classList.toggle('is-active', active);
            row.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        const active = this.suggestionRows[index];
        if (undefined === active) {
            this.searchInput?.removeAttribute('aria-activedescendant');

            return;
        }

        this.searchInput?.setAttribute('aria-activedescendant', active.id);
        active.scrollIntoView({ block: 'nearest' });
    }

    private onSearchKeydown(event: KeyboardEvent): void {
        // The overlay is up and takes the arrows and Enter for itself, even though the field still has focus.
        if (this.placing) {
            return;
        }

        const count = this.suggestionRows.length;

        // Escape backs out one step at a time and never closes the viewer, which is what it would otherwise do while
        // the field has focus.
        if ('Escape' === event.key) {
            event.preventDefault();
            if (count > 0) {
                this.clearSuggestions();
            } else if (null !== this.pending) {
                this.clearPending();
            } else {
                this.searchInput?.blur();
            }

            return;
        }

        if ('ArrowDown' === event.key || 'ArrowUp' === event.key) {
            if (0 === count) {
                return;
            }

            event.preventDefault();
            const step = 'ArrowDown' === event.key ? 1 : -1;
            this.highlightSuggestion((this.activeSuggestion + step + count) % count);

            return;
        }

        if ('Enter' !== event.key) {
            return;
        }

        const active = this.suggestionRows[this.activeSuggestion];
        if (undefined !== active) {
            event.preventDefault();
            active.click();
            if (event.shiftKey) {
                this.placePending();
            }

            return;
        }

        if (null === this.pending) {
            return;
        }

        event.preventDefault();
        if (event.shiftKey) {
            this.placePending();

            return;
        }

        void this.tagPending();
    }

    private setPending(candidate: Candidate): void {
        this.pending = candidate;
        this.clearSuggestions();
        if (null !== this.searchInput) {
            this.searchInput.value = '';
        }

        this.renderPending();
    }

    private clearPending(): void {
        if (null === this.pending) {
            return;
        }

        this.pending = null;
        this.renderPending();
    }

    private renderPending(): void {
        if (null === this.pendingRow) {
            return;
        }

        if (null === this.pending) {
            this.pendingRow.replaceChildren();
            this.pendingRow.hidden = true;

            return;
        }

        const clear = document.createElement('button');
        clear.type = 'button';
        clear.className = 'pswp__photo-tag-pending-clear';
        clear.setAttribute('aria-label', this.label('cancel'));
        clear.innerHTML = '<span class="fa-solid fa-xmark"></span>';
        clear.addEventListener('click', (): void => this.clearPending());

        const tag = document.createElement('button');
        tag.type = 'button';
        tag.className = 'pswp__photo-tag-action pswp__photo-tag-action--tag';
        tag.textContent = this.label('tag');
        tag.addEventListener('click', (): void => void this.tagPending());

        const place = document.createElement('button');
        place.type = 'button';
        place.className = 'pswp__photo-tag-action pswp__photo-tag-action--place';
        place.innerHTML = '<span class="fa-solid fa-crosshairs"></span>';
        place.append(document.createTextNode(this.label('placeOnPhoto')));
        place.title = this.label('placeOnPhotoTitle');
        place.addEventListener('click', (): void => this.placePending());

        this.pendingRow.title = this.pending.title ?? '';
        this.pendingRow.replaceChildren(
            this.typeIcon(this.pending.type),
            this.textSpan(this.pending.name, 'pswp__photo-tag-pending-name'),
            clear,
            tag,
            place,
        );
        this.pendingRow.hidden = false;
    }

    private async tagPending(): Promise<void> {
        if (null === this.pending) {
            return;
        }

        const { type, id } = this.pending;
        this.pending = null;
        this.pendingPosition = null;
        this.renderPending();
        await this.addTag(type, id);
    }

    // Start placing the pending pick on a point of the photo; onPlaceClick commits it there.
    private placePending(): void {
        if (null === this.pending) {
            return;
        }

        this.startPlacing();
    }

    private async loadBodies(): Promise<Body[]> {
        if (null === this.bodies) {
            this.bodies = await this.fetchJson<Body[]>(this.config.bodiesUrl) ?? [];
        }

        return this.bodies;
    }

    private async addTag(
        type: 'member' | 'body',
        id: number,
    ): Promise<void> {
        const pid = this.currentPid();
        if (null === pid) {
            return;
        }

        const body: Record<string, string> = { type, id: String(id) };
        // A tag placed on the photo records its point; a plain add (no placement) tags the whole photo.
        if (null !== this.pendingPosition) {
            body.x = String(this.pendingPosition.x);
            body.y = String(this.pendingPosition.y);
        }

        this.pendingPosition = null;
        await this.post(this.fill(this.config.tagUrlTemplate, '__PHOTO__', pid), body);
        this.invalidateCurrent();
        await this.refresh();
    }

    private renderMarkers(details: Details): void {
        const layer = this.ensureMarkersLayer();
        if (null === layer) {
            return;
        }

        const markers: HTMLElement[] = [];
        for (const tag of details.memberTags) {
            if (null !== tag.x && null !== tag.y) {
                markers.push(this.marker(tag.x, tag.y, tag.fullName, 'member'));
            }
        }

        for (const tag of details.bodyTags) {
            if (null !== tag.x && null !== tag.y) {
                markers.push(this.marker(tag.x, tag.y, tag.abbr, 'body'));
            }
        }

        if (null !== this.pendingPosition) {
            markers.push(this.marker(this.pendingPosition.x, this.pendingPosition.y, this.label('newTag'), 'pending'));
        }

        layer.replaceChildren(...markers);
        this.positionMarkers();
    }

    // A single overlay that fills the PhotoSwipe root; markers are positioned inside it
    // in pixels (see positionMarkers).
    private ensureMarkersLayer(): HTMLElement | null {
        const root = this.lightbox.pswp?.element;
        if (!root) {
            return null;
        }

        if (null === this.markersLayer) {
            this.markersLayer = document.createElement('div');
            this.markersLayer.className = 'pswp__photo-markers';
            Object.assign(this.markersLayer.style, {
                position: 'absolute',
                top: '0',
                left: '0',
                width: '100%',
                height: '100%',
                pointerEvents: 'none',
                zIndex: '5',
            });
        }

        if (this.markersLayer.parentElement !== root) {
            root.appendChild(this.markersLayer);
        }

        return this.markersLayer;
    }

    // Place every marker at its normalised point over the current on-screen image rect, in pixels relative to the root.
    private positionMarkers(): void {
        if (null === this.markersLayer) {
            return;
        }

        const image = this.imageRect();
        const root = this.lightbox.pswp?.element?.getBoundingClientRect();
        if (null === image || undefined === root) {
            return;
        }

        for (const marker of Array.from(this.markersLayer.children)) {
            if (!(marker instanceof HTMLElement)) {
                continue;
            }

            const x = Number(marker.dataset.x);
            const y = Number(marker.dataset.y);
            marker.style.left = `${image.left - root.left + x * image.width}px`;
            marker.style.top = `${image.top - root.top + y * image.height}px`;
        }
    }

    // The current image's on-screen rectangle (reflecting zoom and pan). PhotoSwipe's zoom container is zero-sized with
    // the <img> absolutely positioned inside it, so we read the actual <img> from the DOM rather than the slide model
    // (whose content.element is not reliably the displayed image).
    private imageRect(): DOMRect | null {
        const slide = this.lightbox.pswp?.currSlide;
        const image = slide?.container?.querySelector?.('img')
            ?? slide?.holderElement?.querySelector?.('img');

        if (image instanceof HTMLElement) {
            const rect = image.getBoundingClientRect();
            if (rect.width > 0 && rect.height > 0) {
                return rect;
            }
        }

        return null;
    }

    private marker(
        x: number,
        y: number,
        label: string,
        kind: 'member' | 'body' | 'pending',
    ): HTMLElement {
        const pending = 'pending' === kind;

        const marker = document.createElement('span');
        marker.className = `pswp__photo-marker pswp__photo-marker--${kind}`;
        marker.dataset.x = String(x);
        marker.dataset.y = String(y);
        Object.assign(marker.style, {
            position: 'absolute',
            width: '16px',
            height: '16px',
            marginLeft: '-8px',
            marginTop: '-8px',
            borderRadius: '50%',
            border: '2px solid #fff',
            boxShadow: '0 0 0 1px rgba(0, 0, 0, 0.45)',
            // One neutral, translucent marker for every tag type; the white border and dark halo keep it legible on
            // any background, so members and bodies are not distinguished by colour.
            background: 'rgba(255, 255, 255, 0.5)',
            // Existing tags are faint and brighten on hover/tap; the one being placed stays prominent.
            opacity: pending ? '0.95' : '0.45',
            cursor: pending ? 'default' : 'pointer',
            pointerEvents: pending ? 'none' : 'auto',
            transition: 'opacity 0.15s ease-in-out',
        });

        if (pending) {
            return marker;
        }

        // A name label above the dot, revealed on hover (desktop) or tap (mobile), so it is clear who/what is tagged.
        const name = document.createElement('span');
        name.textContent = label;
        Object.assign(name.style, {
            position: 'absolute',
            bottom: '150%',
            left: '50%',
            transform: 'translateX(-50%)',
            display: 'none',
            padding: '0.15rem 0.5rem',
            whiteSpace: 'nowrap',
            fontSize: '0.8rem',
            color: '#fff',
            background: 'rgba(0, 0, 0, 0.8)',
            borderRadius: '0.25rem',
            pointerEvents: 'none',
        });
        marker.append(name);

        const show = (): void => {
            marker.style.opacity = '1';
            name.style.display = 'block';
        };
        const hide = (): void => {
            if ('true' !== marker.dataset.pinned) {
                marker.style.opacity = '0.45';
                name.style.display = 'none';
            }
        };

        marker.addEventListener('mouseenter', show);
        marker.addEventListener('mouseleave', hide);
        // Swallow the pointer/click so a tap on the dot reveals its label instead of toggling PhotoSwipe's UI or zoom.
        const swallow = (event: Event): void => event.stopPropagation();
        marker.addEventListener('pointerdown', swallow);
        marker.addEventListener('pointerup', swallow);
        marker.addEventListener('click', (event: MouseEvent): void => {
            event.stopPropagation();
            const pinned = 'true' === marker.dataset.pinned;
            marker.dataset.pinned = pinned ? 'false' : 'true';
            if (pinned) {
                hide();
            } else {
                show();
            }
        });

        return marker;
    }

    private startPlacing(): void {
        this.placing = true;
        this.pendingPosition = null;

        // A full-viewport overlay OUTSIDE PhotoSwipe's DOM captures the placement click, so PhotoSwipe never sees it as
        // a tap/drag (which would zoom, pan, toggle its UI or close). The critical styles are set inline so it works
        // even before the stylesheet loads; PhotoSwipe's root is at z-index 100000, so this must be above it. Escape
        // cancels.
        if (null === this.placingOverlay) {
            this.placingOverlay = document.createElement('div');
            this.placingOverlay.className = 'pswp__photo-place-overlay';
            Object.assign(this.placingOverlay.style, {
                position: 'fixed',
                top: '0',
                left: '0',
                width: '100%',
                height: '100%',
                zIndex: '100001',
                cursor: 'crosshair',
                background: 'rgba(0, 0, 0, 0.2)',
            });

            // A top bar with the instruction and a Cancel control, so placing can be abandoned
            // on touch too (no Escape).
            const hint = document.createElement('div');
            hint.className = 'pswp__photo-place-hint';
            Object.assign(hint.style, {
                position: 'absolute',
                top: '16px',
                left: '50%',
                transform: 'translateX(-50%)',
                display: 'flex',
                alignItems: 'center',
                gap: '0.75rem',
                padding: '0.4rem 0.5rem 0.4rem 0.9rem',
                color: '#fff',
                fontSize: '0.875rem',
                background: 'rgba(0, 0, 0, 0.75)',
                borderRadius: '0.35rem',
            });

            const hintText = document.createElement('span');
            Object.assign(hintText.style, { display: 'flex', flexDirection: 'column', gap: '0.1rem' });
            const hintClick = document.createElement('span');
            hintClick.textContent = this.label('placeHint');
            const hintKeys = document.createElement('span');
            hintKeys.textContent = this.label('placeKeyHint');
            Object.assign(hintKeys.style, { fontSize: '0.8em', opacity: '0.75' });
            hintText.append(hintClick, hintKeys);

            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.textContent = this.label('cancel');
            Object.assign(cancel.style, {
                padding: '0.15rem 0.6rem',
                color: '#fff',
                background: 'rgba(255, 255, 255, 0.2)',
                border: '1px solid rgba(255, 255, 255, 0.4)',
                borderRadius: '0.25rem',
                cursor: 'pointer',
            });
            // Stop the cancel tap from reaching the overlay (which would place a tag); just abandon placing.
            cancel.addEventListener('click', (event: MouseEvent): void => {
                event.stopPropagation();
                this.stopPlacing();
            });

            this.placingCursor = document.createElement('span');
            this.placingCursor.className = 'pswp__photo-place-cursor';
            Object.assign(this.placingCursor.style, {
                position: 'fixed',
                width: '18px',
                height: '18px',
                marginLeft: '-9px',
                marginTop: '-9px',
                borderRadius: '50%',
                border: '2px solid #fff',
                boxShadow: '0 0 0 1px rgba(0, 0, 0, 0.45)',
                background: 'rgba(255, 255, 255, 0.5)',
                pointerEvents: 'none',
            });
            this.placingCursor.hidden = true;

            hint.append(hintText, cancel);
            this.placingOverlay.append(hint, this.placingCursor);

            // pointerdown/up are swallowed too, so a drag that starts on the overlay never reaches a gesture handler.
            const swallow = (event: Event): void => event.stopPropagation();
            this.placingOverlay.addEventListener('pointerdown', swallow);
            this.placingOverlay.addEventListener('pointerup', swallow);
            this.placingOverlay.addEventListener('click', (event: MouseEvent): void => this.onPlaceClick(event));
        }

        document.body.appendChild(this.placingOverlay);
        document.addEventListener('keydown', this.onPlacingKeydown);
    }

    private stopPlacing(): void {
        this.placing = false;
        this.placingPoint = null;
        this.placingOverlay?.remove();
        document.removeEventListener('keydown', this.onPlacingKeydown);
    }

    private readonly onPlacingKeydown = (event: KeyboardEvent): void => {
        if ('Escape' === event.key) {
            event.stopPropagation();
            this.stopPlacing();

            return;
        }

        if ('Enter' === event.key) {
            if (null === this.placingPoint) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            this.commitPlacement(this.placingPoint);

            return;
        }

        const step = this.placingStep(event.key);
        if (null === step) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const from = this.placingPoint ?? { x: 0.5, y: 0.5 };
        const distance = event.shiftKey ? 0.05 : 0.005;
        this.movePlacingCursor({
            x: this.clamp(from.x + (step.x * distance)),
            y: this.clamp(from.y + (step.y * distance)),
        });
    };

    private placingStep(key: string): { x: number; y: number } | null {
        switch (key) {
            case 'ArrowLeft':
                return { x: -1, y: 0 };
            case 'ArrowRight':
                return { x: 1, y: 0 };
            case 'ArrowUp':
                return { x: 0, y: -1 };
            case 'ArrowDown':
                return { x: 0, y: 1 };
            default:
                return null;
        }
    }

    private movePlacingCursor(point: { x: number; y: number }): void {
        this.placingPoint = point;

        const rect = this.imageRect();
        if (null === rect || null === this.placingCursor) {
            return;
        }

        this.placingCursor.hidden = false;
        this.placingCursor.style.left = `${rect.left + (point.x * rect.width)}px`;
        this.placingCursor.style.top = `${rect.top + (point.y * rect.height)}px`;
    }

    private commitPlacement(point: { x: number; y: number }): void {
        if (null === this.pending) {
            this.stopPlacing();

            return;
        }

        this.pendingPosition = point;
        this.stopPlacing();

        const { type, id } = this.pending;
        this.pending = null;
        this.renderPending();
        void this.addTag(type, id);
    }

    private onPlaceClick(event: MouseEvent): void {
        event.preventDefault();
        event.stopPropagation();

        const rect = this.imageRect();
        if (null === rect || null === this.pending) {
            this.stopPlacing();

            return;
        }

        // Normalise the click against the on-screen image rect, which reflects the current zoom and pan.
        this.commitPlacement({
            x: this.clamp((event.clientX - rect.left) / rect.width),
            y: this.clamp((event.clientY - rect.top) / rect.height),
        });
    }

    private clamp(value: number): number {
        return Math.min(1, Math.max(0, value));
    }

    private isoWeek(date: Date): { week: number; year: number } {
        const d = new Date(Date.UTC(date.getFullYear(), date.getMonth(), date.getDate()));
        // Shift to the Thursday of this ISO week, which fixes both the week number and the week-year.
        d.setUTCDate(d.getUTCDate() + 4 - (d.getUTCDay() || 7));
        const yearStart = new Date(Date.UTC(d.getUTCFullYear(), 0, 1));
        const week = Math.ceil(((d.getTime() - yearStart.getTime()) / 86_400_000 + 1) / 7);

        return {
            week,
            year: d.getUTCFullYear(),
        };
    }

    private async removeTag(tagId: number): Promise<void> {
        await this.post(this.fill(this.config.tagRemoveUrlTemplate, '__TAG__', tagId));
        this.invalidateCurrent();
        await this.refresh();
    }

    private async vote(): Promise<void> {
        const pid = this.currentPid();
        if (null === pid) {
            return;
        }

        await this.post(this.fill(this.config.voteUrlTemplate, '__PHOTO__', pid));
        this.invalidateCurrent();
        await this.refresh();
    }

    private async setProfilePhoto(): Promise<void> {
        const pid = this.currentPid();
        if (null === pid) {
            return;
        }

        await this.post(this.fill(this.config.profileUrlTemplate, '__PHOTO__', pid));
    }

    private fill(
        template: string,
        placeholder: string,
        id: number,
    ): string {
        return template.replace(placeholder, String(id));
    }

    private async fetchJson<T>(url: string): Promise<T | null> {
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });

            return response.ok ? await response.json() as T : null;
        } catch {
            return null;
        }
    }

    private async post(
        url: string,
        body: Record<string, string> = {},
    ): Promise<void> {
        try {
            await fetch(url, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: new URLSearchParams(body),
            });
        } catch {
            // A failed action leaves the panel as it was; the next refresh reconciles with the server.
        }
    }
}
