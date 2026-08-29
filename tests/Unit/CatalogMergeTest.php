<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Switon\Llm\Import\CatalogMerge;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;

#[CoversClass(CatalogMerge::class)]
class CatalogMergeTest extends TestCase
{
    public static function catalogFields(): array
    {
        return [
            'snake case' => [['base_url' => 'https://relay.example/v1/', 'api_key' => 'kept'], 'api_key', 'kept'],
            'mixed case' => [['baseUrl' => 'https://relay.example/v1/', 'api_key' => 'kept'], 'api_key', 'kept'],
            'fill empty key in place' => [['base_url' => 'https://relay.example/v1/', 'api_key' => ''], 'api_key', 'imported'],
            'camel case wins' => [[
                'baseUrl' => 'https://relay.example/v1/',
                'base_url' => 'https://other.example/v1',
                'apiKey' => 'kept',
                'api_key' => 'other',
            ], 'apiKey', 'kept'],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('catalogFields')]
    public function testMergeUsesTheConfiguredEndpointAndKeySpelling(array $fields, string $key, string $value): void
    {
        $merged = $this->container->get(CatalogMerge::class)->merge([
            'providers' => ['original' => $fields + ['models' => ['chat' => ['model' => 'chat']]]],
        ], [[
            'name' => 'relay',
            'class' => OpenAi::class,
            'baseUrl' => 'https://relay.example/v1',
            'apiKey' => 'imported',
            'models' => ['code'],
            'description' => 'Codex',
        ]]);

        $fields[$key] = $value;
        $fields['models'] = ['chat' => ['model' => 'chat'], 'code' => ['model' => 'code']];
        self::assertSame(['original' => $fields], $merged['document']['providers']);
        self::assertSame('https://relay.example/v1/', $merged['rows'][0]['baseUrl']);
    }

    public function testExistingKeyIsKeptAndNewModelIsAppended(): void
    {
        $merged = $this->container->get(CatalogMerge::class)->merge([
            'providers' => [
                'bigmodel' => [
                    'class' => OpenAi::class,
                    'apiKey' => 'sk-kept',
                    'baseUrl' => 'https://open.example/api/v1',
                    'models' => [
                        'glm' => ['model' => 'glm-5.3', 'image' => false],
                    ],
                ],
            ],
            'aliases' => ['main' => 'bigmodel/glm'],
        ], [[
            'name' => 'ZAI',
            'class' => OpenAi::class,
            'baseUrl' => 'https://open.example/api/v1',
            'apiKey' => 'sk-from-env',
            'models' => ['glm-5.4'],
            'description' => 'Codex',
            'windows' => ['glm-5.4' => 131072],
        ]]);

        $provider = $merged['document']['providers']['bigmodel'];
        $this->assertSame('sk-kept', $provider['apiKey']);
        $this->assertSame('glm-5.3', $provider['models']['glm']['model']);
        $this->assertFalse($provider['models']['glm']['image']);
        $this->assertArrayNotHasKey('window', $provider['models']['glm']);
        $this->assertSame('glm-5.4', $provider['models']['glm-5.4']['model']);
        $this->assertSame(131072, $provider['models']['glm-5.4']['window']);
        $this->assertSame(['main' => 'bigmodel/glm'], $merged['document']['aliases']);
        $this->assertSame('bigmodel', $merged['rows'][0]['name']);
    }
}
