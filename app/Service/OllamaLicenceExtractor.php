<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Sends a licence document to a local Ollama model and returns the raw records.
 *
 * .docx and .doc files, and PDFs with a text layer, are sent as text. Ollama
 * cannot read PDF files, so a scanned PDF's pages are rendered to images
 * (PdfPageRenderer) for a vision model such as qwen3.5. Output is constrained
 * by a JSON schema (Ollama structured outputs) whose root is an object, so
 * records arrive as {"records": [...]}.
 *
 * When the document has text, the facts stated in fixed wording (exclusions,
 * effective date, addresses, districts) are then read from each licence's part
 * of the text by LicenceTextFacts, because a small model guesses at them.
 * Records that could not be checked that way carry a warning. Formatting rules
 * are applied afterwards by LicenceNormalizer.
 */
class OllamaLicenceExtractor implements LicenceExtractor
{
    public const DEFAULT_BASE_URL = 'http://localhost:11434';
    public const DEFAULT_MODEL = 'qwen3.5:4b';

    public const SYSTEM_PROMPT = <<<'PROMPT'
You are an ETL engine extracting Sri Lankan telecommunication vendor licence details.
A document may contain one or many licences (one per page or section): return one object per licence, scanning every page.
Copy values exactly as printed; do not add citations, footnotes or commentary.

Licences are usually typed onto a pre-printed form, so field labels are often missing. The typical order is:
  1. Licence number and file number on the first line (e.g. "0881/26/R    LCS/VEN/4315/2024")
  2. Licensee (company) name
  3. Effective date (e.g. "30.09.2026")
  4. Licensed activities, e.g. "SALE, ... OF WIRED AND WIRELESS COMMUNICATION APPARATUS ... EXCLUDING SATELLITE RECEIVERS, ..."
  5. One line per licensed premises address
  6. Issue / signature date at the end; this is NOT the effective date

- VLFileNumber: the file reference starting with LCS/ (e.g. LCS/VEN/4315/2024). May be labelled "FILE NO".
- VLNumber: the licence number shaped like 0881/26/R (may be labelled "LICENCE NO").
- CompanyName: the licensee name, copied exactly as printed. Never add words or brackets (such as (PVT)) that are not printed.
- Addresses: one entry per licensed premises, in document order, copied exactly. Keep numbering like "1." only if it is printed; never add it.
  Write "NO." with plain ASCII letters, never the Numero sign.
- EffectiveDate: the licence effective date (item 3 above, or labelled "EFFECTIVE DATE") as DD/MM/YYYY. Empty string if absent.
- ExpireDate: an expiry date only if the document prints one, as DD/MM/YYYY; otherwise empty string.
- Wired / Wireless: true if the licence covers wired (WD) / wireless (WL) telecommunication apparatus.
- Exclusions: codes only for apparatus listed after the word EXCLUDING: CP (cellular phones), SAT (satellite receivers),
  GPSVT (GPS vehicle tracking), RCT (remote control toys). Empty array if none.
- Districts: the Sri Lankan administrative district of each premises (e.g. Beliatta -> HAMBANTOTA,
  Pokunuwita -> KALUTARA, Nittambuwa -> GAMPAHA), in block capitals.
PROMPT;

    public const USER_PROMPT = 'Extract every licence record from this document.';

    /** @var list<string> Keys every raw record carries (see LicenceNormalizer) */
    public const FIELDS = [
        'VLFileNumber', 'VLNumber', 'CompanyName', 'Addresses', 'EffectiveDate',
        'ExpireDate', 'Wired', 'Wireless', 'Exclusions', 'Districts',
    ];

    /** @var array<string,mixed> JSON schema passed as Ollama's "format" */
    public const RESPONSE_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'records' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'VLFileNumber' => ['type' => 'string'],
                        'VLNumber' => ['type' => 'string'],
                        'CompanyName' => ['type' => 'string'],
                        'Addresses' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'EffectiveDate' => ['type' => 'string'],
                        'ExpireDate' => ['type' => 'string'],
                        'Wired' => ['type' => 'boolean'],
                        'Wireless' => ['type' => 'boolean'],
                        'Exclusions' => [
                            'type' => 'array',
                            'items' => ['type' => 'string', 'enum' => LicenceNormalizer::EXCLUSION_CODES],
                        ],
                        'Districts' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => self::FIELDS,
                ],
            ],
        ],
        'required' => ['records'],
    ];

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $model;

    /** @var int */
    private $timeout;

    /** @var DocxTextExtractor */
    private $docx;

    /** @var PdfPageRenderer */
    private $pdf;

    /** @var bool Let thinking models reason first (much slower; small models may loop) */
    private $think;

    /** @var int Context window in tokens (num_ctx); 0 = model default */
    private $contextLength;

    /** @var DocTextExtractor */
    private $doc;

    public function __construct(
        string $baseUrl,
        string $model,
        int $timeout,
        DocxTextExtractor $docx,
        PdfPageRenderer $pdf,
        bool $think = false,
        int $contextLength = 8192,
        ?DocTextExtractor $doc = null
    ) {
        if (trim($model) === '') {
            throw new RuntimeException('OLLAMA_MODEL is not set (see .env).');
        }

        $baseUrl = rtrim(trim($baseUrl), '/');
        $this->baseUrl = $baseUrl === '' ? self::DEFAULT_BASE_URL : $baseUrl;
        $this->model = $model;
        $this->timeout = $timeout;
        $this->docx = $docx;
        $this->pdf = $pdf;
        $this->think = $think;
        $this->contextLength = $contextLength;
        $this->doc = $doc ?? new DocTextExtractor();
    }

    public function extract(string $path): array
    {
        $document = $this->load($path);
        $records = self::parseResponse($this->post($this->payload($document)));

        return self::checkAgainstText($records, $document['text']);
    }

    /**
     * Override each record's fixed-wording facts with those read from its own
     * licence in the text, and flag records that could not be checked.
     *
     * @param array<int,array<string,mixed>> $records Raw records from the model
     * @return array<int,array<string,mixed>>
     */
    public static function checkAgainstText(array $records, ?string $text): array
    {
        // Districts are the model's guess until the text confirms them
        foreach ($records as $i => $record) {
            $records[$i]['DistrictsVerified'] = false;
        }

        if ($text === null) {
            foreach ($records as $i => $record) {
                $records[$i]['Warnings'] = ['Read from page images (a scanned PDF): check every field'];
            }
            return $records;
        }

        $sections = count($records) === 1 ? [$text] : LicenceTextFacts::sections($text);
        foreach ($records as $i => $record) {
            $section = count($records) === 1 ? $text : self::sectionOf($record, $sections);
            if ($section === null) {
                $records[$i]['Warnings'] = ['Could not find this licence on its own in the text: check the date, licence type and district'];
                continue;
            }
            $records[$i] = LicenceTextFacts::apply($record, $section);
        }

        return $records;
    }

    /**
     * The one section of the text that holds this record's licence number.
     *
     * @param array<string,mixed> $record
     * @param list<string> $sections
     */
    private static function sectionOf(array $record, array $sections): ?string
    {
        $number = is_string($record['VLNumber'] ?? null) ? LicenceNormalizer::cleanVlNumber($record['VLNumber']) : '';
        if ($number === '') {
            return null;
        }

        $matches = array_values(array_filter($sections, function (string $section) use ($number): bool {
            return preg_match('/(?<![\d\/])' . preg_quote($number, '/') . '(?![\w\/])/i', $section) === 1;
        }));

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function endpoint(): string
    {
        return $this->baseUrl . '/api/chat';
    }

    /**
     * @return array<string,mixed>
     */
    public function buildPayload(string $path): array
    {
        return $this->payload($this->load($path));
    }

    /**
     * The document as text (.docx, .doc, text PDFs) or page images (scanned PDFs).
     *
     * @return array{text:?string,images:list<string>}
     */
    private function load(string $path): array
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($extension === 'docx' || $extension === 'doc') {
            $text = $extension === 'docx' ? $this->docx->extract($path) : $this->doc->extract($path);
            if ($text === '') {
                throw new UnreadableDocumentException('No text found in ' . basename($path));
            }

            return ['text' => $text, 'images' => []];
        }

        if ($extension === 'pdf') {
            $text = $this->pdf->text($path);
            if ($text !== '') {
                return ['text' => $text, 'images' => []];
            }

            return ['text' => null, 'images' => $this->pdf->render($path)];
        }

        throw new UnreadableDocumentException("Unsupported file type .{$extension}");
    }

    /**
     * @param array{text:?string,images:list<string>} $document
     * @return array<string,mixed>
     */
    private function payload(array $document): array
    {
        $user = ['role' => 'user', 'content' => self::USER_PROMPT];
        if ($document['text'] !== null) {
            $user['content'] = "Document text:\n" . $document['text'] . "\n\n" . self::USER_PROMPT;
        } else {
            $user['images'] = array_map('base64_encode', $document['images']);
        }

        $options = ['temperature' => 0];
        if ($this->contextLength > 0) {
            $options['num_ctx'] = $this->contextLength;
        }

        return [
            'model' => $this->model,
            'stream' => false,
            'think' => $this->think,
            'format' => self::RESPONSE_SCHEMA,
            'options' => $options,
            'messages' => [
                ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                $user,
            ],
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public static function parseResponse(string $body): array
    {
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Ollama returned invalid JSON.');
        }

        $content = is_array($decoded['message'] ?? null) ? ($decoded['message']['content'] ?? null) : null;
        $parsed = is_string($content) ? json_decode($content, true) : null;
        if (!is_array($parsed)) {
            $reason = $decoded['done_reason'] ?? 'unknown';
            throw new RuntimeException('Could not parse Ollama output (done_reason: ' . (is_string($reason) ? $reason : 'unknown') . ').');
        }

        $records = array_key_exists('records', $parsed) ? $parsed['records'] : $parsed;
        if (!is_array($records)) {
            return [];
        }

        // Keep only record arrays; wrap a single object in a list
        if ($records !== [] && array_keys($records) !== range(0, count($records) - 1)) {
            $records = [$records];
        }

        return array_values(array_filter($records, 'is_array'));
    }

    /**
     * POST the payload. Failures are not retried here: the job queue retries
     * failed documents (licences.queue.max_attempts).
     *
     * @param array<string,mixed> $payload
     */
    private function post(array $payload): string
    {
        $ch = curl_init($this->endpoint());
        if ($ch === false) {
            throw new RuntimeException('Could not initialise cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        if (!is_string($body)) {
            throw new RuntimeException("Cannot reach Ollama at {$this->baseUrl} ({$error}). Is Ollama running?");
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Ollama request failed (HTTP {$status}): " . self::errorMessage($body));
        }

        return $body;
    }

    private static function errorMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) ? ($decoded['error'] ?? null) : null;

        return is_string($message) ? $message : substr($body, 0, 300);
    }
}
