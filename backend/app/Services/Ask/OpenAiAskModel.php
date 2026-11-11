<?php

namespace App\Services\Ask;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * OpenAI wording for Ask the Data (Chat Completions API over Laravel's HTTP client, no SDK).
 * Active when OPENAI_API_KEY is set (config services.openai.key).
 * Model: services.openai.model (OPENAI_MODEL).
 *
 * Any failure (network, rate limit, refusal, empty text) returns null and the rule-based answer
 * is used, so Ask the Data keeps working without the model.
 */
class OpenAiAskModel implements AskModel
{
    private const SYSTEM = <<<'TXT'
        You answer questions for an Amazon seller agency's analytics dashboard.
        You receive the user's question and a JSON object of figures that the dashboard has already
        computed from the client's stored data for the requested marketplaces and dates.
        Answer only from those figures. Never estimate, extrapolate or invent a number; if the
        figures do not answer the question, say what is missing and which question the dashboard can
        answer instead. Use the currency given. Keep it to two to four plain sentences, lead with the
        direct answer, and mention the date range. Changes are relative changes (0.05 = 5%).
        TXT;

    public function enabled(): bool
    {
        return (bool) config('services.openai.key');
    }

    public function name(): string
    {
        return (string) config('services.openai.model');
    }

    public function answer(string $question, array $grounding): ?string
    {
        if (! $this->enabled()) {
            return null;
        }
        try {
            $request = Http::withToken((string) config('services.openai.key'))
                ->acceptJson()
                ->timeout((int) config('services.openai.timeout', 30));
            if ($org = config('services.openai.organization')) {
                $request = $request->withHeaders(['OpenAI-Organization' => $org]);
            }

            $response = $request->post(rtrim((string) config('services.openai.base_url'), '/').'/chat/completions', [
                'model' => $this->name(),
                'messages' => [
                    ['role' => 'system', 'content' => self::SYSTEM],
                    ['role' => 'user', 'content' => "Question: {$question}\n\nFigures (JSON):\n".json_encode($grounding, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)],
                ],
            ]);

            if ($response->failed()) {
                Log::warning('Ask the Data: OpenAI call failed, using the rule-based answer', [
                    'status' => $response->status(),
                    'error' => $response->json('error.message'),
                ]);

                return null;
            }

            $message = $response->json('choices.0.message') ?? [];
            if (! empty($message['refusal'])) {
                return null;
            }
            $text = trim((string) ($message['content'] ?? ''));

            return $text !== '' ? $text : null;
        } catch (Throwable $e) {
            Log::warning('Ask the Data: OpenAI call failed, using the rule-based answer', ['error' => $e->getMessage()]);

            return null;
        }
    }
}
