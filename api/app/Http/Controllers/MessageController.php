<?php
namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Chat;
use App\Services\ChatService;

class MessageController extends Controller
{
    protected ChatService $chatService;
    public function __construct(ChatService $chatService){ $this->chatService = $chatService; }

    public function index(Request $r, Chat $chat) {
        if ($chat->user_id !== $r->user()->id) abort(403);
        $messages = $chat->messages()->orderBy('created_at','asc')->get();
        return response()->json(['data' => $messages]);
    }

    public function store(Request $r, Chat $chat) {
        if ($chat->user_id !== $r->user()->id) abort(403);
        $data = $r->validate([
            'role' => 'required|in:user,assistant,system',
            'text' => 'nullable|string',
            'image_url' => 'nullable|string',
        ]);
        $result = $this->chatService->postMessage($r->user(), $chat, $data);
        return response()->json($result, 201);
    }
}
