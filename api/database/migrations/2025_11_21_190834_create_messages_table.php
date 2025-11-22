<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('messages', function (Blueprint $table) {
            $table->id();

            // relations
            $table->foreignId('chat_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // null for assistant/system

            // message content
            $table->enum('role', ['user', 'assistant', 'system'])->default('user');
            $table->text('text')->nullable();
            $table->string('image_url')->nullable();

            // Store the full raw OpenRouter response JSON exactly as received
            $table->json('raw_response')->nullable();

            // Convenience metadata to copy out important fields for quick queries/analytics
            // e.g. ['provider' => 'OpenAI', 'model' => 'openai/gpt-4o-mini', 'usage' => [...], 'finish_reason' => 'stop']
            $table->json('metadata')->nullable();

            $table->timestamps();

            // indexes for queries
            $table->index(['chat_id', 'created_at']);
            $table->index(['user_id']);
            $table->index(['role']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('messages');
    }
};
