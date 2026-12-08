import type MarkdownEditorController from '../application/markdown_editor_controller.ts';
import ContentImageBrowserController from '../application/content_image_browser_controller.ts';

/**
 * The image browser of the career description editors. The shared controller has the upload, the listing and the
 * Mercure wiring; this subclass only names the editor outlet pictures are placed in.
 */
/* stimulusFetch: 'lazy' */
export default class extends ContentImageBrowserController {
    static outlets = ['markdown-editor'];

    declare readonly markdownEditorOutlets: MarkdownEditorController[];

    protected get editors(): MarkdownEditorController[]
    {
        return this.markdownEditorOutlets;
    }
}
