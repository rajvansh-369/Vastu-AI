<?php

namespace App\Services;

use App\Models\Chat;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Throwable;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;

class ChatService
{
    protected OpenRouterService $openRouter;

    public function __construct(OpenRouterService $openRouter)
    {
        $this->openRouter = $openRouter;
    }

    public function createChat(UserContract $user, ?string $title = null): Chat
    {
        return Chat::create([
            'user_id' => $user->id,
            'title' => $title ?? 'Untitled chat',
            'last_message' => null,
        ]);
    }

    /**
     * Post a message to a chat synchronously and return both saved messages + raw response.
     *
     * @param UserContract $user
     * @param Chat $chat
     * @param array $payload  ['role'=>'user'|'system'|'assistant', 'text'=>..., 'image_url'=>...]
     *
     * @return array ['user_message'=>Message, 'assistant_message'=>Message, 'raw_response'=>array]
     *
     * @throws Throwable
     */
    public function postMessage(UserContract $user, Chat $chat, array $payload): array
    {
        // expected payload keys:
        // 'role' (user|system|assistant), 'text', 'image_url' (optional), 'raw_response' (array or JSON string) - sent from RN

        DB::beginTransaction();
        try {
            // 1) Save incoming (user) message
            $userMessage = Message::create([
                'chat_id'  => $chat->id,
                'user_id'  => $user->id ?? null,
                'role'     => $payload['role'] ?? 'user',
                'text'     => $payload['text'] ?? null,
                'image_url' => $payload['image_url'] ?? null,
            ]);

            // update chat preview
            $chat->update(['last_message' => $userMessage->text ?? $chat->last_message]);

            // 2) Normalize raw_response (if client sent JSON string, decode it)
            $rawResponse = $payload['raw_response'] ?? null;
            if (is_string($rawResponse) && $rawResponse !== '') {
                $decoded = json_decode($rawResponse, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $rawResponse = $decoded;
                } // else keep as string (but we expect array)
            }

            $assistantText = null;
            $metadata = null;

            if (is_array($rawResponse) && !empty($rawResponse)) {
                // 3) Extract assistant text robustly from choices[*].message.content
                $parts = [];
                if (!empty($rawResponse['choices']) && is_array($rawResponse['choices'])) {
                    foreach ($rawResponse['choices'] as $choice) {
                        // safety: navigate to message.content
                        $message = $choice['message'] ?? ($choice['message'] ?? null);
                        $content = null;

                        if (isset($choice['message']['content'])) {
                            $content = $choice['message']['content'];
                        } elseif (isset($choice['message']['text'])) {
                            $content = $choice['message']['text'];
                        } elseif (isset($choice['text'])) {
                            $content = $choice['text'];
                        }

                        if (is_array($content)) {
                            // content may be structured blocks -> extract text pieces
                            $joined = [];
                            foreach ($content as $c) {
                                if (is_string($c)) $joined[] = $c;
                                elseif (is_array($c) && isset($c['text'])) $joined[] = $c['text'];
                            }
                            $parts[] = trim(implode("\n", array_filter($joined)));
                        } elseif (is_string($content) && $content !== '') {
                            $parts[] = trim($content);
                        }
                    }
                }

                $assistantText = trim(implode("\n\n", array_filter($parts)));

                // 4) Build metadata convenience object
                $metadata = [
                    'provider'           => $rawResponse['provider'] ?? null,
                    'model'              => $rawResponse['model'] ?? null,
                    'object'             => $rawResponse['object'] ?? null,
                    'created'            => $rawResponse['created'] ?? null,
                    'system_fingerprint' => $rawResponse['system_fingerprint'] ?? null,
                    'usage'              => $rawResponse['usage'] ?? null,
                    // finish reason from first choice if present
                    'finish_reason'      => $rawResponse['choices'][0]['finish_reason']
                        ?? $rawResponse['choices'][0]['native_finish_reason']
                        ?? null,
                ];
            }

            // 5) Persist assistant message (only if raw_response present)
            $assistantMessage = null;
            if ($rawResponse) {
                $assistantMessage = Message::create([
                    'chat_id'      => $chat->id,
                    'user_id'      => null,
                    'role'         => 'assistant',
                    'text'         => $assistantText ?: null,
                    'raw_response' => is_array($rawResponse) ? $rawResponse : ['raw' => $rawResponse],
                    'metadata'     => $metadata,
                ]);

                // update chat preview
                $chat->update(['last_message' => $assistantMessage->text ?? $chat->last_message]);
            }

            DB::commit();

            return [
                'user_message' => $userMessage,
                'assistant_message' => $assistantMessage,
                'raw_response' => $rawResponse,
            ];
        } catch (Throwable $e) {
            DB::rollBack();
            \Log::error('ChatService::postMessage failed', [
                'err' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }
}
