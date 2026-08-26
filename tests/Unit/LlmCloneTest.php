<?php

declare(strict_types=1);

namespace Switon\Llm\Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Switon\Ai\Model;
use Switon\Llm\AbstractLlm;
use Switon\Llm\Http\Client;
use Switon\Llm\OpenAi;
use Switon\Llm\Tests\TestCase;
use Switon\Llm\Tests\Unit\Fixtures\StubHttpClient;

#[CoversClass(AbstractLlm::class)]
class LlmCloneTest extends TestCase
{
    public function testCloneCopiesModelAndHttpClient(): void
    {
        $http = new StubHttpClient();
        $catalog = $this->make(OpenAi::class, [
            'httpClient' => $http,
            'baseUrl' => 'https://example.test/v1',
            'apiKey' => 'sk-test',
            'model' => Model::of('openai/default', 'gpt-test', 128_000),
            'timeout' => 60,
        ]);

        $copy = clone $catalog;

        $this->assertNotSame($catalog, $copy);
        $this->assertNotSame($catalog->model(), $copy->model());
        $this->assertSame($catalog->model()->id, $copy->model()->id);
        $this->assertSame($catalog->model()->model, $copy->model()->model);

        $httpProp = new ReflectionProperty(AbstractLlm::class, 'httpClient');
        $this->assertNotSame($httpProp->getValue($catalog), $httpProp->getValue($copy));
        $this->assertSame($http, $httpProp->getValue($catalog));

        $copy->model()->description = 'mutated';
        $this->assertSame('', $catalog->model()->description);
    }

    public function testHttpClientCloneIsDistinctInstance(): void
    {
        $a = $this->make(Client::class);
        $b = clone $a;
        $this->assertNotSame($a, $b);
    }
}
