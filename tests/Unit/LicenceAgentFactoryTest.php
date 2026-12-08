<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\LicenceAgentFactory;
use App\Service\OllamaLicenceExtractor;
use App\Utils\Config;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class LicenceAgentFactoryTest extends TestCase
{
    public function testDefaultsToTheLocalQwenModel(): void
    {
        $config = new Config([]);

        $this->assertTrue(LicenceAgentFactory::isConfigured($config));
        $this->assertSame('qwen3.5:4b', LicenceAgentFactory::model($config));
        $this->assertSame('http://localhost:11434', LicenceAgentFactory::baseUrl($config));

        $extractor = LicenceAgentFactory::extractor($config);
        $this->assertInstanceOf(OllamaLicenceExtractor::class, $extractor);
        $this->assertSame('http://localhost:11434/api/chat', $extractor->endpoint());
    }

    public function testBlankModelIsNotConfigured(): void
    {
        $config = new Config(['ollama' => ['model' => '  ']]);

        $this->assertFalse(LicenceAgentFactory::isConfigured($config));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OLLAMA_MODEL');
        LicenceAgentFactory::extractor($config);
    }

    public function testBlankBaseUrlFallsBackToLocalhost(): void
    {
        $config = new Config(['ollama' => ['base_url' => '']]);

        $this->assertSame('http://localhost:11434', LicenceAgentFactory::baseUrl($config));
    }

    public function testEnvVariablesMapToOllamaSettings(): void
    {
        $config = new Config(Config::mergeEnv(['ollama' => ['model' => 'qwen3.5:4b']], [
            'OLLAMA_BASE_URL' => 'http://ollama.internal:11434/',
            'OLLAMA_MODEL' => 'qwen3.5:0.8b',
        ]));

        $this->assertSame('qwen3.5:0.8b', LicenceAgentFactory::model($config));
        $this->assertSame('http://ollama.internal:11434/api/chat', LicenceAgentFactory::extractor($config)->endpoint());
    }
}
