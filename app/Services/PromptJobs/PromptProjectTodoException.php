<?php

namespace App\Services\PromptJobs;

/**
 * İstem projesinde todo açılmaya çalışıldı (docs/ISTEM-ISI.md 3.1). Todo modelinin `creating` olayı fırlatır: todo açan
 * her yolun son katıdır. Uçlar bu duruma düşmeden önce kendileri açık hata döner (dev API 403, panel ve portal 422).
 * Mesajda iş içeriği yoktur.
 */
class PromptProjectTodoException extends \LogicException
{
    public function __construct()
    {
        parent::__construct('İstem projesinde iş (todo) açılmaz.');
    }
}
