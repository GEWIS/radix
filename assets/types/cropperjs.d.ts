// The declarations cropperjs publishes import the @cropper/* packages by their npm paths, which do not resolve here.
declare module 'cropperjs' {
    export interface CropperImage extends HTMLElement {
        $ready(): Promise<HTMLImageElement>;
        $center(size?: 'contain' | 'cover'): this;
    }

    export interface CropperSelection extends HTMLElement {
        $change(x: number, y: number, width?: number, height?: number): this;
    }

    export interface CropperOptions {
        container?: Element | string;
        template?: string;
    }

    export default class Cropper {
        constructor(element: HTMLImageElement | HTMLCanvasElement | string, options?: CropperOptions);

        getCropperImage(): CropperImage | null;

        getCropperSelection(): CropperSelection | null;

        destroy(): this;
    }
}
