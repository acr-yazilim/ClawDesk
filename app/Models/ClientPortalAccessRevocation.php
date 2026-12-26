<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Kapatılan kişi kimliği (docs/PORTAL-WIDGET.md "Kısa erişim"): portal sahibi başına bir kayıt. Bu kimliğe yeni kısa erişim
 * üretilmez; çağıran sistem kişiyi yeniden bağlarsa yeni bir person_ref verir (merkez: bağlanma anı kimliğin parçasıdır).
 */
class ClientPortalAccessRevocation extends Model
{
    protected $fillable = ['user_id', 'person_ref', 'ai_key_id'];
}
