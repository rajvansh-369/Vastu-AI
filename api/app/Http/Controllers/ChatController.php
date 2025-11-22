<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use Illuminate\Http\Request;
use App\Services\ChatService;

class ChatController extends Controller
{
    protected ChatService $chatService;
    public function __construct(ChatService $chatService)
    {
        $this->chatService = $chatService;
    }

    public function index(Request $r)
    {
        $user = $r->user();
        $chats = Chat::where('user_id', $user->id)
            ->with(['messages' => fn($q) => $q->latest()])
            ->orderByDesc('updated_at')->get();
            // dd($chats);
        return response()->json(['data' => $chats]);

    }

    public function store(Request $r)
    {

        // dd('asdasdasd', $r->all());
        $r->validate(['title' => 'nullable|string|max:255']);
        $chat = $this->chatService->createChat($r->user(), $r->title ?? null);
        return response()->json(['data' => $chat], 201);
    }
}
