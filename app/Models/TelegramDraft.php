<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** /yeni önizlemesi: hedef dondurulmuş, tek seferlik (App\Services\Telegram\TelegramCommands). */
class TelegramDraft extends Model
{
    public const PENDING = 'pending';

    public const SENT = 'sent';

    public const CANCELLED = 'cancelled';

    protected $fillable = ['chat_id', 'tg_user_id', 'project_id', 'portal_id', 'body', 'status', 'todo_id', 'expires_at'];

    protected $casts = ['tg_user_id' => 'integer', 'expires_at' => 'datetime'];

    public function portal()
    {
        return $this->belongsTo(ClientPortal::class, 'portal_id');
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }
}
