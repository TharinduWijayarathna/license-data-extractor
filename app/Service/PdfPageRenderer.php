<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Renders PDF pages to PNG images for a vision model, since Ollama cannot
 * read PDF files. Uses the Imagick extension, which needs Ghostscript
 * installed on the server to read PDFs.
 *
 * text() also reads a PDF's text layer with Ghostscript, so the fixed-wording
 * facts can be checked by rule. Scanned PDFs have no text layer.
 */
class PdfPageRenderer
{
    /** @var int Render resolution; 150 DPI keeps typed text legible for OCR */
    private $dpi;

    /** @var int Upper bound so a huge PDF cannot exhaust memory */
    private $maxPages;

    public function __construct(int $dpi = 150, int $maxPages = 20)
    {
        $this->dpi = $dpi;
        $this->maxPages = $maxPages;
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('imagick');
    }

    /**
     * The PDF's printed text in reading order, or '' for a scan (no text
     * layer) or when Ghostscript is not installed.
     */
    public function text(string $path): string
    {
        $gs = CommandRunner::find('gs');
        if ($gs === null || !is_readable($path)) {
            return '';
        }

        $output = CommandRunner::run([
            $gs, '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER', '-sDEVICE=txtwrite',
            '-dLastPage=' . $this->maxPages, '-sOutputFile=-', $path,
        ]);

        return DocTextExtractor::clean((string) $output);
    }

    /**
     * @return list<string> PNG bytes, one entry per page
     */
    public function render(string $path): array
    {
        if (!self::isAvailable()) {
            throw new UnreadableDocumentException('Reading PDFs needs the Imagick PHP extension and Ghostscript. Upload .docx instead, or install them.');
        }
        if (!is_readable($path)) {
            throw new UnreadableDocumentException('Cannot read ' . basename($path));
        }

        try {
            $document = new \Imagick();
            $document->setResolution($this->dpi, $this->dpi);
            $document->readImage($path);
        } catch (\ImagickException $e) {
            $message = $e->getMessage();
            $hint = stripos($message, 'ghostscript') !== false || str_contains($message, "'gs'")
                ? ' Is Ghostscript installed?'
                : '';
            throw new UnreadableDocumentException('Could not render ' . basename($path) . ' to images.' . $hint, 0, $e);
        }

        $pages = [];
        foreach ($document as $page) {
            if (count($pages) >= $this->maxPages) {
                break;
            }
            // Flatten onto white: transparent PDF backgrounds turn black otherwise
            $page->setImageBackgroundColor('white');
            $flat = $page->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);
            $flat->setImageFormat('png');
            $pages[] = $flat->getImageBlob();
        }
        $document->clear();

        if ($pages === []) {
            throw new UnreadableDocumentException('No pages found in ' . basename($path));
        }

        return $pages;
    }
}
