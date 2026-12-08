<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\DocTextExtractor;
use App\Service\DocxTextExtractor;
use App\Service\OllamaLicenceExtractor;
use App\Service\PdfPageRenderer;
use App\Service\UnreadableDocumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

class OllamaLicenceExtractorTest extends TestCase
{
    /** @var list<string> */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testRequiresAModel(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OLLAMA_MODEL');
        new OllamaLicenceExtractor('', ' ', 30, new DocxTextExtractor(), new PdfPageRenderer());
    }

    public function testEndpointTrimsSlashAndDefaultsToLocalhost(): void
    {
        $this->assertSame('http://localhost:11434/api/chat', $this->extractor('')->endpoint());
        $this->assertSame('http://gpu-box:11434/api/chat', $this->extractor('http://gpu-box:11434/')->endpoint());
    }

    public function testDocxIsSentAsTextWithSchemaAndThinkingOff(): void
    {
        $payload = $this->extractor()->buildPayload($this->docx('0881/26/R LCS/VEN/4315/2024'));

        $this->assertSame('qwen3.5:4b', $payload['model']);
        $this->assertFalse($payload['stream']);
        $this->assertFalse($payload['think']);
        $this->assertSame(OllamaLicenceExtractor::RESPONSE_SCHEMA, $payload['format']);
        $this->assertSame(['temperature' => 0, 'num_ctx' => 8192], $payload['options']);
        $this->assertSame(['role' => 'system', 'content' => OllamaLicenceExtractor::SYSTEM_PROMPT], $payload['messages'][0]);

        $user = $payload['messages'][1];
        $this->assertSame('user', $user['role']);
        $this->assertStringContainsString("Document text:\n0881/26/R LCS/VEN/4315/2024", $user['content']);
        $this->assertArrayNotHasKey('images', $user);
    }

    public function testSchemaRequiresEveryFieldAndLimitsExclusionCodes(): void
    {
        $item = OllamaLicenceExtractor::RESPONSE_SCHEMA['properties']['records']['items'];

        $this->assertSame(OllamaLicenceExtractor::FIELDS, $item['required']);
        $this->assertSame(['CP', 'SAT', 'GPSVT', 'RCT'], $item['properties']['Exclusions']['items']['enum']);
    }

    public function testPdfPagesAreSentAsImages(): void
    {
        $renderer = new class extends PdfPageRenderer {
            public function text(string $path): string
            {
                return '';
            }

            public function render(string $path): array
            {
                return ['page-one', 'page-two'];
            }
        };
        $extractor = new OllamaLicenceExtractor('', 'qwen3.5:4b', 30, new DocxTextExtractor(), $renderer, true, 0);

        $payload = $extractor->buildPayload('/tmp/licence.pdf');

        $this->assertTrue($payload['think']);
        $this->assertSame(['temperature' => 0], $payload['options']);
        $this->assertSame(OllamaLicenceExtractor::USER_PROMPT, $payload['messages'][1]['content']);
        $this->assertSame([base64_encode('page-one'), base64_encode('page-two')], $payload['messages'][1]['images']);
    }

    public function testPdfWithATextLayerIsSentAsText(): void
    {
        $renderer = new class extends PdfPageRenderer {
            public function text(string $path): string
            {
                return '0881/26/R LCS/VEN/4315/2024';
            }

            public function render(string $path): array
            {
                throw new \LogicException('A text PDF must not be rendered');
            }
        };
        $extractor = new OllamaLicenceExtractor('', 'qwen3.5:4b', 30, new DocxTextExtractor(), $renderer);

        $user = $extractor->buildPayload('/tmp/licence.pdf')['messages'][1];

        $this->assertStringContainsString("Document text:\n0881/26/R LCS/VEN/4315/2024", $user['content']);
        $this->assertArrayNotHasKey('images', $user);
    }

    public function testDocIsSentAsText(): void
    {
        $doc = new class extends DocTextExtractor {
            public function extract(string $path): string
            {
                return '0889/26/R LCS/VEN/2576/2014';
            }
        };
        $extractor = new OllamaLicenceExtractor('', 'qwen3.5:4b', 30, new DocxTextExtractor(), new PdfPageRenderer(), false, 8192, $doc);

        $user = $extractor->buildPayload('/tmp/old.DOC')['messages'][1];

        $this->assertStringContainsString("Document text:\n0889/26/R LCS/VEN/2576/2014", $user['content']);
    }

    public function testScannedPdfRecordsAreFlagged(): void
    {
        $records = OllamaLicenceExtractor::checkAgainstText([['VLNumber' => '0881/26/R', 'Districts' => ['MATARA']]], null);

        $this->assertFalse($records[0]['DistrictsVerified']);
        $this->assertSame(['Read from page images (a scanned PDF): check every field'], $records[0]['Warnings']);
    }

    public function testEachLicenceInADocumentIsCheckedAgainstItsOwnText(): void
    {
        $text = "0881/26/R LCS/VEN/4315/2024\nSAMARA\n30.09.2026\n"
            . "SALE OF WIRED AND WIRELESS COMMUNICATION APPARATUS EXCLUDING SATELLITE RECEIVERS AT UNDER MENTIONED PREMISES.\n"
            . "NO. 1, MAIN STREET, BELIATTA.\n13.10.2026\n"
            . "0882/26/N LCS/VEN/12/2024\nFUTURE\n03.10.2026\n"
            . "SALE OF WIRELESS COMMUNICATION APPARATUS AT UNDER MENTIONED PREMISES.\n"
            . "NO. 9, HIGH STREET, KANDY.\n13.10.2026";
        $model = ['Wired' => true, 'Wireless' => true, 'Exclusions' => [], 'EffectiveDate' => '13/10/2026', 'Districts' => ['X']];

        $records = OllamaLicenceExtractor::checkAgainstText([
            ['VLNumber' => '0881/26/R', 'Addresses' => ['NO. 1, MAIN STREET, BELIATTA.']] + $model,
            ['VLNumber' => '0882/26/N', 'Addresses' => ['NO. 9, HIGH STREET, KANDY.']] + $model,
            ['VLNumber' => '0999/26/R', 'Addresses' => ['NO. 3, LAKE ROAD, GALLE.']] + $model,
        ], $text);

        $this->assertSame(['30/09/2026', true, ['SAT'], ['HAMBANTOTA'], true], [
            $records[0]['EffectiveDate'], $records[0]['Wired'], $records[0]['Exclusions'], $records[0]['Districts'], $records[0]['DistrictsVerified'],
        ]);
        $this->assertSame(['03/10/2026', false, [], ['KANDY'], true], [
            $records[1]['EffectiveDate'], $records[1]['Wired'], $records[1]['Exclusions'], $records[1]['Districts'], $records[1]['DistrictsVerified'],
        ]);
        // Not in the text: the model's answers stay, flagged
        $this->assertSame(['X'], $records[2]['Districts']);
        $this->assertFalse($records[2]['DistrictsVerified']);
        $this->assertSame(['Could not find this licence on its own in the text: check the date, licence type and district'], $records[2]['Warnings']);
    }

    public function testRejectsUnsupportedFileType(): void
    {
        $this->expectException(UnreadableDocumentException::class);
        $this->expectExceptionMessage('Unsupported file type .txt');
        $this->extractor()->buildPayload('/tmp/file.txt');
    }

    public function testParsesWrappedRecords(): void
    {
        $records = [['VLNumber' => '0881/26/R', 'Addresses' => ['NO. 1, MATARA.']]];

        $this->assertSame($records, OllamaLicenceExtractor::parseResponse($this->body((string) json_encode(['records' => $records]))));
    }

    public function testParsesBareListOrSingleObject(): void
    {
        $this->assertSame([['VLNumber' => '1']], OllamaLicenceExtractor::parseResponse($this->body('[{"VLNumber":"1"}]')));
        $this->assertSame([['VLNumber' => '1']], OllamaLicenceExtractor::parseResponse($this->body('{"VLNumber":"1"}')));
        $this->assertSame([], OllamaLicenceExtractor::parseResponse($this->body('{"records":[]}')));
    }

    public function testUnparseableOutputReportsDoneReason(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('done_reason: length');
        OllamaLicenceExtractor::parseResponse((string) json_encode([
            'message' => ['role' => 'assistant', 'content' => '{"records": [{"VLNum'],
            'done_reason' => 'length',
        ]));
    }

    public function testInvalidResponseBodyThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Ollama returned invalid JSON.');
        OllamaLicenceExtractor::parseResponse('<html>');
    }

    public function testUnreachableServerExplainsWhatToCheck(): void
    {
        // Port 9 (discard) is closed on test machines, so the connection is refused at once
        $extractor = $this->extractor('http://127.0.0.1:9');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot reach Ollama at http://127.0.0.1:9');
        $extractor->extract($this->docx('0881/26/R'));
    }

    public function testUnrenderablePdfIsUnreadable(): void
    {
        $path = sys_get_temp_dir() . '/ollama_test_' . uniqid() . '.pdf';
        $this->files[] = $path;
        file_put_contents($path, 'not really a pdf');

        $this->expectException(UnreadableDocumentException::class);
        $this->extractor()->buildPayload($path);
    }

    private function extractor(string $baseUrl = ''): OllamaLicenceExtractor
    {
        return new OllamaLicenceExtractor($baseUrl, 'qwen3.5:4b', 5, new DocxTextExtractor(), new PdfPageRenderer());
    }

    private function body(string $content): string
    {
        return (string) json_encode([
            'model' => 'qwen3.5:4b',
            'message' => ['role' => 'assistant', 'content' => $content],
            'done' => true,
            'done_reason' => 'stop',
        ]);
    }

    private function docx(string $text): string
    {
        $path = sys_get_temp_dir() . '/ollama_test_' . uniqid() . '.docx';
        $this->files[] = $path;

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString(
            'word/document.xml',
            '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
            . '<w:p><w:r><w:t>' . htmlspecialchars($text) . '</w:t></w:r></w:p></w:body></w:document>'
        );
        $zip->close();

        return $path;
    }
}
