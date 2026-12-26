<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tavanı aşan sürenin karar kaydı (docs/IS-SURESI.md bölüm 6). Değişmez; karar ayına (`period`) yazılır.
 * billed: müşteriye yazıldı (o ayın faturalanan süresine eklenir) · absorbed: ACR üstlendi (faturalanmaz).
 */
class WorkOverrun extends Model
{
    public const BILLED = 'billed';

    public const ABSORBED = 'absorbed';

    protected $fillable = [
        'todo_estimate_id', 'project_id', 'portal_id', 'todo_id', 'title', 'seconds', 'decision', 'period',
        'decided_by', 'decided_via',
    ];

    protected $casts = ['seconds' => 'integer'];
}
