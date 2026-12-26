<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'subscription_plan',
        'subscription_ends_at',
        'is_active',
        'terms_accepted_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'subscription_ends_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public function projects()
    {
        return $this->hasMany(Project::class, 'created_by');
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function notificationSettings()
    {
        return $this->hasOne(UserNotificationSetting::class);
    }

    /** Ayar satırı yoksa varsayılanlarla (kaydetmeden) döner. */
    public function notificationSettingsOrDefault(): UserNotificationSetting
    {
        return $this->notificationSettings ?? new UserNotificationSetting([
            'user_id' => $this->id,
            'runner_watch_enabled' => true,
            'runner_silent_minutes' => 15,
        ]);
    }

    /**
     * Platform işletmecisi: ilk yönetici hesabı. Sahipsiz (created_by NULL)
     * eski projelerin bildirimleri ve runner izlemesi ona düşer.
     */
    public static function primaryAdmin(): ?self
    {
        return static::where('role', 'admin')->orderBy('id')->first();
    }

    public function hasActiveSubscription(): bool
    {
        if (config('claw.self_hosted', true)) return true;
        if ($this->isAdmin()) return true;
        if ($this->subscription_plan === 'free') return false;
        return $this->subscription_ends_at && $this->subscription_ends_at->isFuture();
    }
}
