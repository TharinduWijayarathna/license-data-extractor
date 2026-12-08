<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Pulls the text out of an old Word 97-2003 .doc file with whichever
 * converter the machine has: textutil (built into macOS), LibreOffice or
 * antiword (Linux). Lines come back trimmed with blank lines removed, like
 * DocxTextExtractor's output.
 */
class DocTextExtractor
{
    /** @var array<string,list<string>> Converter => arguments ({file} is the document) */
    private const CONVERTERS = [
        'textutil' => ['-convert', 'txt', '-stdout', '{file}'],
        'soffice' => ['--headless', '--cat', '{file}'],
        'libreoffice' => ['--headless', '--cat', '{file}'],
        'antiword' => ['-w', '0', '{file}'],
    ];

    /** @var int */
    private $timeout;

    public function __construct(int $timeout = 60)
    {
        $this->timeout = $timeout;
    }

    /**
     * @throws UnreadableDocumentException When no converter is installed or none can read the file
     */
    public function extract(string $path): string
    {
        $tried = false;
        foreach (self::CONVERTERS as $binary => $arguments) {
            $executable = CommandRunner::find($binary);
            if ($executable === null) {
                continue;
            }
            $tried = true;
            $command = [$executable];
            foreach ($arguments as $argument) {
                $command[] = $argument === '{file}' ? $path : $argument;
            }

            $text = self::clean((string) CommandRunner::run($command, $this->timeout));
            if ($text !== '') {
                return $text;
            }
        }

        throw new UnreadableDocumentException($tried
            ? 'Could not read ' . basename($path) . ' as a Word 97-2003 document.'
            : 'Reading .doc files needs LibreOffice or antiword on this server. Save it as .docx instead, or install one.');
    }

    public static function clean(string $text): string
    {
        $text = (string) preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(str_replace("\f", '', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }
}
