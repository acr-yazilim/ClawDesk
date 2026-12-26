<?php

namespace App\Services\PromptJobs;

/**
 * İstem işi kuralının reddi (docs/ISTEM-ISI.md): HTTP durumu, makinece okunur kod ve Türkçe kısa açıklama. Denetleyici
 * bunu olduğu gibi JSON'a çevirir: {"error": <kod>, "message": <açıklama>}. Mesaja iş içeriği ve anahtar YAZILMAZ.
 */
class PromptJobException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    /** Denetleyicinin döndüreceği yanıt. */
    public function toResponse(): \Illuminate\Http\JsonResponse
    {
        return response()->json(['error' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
