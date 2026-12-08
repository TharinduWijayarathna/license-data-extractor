<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\CommandRunner;
use App\Service\DocTextExtractor;
use App\Service\UnreadableDocumentException;
use PHPUnit\Framework\TestCase;

class DocTextExtractorTest extends TestCase
{
    /** @var list<string> */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    public function testCleanTrimsLinesAndDropsBlankOnes(): void
    {
        $this->assertSame(
            "0889/26/R    LCS/VEN/2576/2014\nSECURATEC SOLUTIONS (PVT) LTD\n06.10.2026",
            DocTextExtractor::clean("\xEF\xBB\xBF\n\n   0889/26/R    LCS/VEN/2576/2014  \r\n\n\fSECURATEC SOLUTIONS (PVT) LTD\n\n      06.10.2026\n")
        );
    }

    public function testReadsAWord97Document(): void
    {
        $textutil = CommandRunner::find('textutil');
        if ($textutil === null) {
            $this->markTestSkipped('textutil (macOS) is needed to create a .doc fixture');
        }
        $source = sys_get_temp_dir() . '/doc_test_' . uniqid() . '.txt';
        $doc = substr($source, 0, -4) . '.doc';
        $this->files = [$source, $doc];
        file_put_contents($source, "0889/26/R\tLCS/VEN/2576/2014\n\nSECURATEC SOLUTIONS (PVT) LTD\n");
        CommandRunner::run([$textutil, '-convert', 'doc', '-output', $doc, $source]);

        $this->assertSame("0889/26/R\tLCS/VEN/2576/2014\nSECURATEC SOLUTIONS (PVT) LTD", (new DocTextExtractor())->extract($doc));
    }

    public function testUnreadableFileIsReported(): void
    {
        $path = sys_get_temp_dir() . '/doc_test_' . uniqid() . '.doc';
        $this->files[] = $path;
        file_put_contents($path, '');

        $this->expectException(UnreadableDocumentException::class);
        (new DocTextExtractor())->extract($path);
    }
}
