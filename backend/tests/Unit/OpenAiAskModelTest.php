<?php

namespace Tests\Unit;

use App\Services\Ask\OpenAiAskModel;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAiAskModelTest extends TestCase
{
    private function model(?string $key = 'sk-test'): OpenAiAskModel
    {
        config(['services.openai.key' => $key, 'services.openai.model' => 'gpt-4.1-mini', 'services.openai.base_url' => 'https://api.openai.com/v1']);

        return new OpenAiAskModel;
    }

    public function test_it_is_disabled_without_a_key_and_never_calls_the_api(): void
    {
        Http::fake();
        $this->assertFalse($this->model(null)->enabled());
        $this->assertNull($this->model(null)->answer('sales?', []));
        Http::assertNothingSent();
    }

    public function test_it_sends_the_question_and_figures_and_returns_the_text(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => ' Sales were $1,000.00. ']]]])]);

        $answer = $this->model()->answer('sales in the US', ['metrics' => [['value' => 1000]]]);

        $this->assertSame('Sales were $1,000.00.', $answer);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://api.openai.com/v1/chat/completions'
            && $r->hasHeader('Authorization', 'Bearer sk-test')
            && $r['model'] === 'gpt-4.1-mini'
            && $r['messages'][0]['role'] === 'system'
            && str_contains($r['messages'][1]['content'], 'sales in the US')
            && str_contains($r['messages'][1]['content'], '1000'));
    }

    public function test_errors_and_refusals_fall_back_to_the_rule_based_answer(): void
    {
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push(['error' => ['message' => 'Invalid API key']], 401)
            ->push(['choices' => [['message' => ['content' => null, 'refusal' => 'I cannot help with that.']]]])
            ->push(['choices' => [['message' => ['content' => '   ']]]])]);

        $model = $this->model();
        $this->assertNull($model->answer('q', []));
        $this->assertNull($model->answer('q', []));
        $this->assertNull($model->answer('q', []));
    }
}
