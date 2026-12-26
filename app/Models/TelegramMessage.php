<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Gönderilen karar mesajı ↔ iş, sürüm, alıcı (App\Services\Decisions\DecisionReplies). */
class TelegramMessage extends Model
{
    public const QUESTION = 'question';

    public const PROMPT = 'prompt';

    protected $fillable = ['chat_id', 'message_id', 'todo_id', 'decision_version', 'audience', 'purpose', 'images_ok'];

    protected $casts = ['message_id' => 'integer', 'decision_version' => 'integer', 'images_ok' => 'boolean'];

    public function todo()
    {
        return $this->belongsTo(Todo::class);
    }
}
