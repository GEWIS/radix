// Only the PhotoSwipe surface used by the photo gallery and its interactions layer is declared here.
declare module 'photoswipe' {
    export interface PhotoSwipeSlideData {
        pid?: number;
        [key: string]: unknown;
    }

    export interface PhotoSwipeSlide {
        data?: PhotoSwipeSlideData;
        container?: HTMLElement | null;
        holderElement?: HTMLElement | null;
    }

    export interface PhotoSwipeSVGData {
        isCustomSVG: boolean;
        inner: string;
        outlineID?: string;
    }

    export interface PhotoSwipeUIElement<ElementType extends HTMLElement = HTMLElement> {
        name: string;
        order?: number;
        isButton?: boolean;
        tagName?: keyof HTMLElementTagNameMap;
        appendTo?: 'bar' | 'wrapper' | 'root';
        title?: string;
        html?: string | PhotoSwipeSVGData;
        onInit?: (element: ElementType) => void;
        onClick?: (event: MouseEvent, element: ElementType) => void;
    }

    export interface PhotoSwipeUI {
        registerElement<ElementType extends HTMLElement = HTMLElement>(element: PhotoSwipeUIElement<ElementType>): void;
    }

    export default class PhotoSwipe {
        currIndex: number;
        currSlide?: PhotoSwipeSlide;
        element?: HTMLElement;
        ui: PhotoSwipeUI;
        on(type: string, listener: () => void): void;
        goTo(index: number): void;
        close(): void;
        getItemData(index: number): PhotoSwipeSlideData | undefined;
    }
}

declare module 'photoswipe/lightbox' {
    import type PhotoSwipe from 'photoswipe';

    export interface PhotoSwipeKeydownEvent {
        originalEvent: KeyboardEvent;
        preventDefault(): void;
    }

    export default class PhotoSwipeLightbox {
        pswp?: PhotoSwipe;
        constructor(options: Record<string, unknown>);
        init(): void;
        destroy(): void;
        loadAndOpen(index: number): void;
        on(type: 'keydown', listener: (event: PhotoSwipeKeydownEvent) => void): void;
        on(type: string, listener: () => void): void;
    }
}
