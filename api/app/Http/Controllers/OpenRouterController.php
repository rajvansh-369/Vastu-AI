<?php

namespace App\Http\Controllers;


use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;

class OpenRouterController extends Controller
{
    public function chat(Request $request)
    {
        // Accept multipart/form-data or JSON. We'll parse messages JSON from a form field if present
        // Validate core fields (messages must be present as JSON array or native array)
        $validator = \Validator::make($request->all(), [
            'model' => 'nullable|string',
            // messages can be sent as a JSON string or as an array
            'messages' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid request', 'details' => $validator->errors()], 422);
        }

        // Normalize messages: if client sent JSON string, decode it
        $rawMessages = $request->input('messages');
        if (is_string($rawMessages)) {
            $decoded = json_decode($rawMessages, true);
            if ($decoded === null) {
                return response()->json(['error' => 'messages must be valid JSON when sent as string'], 422);
            }
            $messages = $decoded;
        } elseif (is_array($rawMessages)) {
            $messages = $rawMessages;
        } else {
            return response()->json(['error' => 'messages must be an array or JSON string'], 422);
        }

        // Validate shape of messages (role + content)
        foreach ($messages as $i => $m) {
            if (!is_array($m) || !isset($m['role']) || !isset($m['content'])) {
                return response()->json(['error' => "Each message must be an object with 'role' and 'content'. Problem at index {$i}."], 422);
            }
            if (!is_string($m['role']) || !is_string($m['content'])) {
                return response()->json(['error' => "Message 'role' and 'content' must be strings. Problem at index {$i}."], 422);
            }
        }

        // Validate uploaded files (if any). Allow common image mime types, limit size to e.g. 8MB each (adjust as needed)
        $uploaded = $request->files->all(); // returns associative array of UploadedFile or arrays
        $imageDataUris = []; // map fileKey => data-uri (string) or array of data-uris if multiple uploaded under same key

        foreach ($uploaded as $key => $fileOrFiles) {
            $files = is_array($fileOrFiles) ? $fileOrFiles : [$fileOrFiles];

            foreach ($files as $idx => $file) {
                if (!($file instanceof UploadedFile)) {
                    continue;
                }

                // Basic validation: is image and size limit
                $maxBytes = 8 * 1024 * 1024; // 8 MB - change if needed
                $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

                if ($file->getSize() > $maxBytes) {
                    return response()->json(['error' => "Uploaded file '{$key}' is too large. Max 8MB."], 422);
                }

                if (!in_array($file->getClientMimeType(), $allowedMimes)) {
                    return response()->json(['error' => "Uploaded file '{$key}' has unsupported mime type {$file->getClientMimeType()}."], 422);
                }

                // Read file as base64 and create data-uri
                try {
                    $contents = file_get_contents($file->getRealPath());
                    $b64 = base64_encode($contents);
                    $dataUri = "data:{$file->getClientMimeType()};base64,{$b64}";
                } catch (\Throwable $e) {
                    Log::error('Failed reading uploaded file', ['key' => $key, 'error' => $e->getMessage()]);
                    return response()->json(['error' => 'Failed to read uploaded file.'], 500);
                }

                // Optionally persist file to storage for auditing/debug (toggle by config('app.debug'))
                if (config('app.debug')) {
                    try {
                        $ext = $file->getClientOriginalExtension() ?: 'bin';
                        $filename = 'chat_uploads/' . now()->format('Ymd_His') . '_' . Str::random(8) . '.' . $ext;
                        Storage::disk('public')->put($filename, $contents);
                        // you may expose URL via Storage::disk('public')->url($filename) if desired
                    } catch (\Throwable $e) {
                        // don't fail the whole request on storage failure; just log
                        Log::warning('Failed storing uploaded file to disk', ['err' => $e->getMessage()]);
                    }
                }

                // store into map; if multiple files under same key, keep array
                if (!isset($imageDataUris[$key])) {
                    $imageDataUris[$key] = [];
                }
                $imageDataUris[$key][] = $dataUri;
            }
        }

        // Replace image tokens in messages' content:
        // token format in content: [image:<fileKey>] or [image:<fileKey>:0] to pick a specific index if multiple
        $processedMessages = [];
        foreach ($messages as $m) {
            $content = $m['content'];

            $content = preg_replace_callback('/\[image:([^\]:]+)(?::(\d+))?\]/', function ($matches) use ($imageDataUris) {
                // matches[1] = key, matches[2] = optional index
                $key = $matches[1];
                $index = isset($matches[2]) ? intval($matches[2]) : 0;

                if (!isset($imageDataUris[$key])) {
                    // If referenced file key not found, leave a note in content (or return error - here we mark)
                    return "[missing_image:{$key}]";
                }

                if (!isset($imageDataUris[$key][$index])) {
                    // requested index not present
                    return "[missing_image_index:{$key}:{$index}]";
                }

                // Return the data URI inline
                return $imageDataUris[$key][$index];
            }, $content);

            // Build processed message
            $processedMessages[] = [
                'role' => $m['role'],
                'content' => $content,
            ];
        }

        $payload = [
            'model' => $request->input('model', 'openai/gpt-4o-mini'),
            'messages' => $processedMessages,
        ];

        if (config('app.debug')) {
            // Avoid logging secrets, but payload here contains data URIs; log lengths only
            Log::debug('OpenRouter payload prepared', [
                'model' => $payload['model'],
                'messages_count' => count($payload['messages']),
                'has_images' => !empty($imageDataUris),
            ]);
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Bearer ' . env('OPENROUTER_API_KEY'),
                'Content-Type' => 'application/json',
            ])->withBody(json_encode($payload), 'application/json')
                ->post(env('OPENROUTER_API_URL'));

            if (! $response->successful()) {
                Log::error('OpenRouter upstream error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return response()->json([
                    'error' => 'OpenRouter returned an error',
                    'details' => $response->json(),
                ], 502);
            }

            return response()->json($response->json());
        } catch (\Throwable $e) {
            Log::error('OpenRouter request failed', ['message' => $e->getMessage()]);
            return response()->json(['error' => 'Server error contacting OpenRouter'], 500);
        }
    }
}
