<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Bir projeyi sunan runner (docs/IS-KIRASI.md 3.4). Kimlik runner'ın KENDİ ürettiği
 * rastgele değerdir (`X-Runner-Id`); makine adı ya da kişisel bilgi tutulmaz.
 */
class Runner extends Model
{
    /** X-Runner-Id biçimi: 16–64 harf/rakam/tire/alt çizgi. */
    public const UID_PATTERN = '/^[A-Za-z0-9_-]{16,64}$/';

    protected $fillable = ['project_id', 'runner_uid', 'engine', 'version', 'last_seen_at'];

    protected $casts = ['last_seen_at' => 'datetime'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public static function validUid(?string $uid): bool
    {
        return is_string($uid) && preg_match(self::UID_PATTERN, $uid) === 1;
    }
}
