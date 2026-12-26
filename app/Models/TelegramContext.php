<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Kişinin seçili portalı (Telegram'dan yönetim). Yetki değildir; App\Services\Telegram\TelegramCommands her işlemde denetler. */
class TelegramContext extends Model
{
    protected $fillable = ['chat_id', 'tg_user_id', 'portal_id'];

    protected $casts = ['tg_user_id' => 'integer', 'portal_id' => 'integer'];
}
