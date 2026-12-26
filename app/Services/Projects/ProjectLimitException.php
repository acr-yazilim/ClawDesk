<?php

namespace App\Services\Projects;

/** Ücretsiz plan proje sınırı (panelde 403 requires_subscription) */
class ProjectLimitException extends \RuntimeException {}
