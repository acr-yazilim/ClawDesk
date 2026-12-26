<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** MCP araç çağrısı kaydı (sırlardan arındırılmış özet) */
class AiAuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['ai_key_id', 'user_id', 'tool', 'outcome', 'detail'];

    protected $casts = ['detail' => 'array', 'created_at' => 'datetime'];
}
