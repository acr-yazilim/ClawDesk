<?php

namespace App\Services\PromptJobs;

use App\Models\AiKey;
use App\Models\Project;
use App\Models\PromptJob;
use App\Models\PromptJobAttempt;
use App\Services\UserNotifier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * İstem işi — TEK KAYNAK (docs/ISTEM-ISI.md). prompt_jobs ve prompt_job_attempts tablolarını yalnız bu sınıf yazar.
 *
 * İstem işi araçsız, tek turlu bir model çağrısıdır. Girdi güvenilmeyen metindir (ör. öğretmen metni): bu yüzden iş todo
 * DEĞİLDİR ve araçlı ajana hiçbir yoldan gitmez. Claw içeriği yorumlamaz; yalnız saklar, kiralar ve sonucu kabul eder.
 *
 *   • Açma (istemci, dak_ anahtarı): aynı idempotency_key + aynı içerik → var olan iş; farklı içerik → 409.
 *   • Alma (runner, proje anahtarı + prompt_v1 yeteneği): proje satırı kilitlenir, kapasiteye bakılır, iş işe özel
 *     geçici anahtarla (dpi_…) verilir. Kira iş kirasıyla aynı ilkede: nesil, request_id tekrarı.
 *   • Kira kaybı iş sahibine SORULMAZ: istem işinin yan etkisi yoktur, iş sıraya döner (model hatası sayılmaz).
 *   • Sınırlar: 3 model hatası, 6 alış, expires_at ve denemenin SON ZAMANI (başlangıç + 20 dakika). Kira hiçbir yolda
 *     son zamanı aşmaz; son zaman geçince yenileme, bırakma ve sonuç reddedilir (attempt_too_long, model hatası).
 *   • Sonuç yalnız canlı denemeden kabul edilir. Tek istisna makbuzdur: sonucu kabul edilmiş deneme aynı sonucu yeniden
 *     gönderirse 200 döner (yalnız sonuç ucunda).
 *   • İş cancelled, failed ya da expired olunca içeriği hemen silinir; saklama süresi kalan işleri bakım siler.
 *   • Bu işler iş süresine (work_entries) yazılmaz ve faturalanmaz.
 *
 * Kilit sırası her yerde aynıdır: önce proje (açma, alma), sonra iş satırı, en son deneme satırı. Denemenin durumu
 * (canlı mı, kira mı bitti, son zaman mı geçti) yalnız kilitli satırdan okunur. İşlem içinde dış çağrı (Telegram, HTTP)
 * yapılmaz; içerik şifrelemesi işlemden önce yapılır. Günlüğe ve hata metnine içerik ve anahtar yazılmaz.
 */
class PromptJobService
{
    /** İçerik sütunları hariç: liste, özet ve kilitli okumalar yalnız bunları çeker (1 MB'lık şifreli metin taşınmaz). */
    public const SUMMARY_COLUMNS = [
        'id', 'project_id', 'ai_key_id', 'idempotency_key', 'type', 'model', 'effort', 'output', 'content_hash', 'status',
        'available_at', 'expires_at', 'claims_count', 'model_failures', 'last_error_class', 'result_hash', 'result_meta',
        'completed_at', 'ack_outcome', 'ack_note', 'acknowledged_at', 'purged_at', 'created_at', 'updated_at',
    ];

    /** Kira işlemlerinde kilitlenen iş satırının sütunları (içerik yok). */
    private const LOCK_JOB_COLUMNS = [
        'id', 'project_id', 'status', 'claims_count', 'model_failures', 'expires_at', 'last_error_class', 'available_at',
        'result_hash', 'purged_at',
    ];

    /** Kira işlemlerinde kilitlenen deneme satırının sütunları. */
    private const LOCK_ATTEMPT_COLUMNS = [
        'id', 'prompt_job_id', 'project_id', 'runner_uid', 'engine', 'runner_version', 'status', 'lease_expires_at',
        'started_at', 'end_reason', 'key_hash',
    ];

    /** Bu nedenle biten denemede iş yeniden denenmez, hemen failed olur. */
    private const TERMINAL_REASONS = ['bad_job', 'job_purged'];

    public function __construct(private UserNotifier $notifier) {}

    // Guncelleme Tarihi: 12.12.2026 22:55
    public static function enabled(): bool
    {
        return (bool) config('istem_isleri.enabled');
    }

    // ── Açma (istemci → Claw) ────────────────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * İş açar. Dönüş: [iş, yeni mi]. Aynı proje + idempotency_key + aynı içerik (ve aynı anahtar) ikinci kez gelirse yeni
     * iş açılmaz, var olan döner; içerik ya da anahtar farklıysa 409. Proje türü kilit altında yeniden okunur: istem
     * projesi değilse 422. Bekleyen iş sınırı (queue_full) ya da günlük açılış sınırı (daily_limit) dolduysa 429.
     *
     * @throws ValidationException|PromptJobException
     */
    public function open(AiKey $key, Project $project, array $input): array
    {
        $data = $this->validateOpen($input);
        $hash = self::contentHash($data['system'], $data['message'], $data['model'], $data['effort'], $data['output']);

        // İçerik (1 MB'a kadar) işlemden ÖNCE şifrelenir: proje kilidi yalnız denetim ve ekleme süresince tutulur
        $job = new PromptJob([
            'project_id' => $project->id,
            'ai_key_id' => $key->id,
            'idempotency_key' => $data['idempotency_key'],
            'type' => $data['type'],
            'model' => $data['model'],
            'effort' => $data['effort'],
            'output' => $data['output'],
            'system' => $data['system'],
            'message' => $data['message'],
            'content_hash' => $hash,
            'status' => PromptJob::QUEUED,
            'available_at' => now(),
            'expires_at' => $data['expires_at'],
            'claims_count' => 0,
            'model_failures' => 0,
        ]);

        try {
            return DB::transaction(function () use ($key, $project, $job, $hash, $data) {
                // Tür kilit altında yeniden okunur: istem:proje-turu aynı satırı kilitleyerek değiştirir
                $locked = Project::query()->whereKey($project->id)->lockForUpdate()->first();
                if (! $locked || ! $locked->isPromptProject()) {
                    throw new PromptJobException(422, 'prompt_project_required', 'İstem işi yalnız istem projesinde açılır.');
                }

                $existing = $this->findExisting($project->id, $data['idempotency_key']);
                if ($existing) {
                    return [$this->sameJobOrConflict($existing, $key, $hash), false];
                }

                $limit = max(1, (int) config('istem_isleri.max_queued_per_project', 200));
                $pending = PromptJob::query()->where('project_id', $project->id)
                    ->whereIn('status', PromptJob::PENDING_STATUSES)->count();
                if ($pending >= $limit) {
                    throw new PromptJobException(429, 'queue_full', "Bu projede en çok {$limit} bekleyen iş olabilir; sıradakiler bitince yeniden deneyin.");
                }

                // Aç/iptal döngüsüyle depo şişirilemez: proje başına son 24 saatte en çok max_opens_per_day yeni iş
                $daily = max(1, (int) config('istem_isleri.max_opens_per_day', 2000));
                $opened = PromptJob::query()->where('project_id', $project->id)
                    ->where('created_at', '>', now()->subDay())->count();
                if ($opened >= $daily) {
                    throw new PromptJobException(429, 'daily_limit', "Bu projede son 24 saatte en çok {$daily} iş açılabilir.");
                }

                $job->save();

                return [$job, true];
            });
        } catch (UniqueConstraintViolationException $e) {
            // Eşzamanlı iki açma: tekillik kısıtı ikinciyi durdurdu. Kazanan satır okunur, aynı karşılaştırma yapılır.
            $winner = $this->findExisting($project->id, $data['idempotency_key']);
            if (! $winner) {
                throw $e;
            }

            return [$this->sameJobOrConflict($winner, $key, $hash), false];
        }
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** Projede bu idempotency_key ile açılmış iş (içerik sütunları olmadan). Testte yarışı kurmak için ayrı yöntem. */
    protected function findExisting(int $projectId, string $idempotencyKey): ?PromptJob
    {
        return PromptJob::query()->where('project_id', $projectId)->where('idempotency_key', $idempotencyKey)
            ->first(self::SUMMARY_COLUMNS);
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    private function sameJobOrConflict(PromptJob $existing, AiKey $key, string $hash): PromptJob
    {
        if ((int) $existing->ai_key_id !== (int) $key->id) {
            throw new PromptJobException(409, 'idempotency_conflict', 'Bu idempotency_key bu projede başka bir anahtarın işine ait.');
        }
        if (! hash_equals((string) $existing->content_hash, $hash)) {
            throw new PromptJobException(409, 'idempotency_conflict', 'Bu idempotency_key ile farklı içerikli bir iş zaten açılmış. Yeni içerik için yeni anahtar (ör. yeni sürüm) kullanın.');
        }

        return $existing;
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /**
     * İçeriğin özeti: kanonik JSON (anahtarlar sıralı) üzerinden SHA-256. Tür ve son geçerlilik özete girmez.
     */
    public static function contentHash(string $system, string $message, string $model, string $effort, string $output): string
    {
        $fields = ['effort' => $effort, 'message' => $message, 'model' => $model, 'output' => $output, 'system' => $system];
        ksort($fields);

        return hash('sha256', json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** @return array{idempotency_key: string, type: string, system: string, message: string, model: string, effort: string, output: string, expires_at: Carbon} */
    private function validateOpen(array $input): array
    {
        $data = Validator::make($input, [
            'idempotency_key' => ['required', 'string', 'regex:/^[A-Za-z0-9:_.-]{1,191}\z/'],
            'type' => ['required', 'string', 'regex:/^[a-z0-9_.-]{1,64}\z/'],
            'system' => ['required', 'string'],
            'message' => ['required', 'string'],
            'model' => ['required', 'string', Rule::in((array) config('istem_isleri.allowed_models'))],
            'effort' => ['required', 'string', Rule::in((array) config('istem_isleri.allowed_efforts'))],
            'output' => ['required', 'string', Rule::in((array) config('istem_isleri.allowed_outputs'))],
            'expires_at' => ['nullable', 'date'],
        ], [
            'idempotency_key.regex' => 'idempotency_key yalnız harf, rakam ve : _ . - içerebilir (en çok 191).',
            'type.regex' => 'type yalnız küçük harf, rakam ve _ . - içerebilir (en çok 64).',
        ])->validate();

        $max = (int) config('istem_isleri.max_body_bytes', 1048576);
        if (strlen($data['system']) + strlen($data['message']) > $max) {
            throw ValidationException::withMessages(['message' => "system ve message toplamı en çok {$max} bayt olabilir."]);
        }

        $now = now();
        if (! empty($data['expires_at'])) {
            $expires = Carbon::parse($data['expires_at'])->setTimezone(config('app.timezone'));
            if ($expires->lte($now) || $expires->gt($now->copy()->addDays(7))) {
                throw ValidationException::withMessages(['expires_at' => 'expires_at gelecekte ve en çok 7 gün sonra olmalı.']);
            }
        } else {
            $expires = $now->copy()->addHours(max(1, (int) config('istem_isleri.default_expiry_hours', 72)));
        }
        $data['expires_at'] = $expires;

        return $data;
    }

    // ── Alma ve kira (runner) ────────────────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Tek istem işini kilitli verir. Dönüş: ['reason' => claimed|capability|paused|busy|empty, 'attempt', 'key', 'job'].
     *
     * Yeteneği (prompt_v1) olmayan runner iş almaz. Aynı runner aynı request_id ile tekrar sorarsa (yanıt kaybolduysa)
     * yeni iş almaz: aynı deneme yeni anahtarla döner (repeatClaim). Kapasite projenin max_parallel'idir (canlı deneme
     * sayısı). İş alımı panelden durdurulduysa (acceptsWork) yeni iş verilmez. Kira son zamanı aşmaz.
     */
    public function claim(Project $project, string $runnerUid, ?string $requestId, bool $capable, ?string $engine = null, ?string $version = null): array
    {
        if (! $capable) {
            return ['reason' => 'capability', 'attempt' => null, 'key' => null, 'job' => null];
        }

        // Süresi geçen kiralar ve son zamanı geçen denemeler önce kapanır
        $this->expireStale($project->id);

        [$reason, $attempt, $key] = DB::transaction(function () use ($project, $runnerUid, $requestId, $engine, $version) {
            $p = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $now = now();

            if ($requestId !== null && ($repeat = $this->repeatClaim($p->id, $runnerUid, $requestId, $now)) !== null) {
                return ['claimed', $repeat[0], $repeat[1]];
            }

            // İş alımı panelden durdurulduysa yeni iş verilmez (docs/IS-KIRASI.md § 3.7 ile aynı anahtar)
            if (! $p->acceptsWork()) {
                return ['paused', null, null];
            }

            $live = PromptJobAttempt::query()->where('project_id', $p->id)
                ->where('status', PromptJobAttempt::ACTIVE)
                ->where('lease_expires_at', '>', $now)
                ->where('started_at', '>', $now->copy()->subMinutes(PromptJobAttempt::maxMinutes()))
                ->count();
            if ($live >= max(1, (int) $p->max_parallel)) {
                return ['busy', null, null];
            }

            // Sıra: önce erken uygun olan (available_at), sonra küçük kimlik. İçerik sütunları kilit altında okunmaz.
            $job = PromptJob::query()
                ->select(['id', 'status', 'claims_count'])
                ->where('project_id', $p->id)
                ->where('status', PromptJob::QUEUED)
                ->where('available_at', '<=', $now)
                ->where('expires_at', '>', $now)
                ->where('claims_count', '<', max(1, (int) config('istem_isleri.max_claims', 6)))
                ->whereNull('purged_at')
                ->orderBy('available_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->first();
            if (! $job) {
                return ['empty', null, null];
            }

            $job->forceFill(['status' => PromptJob::RUNNING, 'claims_count' => (int) $job->claims_count + 1])->save();

            $key = $this->newKey();
            $attempt = PromptJobAttempt::create([
                'prompt_job_id' => $job->id,
                'project_id' => $p->id,
                'runner_uid' => $runnerUid,
                // Başlıklar runner'ın beyanıdır: yalnız biçimi uyan değer saklanır
                'engine' => is_string($engine) && preg_match('/^[A-Za-z0-9_.-]{1,32}\z/', $engine) === 1 ? $engine : null,
                'runner_version' => is_string($version) && preg_match('/^[A-Za-z0-9_.+-]{1,24}\z/', $version) === 1 ? $version : null,
                'key_hash' => PromptJobAttempt::hashKey($key),
                'generation' => (int) PromptJobAttempt::query()->where('prompt_job_id', $job->id)->max('generation') + 1,
                'request_id' => $requestId,
                'status' => PromptJobAttempt::ACTIVE,
                'lease_expires_at' => $this->leaseEndFor($now, $now),
                'started_at' => $now,
            ]);

            return ['claimed', $attempt, $key];
        });

        // İçerik (şifreli) işlem bittikten sonra okunur
        $job = $attempt ? PromptJob::query()->find($attempt->prompt_job_id) : null;

        return ['reason' => $reason, 'attempt' => $attempt, 'key' => $key, 'job' => $job];
    }

    // Guncelleme Tarihi: 12.12.2026 23:55
    /**
     * request_id tekrarı: yanıtı kaybolan runner aynı denemeyi yeni anahtarla geri alır. Proje satırı zaten kilitli; sonra
     * iş, sonra deneme kilitlenir (her yerdeki sıra). Deneme canlı ve iş running değilse tekrar uygulanmaz. Anahtar
     * koşullu değişir (`status = active`): arada tamamlanan denemenin anahtarı değişmez, makbuz çalışmaya devam eder.
     * Kira son zamanı aşmaz. Dönüş: [deneme, yeni anahtar] ya da null.
     */
    private function repeatClaim(int $projectId, string $runnerUid, string $requestId, Carbon $now): ?array
    {
        $candidate = PromptJobAttempt::query()
            ->where('project_id', $projectId)
            ->where('runner_uid', $runnerUid)
            ->where('request_id', $requestId)
            ->where('status', PromptJobAttempt::ACTIVE)
            ->latest('id')
            ->first(['id', 'prompt_job_id']);
        if (! $candidate) {
            return null;
        }

        [$job, $attempt] = $this->lockPair($candidate);
        $now = now(); // kilit beklerken geçen süre de sayılır
        if (! $job || ! $attempt || $job->status !== PromptJob::RUNNING || ! $attempt->isLive($now)) {
            return null;
        }

        $key = $this->newKey();
        $changed = PromptJobAttempt::query()
            ->whereKey($attempt->id)
            ->where('status', PromptJobAttempt::ACTIVE)
            ->update([
                'key_hash' => PromptJobAttempt::hashKey($key),
                'lease_expires_at' => $this->leaseEndFor($attempt->started_at ?? $now, $now),
                'updated_at' => $now,
            ]);

        return $changed === 1 ? [$attempt->fresh(), $key] : null;
    }

    // Guncelleme Tarihi: 12.12.2026 23:55
    /**
     * Kira yenileme. Dönüş: yeni kira bitişi (son zamanı aşmaz). Kira bittiyse ya da iş iptal edildiyse 409 lease_lost.
     * Son zaman geçtiyse 409 attempt_too_long: deneme `expired` + attempt_too_long, model hatası sayılır.
     *
     * @throws PromptJobException
     */
    public function renew(PromptJobAttempt $attempt): Carbon
    {
        $out = DB::transaction(function () use ($attempt) {
            [$job, $locked] = $this->lockPair($attempt);
            // Saat kilit ALINDIKTAN sonra okunur: kilit beklerken son zaman geçtiyse o da sayılır
            $now = now();
            if (! $locked || ! $this->sameKey($attempt, $locked)) {
                return 'lease_lost';
            }
            if (($lost = $this->closeUnlessLive($locked, $job, $now)) !== null) {
                return $lost;
            }
            if (! $job || $job->status !== PromptJob::RUNNING) {
                $this->closeLocked($locked, $job, PromptJobAttempt::RELEASED, 'job_cancelled', $now);

                return 'lease_lost';
            }

            // Satır kilitli: koşul gerekmez. (MariaDB değeri değişmeyen güncellemede etkilenen satırı 0 sayar.)
            $end = $this->leaseEndFor($locked->started_at ?? $now, $now);
            PromptJobAttempt::query()->whereKey($locked->id)->update(['lease_expires_at' => $end, 'updated_at' => $now]);

            return $end;
        });

        if ($out instanceof Carbon) {
            return $out;
        }
        throw $this->leaseError($out);
    }

    // Guncelleme Tarihi: 12.12.2026 23:55
    /**
     * Runner denemeyi sonuçsuz bıraktı. Neden yalnız izinli listeden (PromptJobAttempt::RELEASE_REASONS):
     *   • bad_job → iş hemen failed.
     *   • model_error, invalid_output → model hatası: sınır dolduysa failed, değilse gecikmeyle (5, 15, 45 dk) sıraya.
     *   • auth_or_quota, runner_stopped, cancelled → model hatası sayılmaz, iş hemen sıraya.
     *   • Her durumda alış sınırı dolduysa failed; expires_at geçtiyse expired.
     * Kira bitmişse bırakma kira kaybı sayılır (409 lease_lost); son zaman geçmişse 409 attempt_too_long.
     *
     * @throws PromptJobException
     */
    public function release(PromptJobAttempt $attempt, string $reason): void
    {
        if (! in_array($reason, PromptJobAttempt::RELEASE_REASONS, true)) {
            throw new PromptJobException(422, 'invalid_reason', 'Bırakma nedeni şunlardan biri olmalı: '.implode(', ', PromptJobAttempt::RELEASE_REASONS).'.');
        }

        $out = DB::transaction(function () use ($attempt, $reason) {
            [$job, $locked] = $this->lockPair($attempt);
            $now = now();
            if (! $locked || ! $this->sameKey($attempt, $locked)) {
                return 'lease_lost';
            }
            if (($lost = $this->closeUnlessLive($locked, $job, $now)) !== null) {
                return $lost;
            }
            $this->closeLocked($locked, $job, PromptJobAttempt::RELEASED, $reason, $now);

            return null;
        });

        if ($out !== null) {
            throw $this->leaseError($out);
        }
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Kirası dolan ya da son zamanı geçen aktif denemeleri kapatır. Kira kaybı `lease_expired` (model hatası SAYILMAZ, iş
     * hemen sıraya); son zamanı geçen `attempt_too_long` (model hatası). Alış sınırı her durumda sayılır. İş sahibine
     * sorulmaz (yan etkisiz iş). Dönüş: kapanan deneme sayısı.
     */
    public function expireStale(?int $projectId = null): int
    {
        if (! self::enabled()) {
            return 0;
        }

        $now = now();
        $stale = PromptJobAttempt::query()
            ->where('status', PromptJobAttempt::ACTIVE)
            ->where(fn ($q) => $q->where('lease_expires_at', '<=', $now)
                ->orWhere('started_at', '<=', $now->copy()->subMinutes(PromptJobAttempt::maxMinutes())))
            ->when($projectId, fn ($q) => $q->where('project_id', $projectId))
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'prompt_job_id']);

        $count = 0;
        foreach ($stale as $candidate) {
            $closed = DB::transaction(function () use ($candidate) {
                [$job, $locked] = $this->lockPair($candidate);

                // Arada yenilenen ya da kapanan deneme atlanır: karar yalnız kilitli satırdan
                return $locked !== null && $locked->status === PromptJobAttempt::ACTIVE
                    && $this->closeUnlessLive($locked, $job, now()) !== null;
            });
            if ($closed) {
                $count++;
            }
        }

        return $count;
    }

    // Guncelleme Tarihi: 12.12.2026 23:55
    /**
     * Sonuç teslimi. Yalnız canlı deneme ve yalnız kendi işi. Sonuç boyutu aşarsa ya da output=json iken JSON NESNESİ
     * değilse deneme `invalid_output` ile biter (model hatası sayılır) ve 422. Kabulde iş `completed`, deneme `completed`.
     *
     *   • Makbuz: deneme zaten `completed` ve aynı sonuç → 200 (yeniden kaydetme yok); farklı sonuç → 409. Aynı sonuç
     *     eşzamanlı iki kez gelirse ikincisi kilidi bekler, denemeyi tamamlanmış bulur ve makbuz alır.
     *   • Kira bitmiş, iş iptal edilmiş ya da iş başka denemeye geçmişse 409 lease_lost; son zaman geçmişse 409
     *     attempt_too_long. İkisinde de sonuç SAKLANMAZ.
     *   • İçeriği silinmiş işe sonuç geri yazılmaz: 409 job_purged, iş failed.
     *
     * Dönüş: ['receipt' => bool, 'status' => işin durumu].
     *
     * @throws PromptJobException
     */
    public function submitResult(PromptJobAttempt $attempt, int $jobId, string $result, array $meta = []): array
    {
        if ((int) $attempt->prompt_job_id !== $jobId) {
            throw new PromptJobException(409, 'not_your_job', "Bu iş anahtarı yalnız #{$attempt->prompt_job_id} işinin sonucunu gönderebilir.");
        }
        $hash = hash('sha256', $result);

        // Bitmiş denemenin durumu kesindir: kilit gerekmez (makbuz istisnası yalnız bu uçta)
        if ($attempt->status !== PromptJobAttempt::ACTIVE) {
            return $this->answerForEnded($attempt, $hash);
        }

        $output = (string) PromptJob::query()->whereKey($jobId)->value('output');
        $problem = $this->resultProblem($result, $output);
        // Şifreleme işlemden ÖNCE (512 KB'a kadar); işlem yalnız kilit, denetim ve yazma yapar
        $encrypted = $problem === null ? Crypt::encryptString($result) : null;
        $meta = $this->cleanMeta($meta);

        [$outcome, $detail] = DB::transaction(function () use ($attempt, $jobId, $hash, $meta, $encrypted, $problem) {
            [$job, $locked] = $this->lockPair($attempt);
            $now = now();
            if (! $job || ! $locked || ! $this->sameKey($attempt, $locked)) {
                return ['error', 'lease_lost'];
            }
            // Eşzamanlı aynı teslim: bu istek kilidi beklerken deneme başka istekle tamamlandıysa makbuz ya da 409
            if ($locked->status === PromptJobAttempt::COMPLETED) {
                return $job->result_hash !== null && hash_equals($job->result_hash, $hash)
                    ? ['receipt', $job->status] : ['error', 'result_conflict'];
            }
            if (($lost = $this->closeUnlessLive($locked, $job, $now)) !== null) {
                return ['error', $lost];
            }
            if ($job->status !== PromptJob::RUNNING) {
                $this->closeLocked($locked, $job, PromptJobAttempt::RELEASED, 'job_cancelled', $now);

                return ['error', 'lease_lost'];
            }
            if ($job->purged_at !== null) {
                // Silinmiş içeriğe sonuç geri yazılmaz; iş de sürdürülemez (failed)
                $this->closeLocked($locked, $job, PromptJobAttempt::RELEASED, 'job_purged', $now);

                return ['error', 'job_purged'];
            }
            if ($problem !== null) {
                $this->closeLocked($locked, $job, PromptJobAttempt::RELEASED, 'invalid_output', $now);

                return ['invalid', $problem];
            }

            PromptJobAttempt::query()->whereKey($locked->id)->update(array_filter([
                'status' => PromptJobAttempt::COMPLETED,
                'ended_at' => $now,
                'end_reason' => 'completed',
                'engine' => $meta['engine'] ?? null,
                'updated_at' => $now,
            ], fn ($v) => $v !== null));
            // Toplu güncelleme dönüşüm yapmaz: sonuç yukarıda şifrelendi, meta JSON'a çevrilir
            PromptJob::query()->whereKey($jobId)->update([
                'status' => PromptJob::COMPLETED,
                'result' => $encrypted,
                'result_hash' => $hash,
                'result_meta' => $meta === [] ? null : json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'completed_at' => $now,
                'updated_at' => $now,
            ]);

            return ['accepted', PromptJob::COMPLETED];
        });

        return match ($outcome) {
            'accepted' => ['receipt' => false, 'status' => $detail],
            'receipt' => ['receipt' => true, 'status' => $detail],
            'invalid' => throw new PromptJobException(422, 'invalid_output', $detail),
            default => throw $this->resultError($detail),
        };
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /** Bitmiş denemenin sonuç teslimine cevap: tamamlanmışsa makbuz ya da 409 result_conflict, değilse 409. */
    private function answerForEnded(PromptJobAttempt $attempt, string $hash): array
    {
        if ($attempt->status === PromptJobAttempt::COMPLETED) {
            $done = PromptJob::query()->whereKey($attempt->prompt_job_id)->first(['id', 'status', 'result_hash']);
            if ($done && $done->result_hash !== null && hash_equals($done->result_hash, $hash)) {
                return ['receipt' => true, 'status' => $done->status];
            }
            throw $this->resultError('result_conflict');
        }

        throw $this->leaseError($attempt->end_reason === 'attempt_too_long' ? 'attempt_too_long' : 'lease_lost');
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** Sonuç biçim sorunu (Türkçe kısa metin) ya da null. Şema denetimi istemcinin işidir. */
    private function resultProblem(string $result, string $output): ?string
    {
        if (trim($result) === '') {
            return 'Sonuç boş.';
        }
        $max = (int) config('istem_isleri.max_result_bytes', 524288);
        if (strlen($result) > $max) {
            return "Sonuç en çok {$max} bayt olabilir.";
        }
        if ($output === 'json') {
            try {
                $decoded = json_decode($result, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return 'Sonuç geçerli JSON değil.';
            }
            if (! is_object($decoded)) {
                return 'Sonuç bir JSON nesnesi olmalı.';
            }
        }

        return null;
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /**
     * Sonuç ölçüleri: yalnız bilinen alanlar, biçimi uyan değerlerle saklanır; uymayan alan sessizce atılır (ölçü hatası
     * geçerli bir sonucu düşürmez).
     */
    private function cleanMeta(array $meta): array
    {
        $out = [];
        foreach (['engine' => '/^[A-Za-z0-9_.-]{1,32}\z/', 'model' => '/^[A-Za-z0-9_.:\[\]-]{1,64}\z/'] as $field => $pattern) {
            if (isset($meta[$field]) && is_string($meta[$field]) && preg_match($pattern, $meta[$field]) === 1) {
                $out[$field] = $meta[$field];
            }
        }
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_creation_tokens'] as $field) {
            if (isset($meta[$field]) && is_int($meta[$field]) && $meta[$field] >= 0 && $meta[$field] <= 10_000_000_000) {
                $out[$field] = $meta[$field];
            }
        }
        if (isset($meta['duration_ms']) && is_int($meta['duration_ms']) && $meta['duration_ms'] >= 0 && $meta['duration_ms'] <= 86_400_000) {
            $out['duration_ms'] = $meta['duration_ms'];
        }
        if (isset($meta['cost_usd']) && (is_int($meta['cost_usd']) || is_float($meta['cost_usd'])) && $meta['cost_usd'] >= 0 && $meta['cost_usd'] < 1_000_000) {
            $out['cost_usd'] = round((float) $meta['cost_usd'], 6);
        }

        return $out;
    }

    // ── Kira iç yardımcıları ─────────────────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Önce iş satırı, sonra deneme satırı kilitlenir (bütün kira yazmalarında aynı sıra; proje kilidi gerekiyorsa ondan
     * önce alınır). Dönüş: [iş ya da null, deneme ya da null] — ikisi de içeriksiz sütunlarla.
     *
     * @return array{0: ?PromptJob, 1: ?PromptJobAttempt}
     */
    private function lockPair(PromptJobAttempt $attempt): array
    {
        $job = PromptJob::query()->whereKey($attempt->prompt_job_id)->lockForUpdate()->first(self::LOCK_JOB_COLUMNS);
        $locked = PromptJobAttempt::query()->whereKey($attempt->id)->lockForUpdate()->first(self::LOCK_ATTEMPT_COLUMNS);

        return [$job, $locked];
    }

    // Guncelleme Tarihi: 12.12.2026 23:55
    /**
     * İsteği doğrulayan anahtar hala bu denemenin anahtarı mı? request_id tekrarı anahtarı değiştirmiş olabilir: eski
     * anahtarla doğrulanıp kilidi bekleyen istek yazmaz (Astra, 2. tur). Anahtar özeti yüklenmemişse istek reddedilir
     * (fail-closed; Astra, 3. tur): bu yolları yalnız anahtarla doğrulanmış deneme çağırır.
     */
    private function sameKey(PromptJobAttempt $requested, PromptJobAttempt $locked): bool
    {
        $expected = $requested->getAttributes()['key_hash'] ?? null;

        return is_string($expected) && $expected !== '' && hash_equals((string) $locked->key_hash, $expected);
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Kilitli denemenin kirası canlı değilse kapatır ve runner'a verilecek hata kodunu döndürür; canlıysa null.
     *   • son zaman geçti → `expired` + attempt_too_long (model hatası), kod attempt_too_long;
     *   • kira bitti → `expired` + lease_expired (model hatası değil), kod lease_lost;
     *   • zaten bitmiş deneme → kapatılmaz; kod bitiş nedenine göre.
     */
    private function closeUnlessLive(PromptJobAttempt $locked, ?PromptJob $job, Carbon $now): ?string
    {
        if ($locked->status !== PromptJobAttempt::ACTIVE) {
            return $locked->end_reason === 'attempt_too_long' ? 'attempt_too_long' : 'lease_lost';
        }
        if ($locked->pastDeadline($now)) {
            $this->closeLocked($locked, $job, PromptJobAttempt::EXPIRED, 'attempt_too_long', $now);

            return 'attempt_too_long';
        }
        if (! $locked->lease_expires_at || $locked->lease_expires_at->lte($now)) {
            $this->closeLocked($locked, $job, PromptJobAttempt::EXPIRED, 'lease_expired', $now);

            return 'lease_lost';
        }

        return null;
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /** Kilitli denemeyi kapatır; iş hala running ise sonuç kuralını uygular (afterFailedAttempt). */
    private function closeLocked(PromptJobAttempt $locked, ?PromptJob $job, string $status, string $reason, Carbon $now): void
    {
        $reason = mb_substr($reason, 0, 32);
        PromptJobAttempt::query()->whereKey($locked->id)->update([
            'status' => $status, 'ended_at' => $now, 'end_reason' => $reason, 'updated_at' => $now,
        ]);
        $locked->status = $status;
        $locked->end_reason = $reason;

        if ($job && $job->status === PromptJob::RUNNING) {
            $this->afterFailedAttempt($job, $reason);
        }
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /** Kira bitişi: şimdi + kira süresi, ama denemenin son zamanını (başlangıç + en uzun süre) aşmaz. */
    private function leaseEndFor(Carbon $startedAt, Carbon $now): Carbon
    {
        $lease = $now->copy()->addMinutes(max(1, (int) config('istem_isleri.lease_minutes', 10)));
        $deadline = $startedAt->copy()->addMinutes(PromptJobAttempt::maxMinutes());

        return $lease->lt($deadline) ? $lease : $deadline;
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    private function leaseError(string $code): PromptJobException
    {
        return $code === 'attempt_too_long'
            ? new PromptJobException(409, 'attempt_too_long', 'Deneme '.PromptJobAttempt::maxMinutes()." dakikayı aştı; claude'u durdur ve bırak.")
            : new PromptJobException(409, 'lease_lost', 'Kira bitti ya da iş iptal edildi; işi bırak.');
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    private function resultError(string $code): PromptJobException
    {
        return match ($code) {
            'result_conflict' => new PromptJobException(409, 'result_conflict', 'Bu deneme başka bir sonuç teslim etmiş.'),
            'job_purged' => new PromptJobException(409, 'job_purged', 'İşin içeriği silinmiş; sonuç saklanmadı.'),
            default => $this->leaseError($code),
        };
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Sonuçsuz biten denemeden sonra işin durumu (kilitli iş satırıyla çağrılır):
     * bad_job, job_purged → failed · model hatası → sayaç, sınırda failed · alış sınırı → failed · expires_at geçti →
     * expired · aksi halde queued (model hatasında gecikmeyle, diğerlerinde hemen). failed ve expired işin içeriği hemen
     * silinir; son hata sınıfı ve sayaçlar kalır.
     */
    private function afterFailedAttempt(PromptJob $job, string $reason): void
    {
        $modelFailure = in_array($reason, PromptJobAttempt::MODEL_FAILURE_REASONS, true);
        $job->last_error_class = mb_substr($reason, 0, 32);

        $status = null;
        if (in_array($reason, self::TERMINAL_REASONS, true)) {
            $status = PromptJob::FAILED;
        } elseif ($modelFailure) {
            $job->model_failures = (int) $job->model_failures + 1;
            if ($job->model_failures >= max(1, (int) config('istem_isleri.max_model_failures', 3))) {
                $status = PromptJob::FAILED;
            }
        }
        if ($status === null && (int) $job->claims_count >= max(1, (int) config('istem_isleri.max_claims', 6))) {
            $status = PromptJob::FAILED;
        }
        if ($status === null && $job->expires_at && $job->expires_at->lte(now())) {
            $status = PromptJob::EXPIRED;
        }
        if ($status === null) {
            $status = PromptJob::QUEUED;
            $job->available_at = $modelFailure ? now()->addMinutes($this->backoffMinutes($job->model_failures)) : now();
        }

        $job->status = $status;
        if ($status !== PromptJob::QUEUED) {
            $this->dropContent($job);
        }
        $job->save();
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * Biten (cancelled, failed, expired) işin içeriğini siler: tutmanın yararı yok. Modeli kaydeden çağırır; sayaçlar,
     * son hata sınıfı ve zamanlar kalır. Önceden silinmişse silinme anı değişmez.
     */
    private function dropContent(PromptJob $job): void
    {
        $job->forceFill([
            'system' => null,
            'message' => null,
            'result' => null,
            'ack_note' => null,
            'purged_at' => $job->purged_at ?? now(),
        ]);
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** n. model hatasının bekleme süresi (dakika); liste kısaysa son değer. */
    private function backoffMinutes(int $failures): int
    {
        $list = array_values(array_map('intval', (array) config('istem_isleri.backoff_minutes', [5, 15, 45])));
        if ($list === []) {
            return 5;
        }

        return max(0, $list[min(max(1, $failures), count($list)) - 1]);
    }

    // ── Okuma, alındı ve iptal (istemci) ─────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 22:55
    /**
     * Anahtarın KENDİ açtığı işler (eski önce). Yalnız `completed` işte sonuç (result) ve ölçüleri (result_meta) döner.
     * Tek yanıttaki sonuç baytı list_budget_bytes ile sınırlıdır; sınır ya da limit dolduysa "more": true.
     *
     * @return array{jobs: list<array>, more: bool}
     */
    public function listForKey(AiKey $key, ?string $status = null, int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $rows = PromptJob::query()
            ->where('ai_key_id', $key->id)
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->orderBy('id')
            ->limit($limit + 1)
            ->get(self::SUMMARY_COLUMNS);

        $more = $rows->count() > $limit;
        $budget = max(1, (int) config('istem_isleri.list_budget_bytes', 8388608));
        $used = 0;
        $jobs = [];
        foreach ($rows->take($limit) as $job) {
            $row = self::summary($job);
            if ($job->status === PromptJob::COMPLETED) {
                // Sonuç tek tek çözülür: bütün sonuçlar aynı anda belleğe alınmaz
                $result = PromptJob::query()->whereKey($job->id)->value('result');
                $size = strlen((string) $result);
                if ($jobs !== [] && $used + $size > $budget) {
                    $more = true;
                    break;
                }
                $used += $size;
                $row['result'] = $result;
                $row['result_meta'] = $job->result_meta;
            }
            $jobs[] = $row;
        }

        return ['jobs' => $jobs, 'more' => $more];
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** Anahtarın kendi işi (içerik yok) ya da 404. Deneme sayıları duruma göre. */
    public function show(AiKey $key, int $id): array
    {
        $job = PromptJob::query()->where('ai_key_id', $key->id)->whereKey($id)->first(self::SUMMARY_COLUMNS);
        if (! $job) {
            throw new PromptJobException(404, 'not_found', 'İş bulunamadı.');
        }
        $byStatus = PromptJobAttempt::query()->where('prompt_job_id', $job->id)
            ->selectRaw('status, COUNT(*) AS adet')->groupBy('status')->pluck('adet', 'status');

        return self::summary($job) + ['attempts' => [
            'total' => (int) $byStatus->sum(),
            'active' => (int) ($byStatus[PromptJobAttempt::ACTIVE] ?? 0),
            'completed' => (int) ($byStatus[PromptJobAttempt::COMPLETED] ?? 0),
            'released' => (int) ($byStatus[PromptJobAttempt::RELEASED] ?? 0),
            'expired' => (int) ($byStatus[PromptJobAttempt::EXPIRED] ?? 0),
        ]];
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * İstemcinin "aldım" bildirimi: yalnız completed → acknowledged. Aynı sonuç (outcome) tekrarı 200; farklısı 409;
     * başka durumdaki iş 409. İçeriği silinmiş işte sonuç yazılır ama not YAZILMAZ (silinen veri geri gelmez).
     *
     * @throws PromptJobException
     */
    public function ack(AiKey $key, int $id, string $outcome, ?string $note = null): PromptJob
    {
        if (! in_array($outcome, PromptJob::ACK_OUTCOMES, true)) {
            throw new PromptJobException(422, 'invalid_outcome', 'outcome uygulandi ya da reddedildi olmalı.');
        }

        return DB::transaction(function () use ($key, $id, $outcome, $note) {
            $job = PromptJob::query()->where('ai_key_id', $key->id)->whereKey($id)->lockForUpdate()->first(self::SUMMARY_COLUMNS);
            if (! $job) {
                throw new PromptJobException(404, 'not_found', 'İş bulunamadı.');
            }
            if ($job->status === PromptJob::ACKNOWLEDGED) {
                if ($job->ack_outcome === $outcome) {
                    return $job;
                }
                throw new PromptJobException(409, 'ack_conflict', 'Bu iş başka bir sonuçla alındı bildirilmiş.');
            }
            if ($job->status !== PromptJob::COMPLETED) {
                throw new PromptJobException(409, 'not_completed', 'Yalnız tamamlanmış işe alındı bildirilir (durum: '.$job->status.').');
            }
            $job->forceFill([
                'status' => PromptJob::ACKNOWLEDGED,
                'ack_outcome' => $outcome,
                'ack_note' => $job->purged_at === null && $note !== null && $note !== '' ? mb_substr($note, 0, 500) : null,
                'acknowledged_at' => now(),
            ])->save();

            return $job;
        });
    }

    // Guncelleme Tarihi: 12.12.2026 23:34
    /**
     * İptal: queued ve running → cancelled; içerik hemen silinir. Çalışan deneme sonraki yenilemede (ya da sonuçta) 409
     * lease_lost alır. Zaten iptal edilmiş iş için 200; bitmiş iş 409.
     *
     * @throws PromptJobException
     */
    public function cancel(AiKey $key, int $id): PromptJob
    {
        return DB::transaction(function () use ($key, $id) {
            $job = PromptJob::query()->where('ai_key_id', $key->id)->whereKey($id)->lockForUpdate()->first(self::SUMMARY_COLUMNS);
            if (! $job) {
                throw new PromptJobException(404, 'not_found', 'İş bulunamadı.');
            }
            if ($job->status === PromptJob::CANCELLED) {
                return $job;
            }
            if (! in_array($job->status, PromptJob::PENDING_STATUSES, true)) {
                throw new PromptJobException(409, 'not_cancellable', 'Yalnız sıradaki ya da çalışan iş iptal edilir (durum: '.$job->status.').');
            }
            $job->status = PromptJob::CANCELLED;
            $this->dropContent($job);
            $job->save();

            return $job;
        });
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /** İstemciye giden iş özeti: içerik, özet ve anahtar yok. */
    public static function summary(PromptJob $job): array
    {
        return [
            'id' => $job->id,
            'project_id' => $job->project_id,
            'idempotency_key' => $job->idempotency_key,
            'type' => $job->type,
            'status' => $job->status,
            'model' => $job->model,
            'effort' => $job->effort,
            'output' => $job->output,
            'claims_count' => (int) $job->claims_count,
            'model_failures' => (int) $job->model_failures,
            'last_error_class' => $job->last_error_class,
            'created_at' => $job->created_at?->toIso8601String(),
            'available_at' => $job->available_at?->toIso8601String(),
            'expires_at' => $job->expires_at?->toIso8601String(),
            'completed_at' => $job->completed_at?->toIso8601String(),
            'ack_outcome' => $job->ack_outcome,
            'ack_note' => $job->ack_note,
            'acknowledged_at' => $job->acknowledged_at?->toIso8601String(),
            'purged' => $job->purged_at !== null,
        ];
    }

    // ── Bakım (istem:bakim) ──────────────────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 23:34
    /** Sırada bekleyip expires_at'i geçen işler `expired` olur ve içerikleri hemen silinir. Dönüş: sayı. */
    public function expireQueued(): int
    {
        $now = now();
        $ids = PromptJob::query()->where('status', PromptJob::QUEUED)->where('expires_at', '<=', $now)
            ->orderBy('id')->limit(500)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        return PromptJob::query()->whereIn('id', $ids)->where('status', PromptJob::QUEUED)->update([
            'status' => PromptJob::EXPIRED,
            'system' => null, 'message' => null, 'result' => null, 'ack_note' => null,
            'purged_at' => $now,
            'updated_at' => $now,
        ]);
    }

    // Guncelleme Tarihi: 12.12.2026 23:40
    /**
     * Saklama süresi (docs/ISTEM-ISI.md 3.3): ack'ten retention_after_ack_days sonra ya da her durumda açılıştan
     * retention_max_days sonra system, message, result ve ack_note NULL olur, purged_at dolar. Sayaçlar ve zamanlar kalır.
     * Bayrak kapalıyken de çalışır (istem:bakim).
     */
    public function purge(): int
    {
        $now = now();
        $afterAck = $now->copy()->subDays(max(0, (int) config('istem_isleri.retention_after_ack_days', 7)));
        $absolute = $now->copy()->subDays(max(1, (int) config('istem_isleri.retention_max_days', 14)));

        $count = 0;
        for ($round = 0; $round < 20; $round++) {
            $ids = PromptJob::query()
                ->whereNull('purged_at')
                ->where(fn ($q) => $q->where('acknowledged_at', '<=', $afterAck)->orWhere('created_at', '<=', $absolute))
                ->orderBy('id')
                ->limit(500)
                ->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            $count += PromptJob::query()->whereIn('id', $ids)->whereNull('purged_at')
                ->update(['system' => null, 'message' => null, 'result' => null, 'ack_note' => null, 'purged_at' => $now, 'updated_at' => $now]);
        }

        return $count;
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    /**
     * Kuyruk uyarısı (docs/ISTEM-ISI.md 3.9): istem projesinde açılışından queue_alarm_minutes uzun süredir bitmemiş
     * (queued ya da running) iş varsa sahibine tek özet mesaj. Ölçü işin açılışıdır (denemeler düşse de susmaz); runner
     * nabzı gelse de çalışır. Aynı proje için en çok queue_alarm_repeat_minutes'ta bir; bekleme yalnız mesaj GİTTİYSE
     * başlar. Mesajda içerik yoktur. Dönüş: gönderilen mesaj sayısı. İşlem dışında çağrılır (Telegram dış çağrıdır).
     */
    public function queueAlarm(): int
    {
        $minutes = max(1, (int) config('istem_isleri.queue_alarm_minutes', 30));
        $rows = PromptJob::query()
            ->whereIn('status', PromptJob::PENDING_STATUSES)
            ->where('created_at', '<=', now()->subMinutes($minutes))
            ->whereIn('project_id', Project::query()->where('kind', Project::KIND_PROMPT)->select('id'))
            ->selectRaw('project_id, COUNT(*) AS bekleyen, MIN(id) AS en_eski')
            ->groupBy('project_id')
            ->get();

        $sent = 0;
        foreach ($rows as $row) {
            $cacheKey = 'istem-isleri:kuyruk-uyarisi:'.$row->project_id;
            if (Cache::has($cacheKey)) {
                continue;
            }
            $project = Project::query()->find($row->project_id);
            $oldest = PromptJob::query()->whereKey($row->en_eski)
                ->first(['id', 'status', 'claims_count', 'model_failures', 'last_error_class']);
            if (! $project || ! $oldest) {
                continue;
            }

            if ($this->notifier->notifyProjectOwner($project, $this->alarmMessage($project, $oldest, (int) $row->bekleyen, $minutes))) {
                Cache::put($cacheKey, true, now()->addMinutes(max(1, (int) config('istem_isleri.queue_alarm_repeat_minutes', 60))));
                $sent++;
            }
        }

        return $sent;
    }

    // Guncelleme Tarihi: 12.12.2026 22:55
    private function alarmMessage(Project $project, PromptJob $oldest, int $count, int $minutes): string
    {
        $tz = (string) config('zamanli.default_timezone', 'Europe/Istanbul');
        $seen = $project->runner_last_seen_at?->copy()->setTimezone($tz)->format('d.m H:i') ?? 'hiç görülmedi';

        return "⏳ <b>İstem işleri bekliyor</b> — ".e($project->name)."\n"
            ."{$count} iş {$minutes} dakikadan uzun süredir bitmedi.\n"
            .'En eski: #'.$oldest->id.' · durum: '.e($oldest->status)
            .' · alış: '.(int) $oldest->claims_count.'/'.(int) config('istem_isleri.max_claims', 6)
            .' · model hatası: '.(int) $oldest->model_failures.'/'.(int) config('istem_isleri.max_model_failures', 3)
            .' · son hata: '.e($oldest->last_error_class ?? '—')."\n"
            .'Runner son görülme: '.e($seen);
    }

    // ── İç ───────────────────────────────────────────────────────────────────

    // Guncelleme Tarihi: 12.12.2026 22:55
    private function newKey(): string
    {
        return PromptJobAttempt::KEY_PREFIX.bin2hex(random_bytes(24));
    }
}
