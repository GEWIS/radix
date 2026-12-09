import type PageEditorController from './page_editor_controller.ts';
import ContentImageBrowserController from '../application/content_image_browser_controller.ts';

/**
 * The image browser of the page editor. The shared controller has the upload, the listing and the Mercure wiring;
 * this subclass only names the editor outlet pictures are placed in.
 */
/* stimulusFetch: 'lazy' */
export default class extends ContentImageBrowserController {
    static outlets = ['page-editor'];

    declare readonly pageEditorOutlets: PageEditorController[];

    protected get editors(): PageEditorController[]
    {
        return this.pageEditorOutlets;
    }
}
