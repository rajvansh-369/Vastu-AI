<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;

class OpenRouterService
{
    protected string $baseUrl;
    protected string $apiKey;
    protected string $model;

    public function __construct()
    {

        // dd(config('services.openrouter'));
        $this->baseUrl = rtrim(config('services.openrouter.url') ?? env('OPENROUTER_URL', 'https://api.openrouter.ai'), '/');
        $this->apiKey = config('services.openrouter.key') ?? env('OPENROUTER_API_KEY');
        $this->model = env('OPENROUTER_MODEL', 'openai/gpt-4o-mini');
    }

    /**
     * Send conversation history to OpenRouter and return decoded JSON body.
     * Throws RuntimeException on non-2xx.
     *
     * $messages expected as array of: [ ['role' => 'user'|'assistant'|'system', 'content' => '...'], ... ]
     */
    public function chat(array $messages): array
    {
        $payload = [
            'model' => $this->model,
            'messages' => $messages,
            // you can include temperature, max_tokens, etc. from env
        ];
        
        $response = Http::withToken($this->apiKey)
            ->timeout(60)
            ->post($this->baseUrl . '/v1/chat/completions', $payload);

        if (! $response->successful()) {
            throw new \RuntimeException('OpenRouter error: ' . $response->body());
        }

        return $response->json(); // direct decoded JSON matching your provided sample
    }
}
