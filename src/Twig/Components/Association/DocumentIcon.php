<?php

declare(strict_types=1);

namespace App\Twig\Components\Association;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

use function strrpos;
use function strtolower;
use function substr;

/**
 * The file-type icon shown next to a document. `filename` is the file name whose extension maps to the icon;
 * `extension` names the type directly for links that carry no file name. Extensions without a mapping fall back to
 * the generic file icon. `style` is the Font Awesome weight: `fas` for solid icons, `far` for the lighter regular one.
 */
#[AsTwigComponent(
    name: 'Association:DocumentIcon',
    template: 'components/Association/DocumentIcon.html.twig',
)]
final class DocumentIcon
{
    /**
     * Maps a lower-case file extension to its Font Awesome icon name, without style prefix.
     */
    private const array ICONS = [
        'pdf' => 'fa-file-pdf',
        'doc' => 'fa-file-word',
        'docx' => 'fa-file-word',
        'odt' => 'fa-file-word',
        'xls' => 'fa-file-excel',
        'xlsx' => 'fa-file-excel',
        'ods' => 'fa-file-excel',
        'csv' => 'fa-file-excel',
        'ppt' => 'fa-file-powerpoint',
        'pptx' => 'fa-file-powerpoint',
        'odp' => 'fa-file-powerpoint',
        'png' => 'fa-file-image',
        'jpg' => 'fa-file-image',
        'jpeg' => 'fa-file-image',
        'gif' => 'fa-file-image',
        'svg' => 'fa-file-image',
        'webp' => 'fa-file-image',
        'zip' => 'fa-file-zipper',
        'rar' => 'fa-file-zipper',
        '7z' => 'fa-file-zipper',
        'gz' => 'fa-file-zipper',
        'mp4' => 'fa-file-video',
        'mov' => 'fa-file-video',
        'mp3' => 'fa-file-audio',
        'wav' => 'fa-file-audio',
        'txt' => 'fa-file-lines',
        'md' => 'fa-file-lines',
    ];

    /** The file name whose extension maps to the icon, for example "minutes.pdf". */
    public string $filename = '';

    /** The extension to map when the file name carries none, for example "pdf". */
    public string $extension = '';

    /** The Font Awesome style prefix: "fas" for solid icons, "far" for the lighter regular style. */
    public string $style = 'far';

    /** The Font Awesome classes for this file: the style prefix and the icon the extension maps to. */
    public function iconClasses(): string
    {
        $dot = strrpos(
            $this->filename,
            '.',
        );
        $extension = false === $dot
            ? $this->extension
            : substr(
                $this->filename,
                $dot + 1,
            );

        return $this->style . ' ' . (self::ICONS[strtolower($extension)] ?? 'fa-file');
    }
}
