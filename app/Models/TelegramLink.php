<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'telegram_chat_id',
    'telegram_user_id',
    'telegram_username',
    'is_active',
    'notify_executions',
    'notify_learning_alerts',
    'notify_system_alerts',
    'notify_daily_summary',
    'verified_at',
    'unlinked_at',
    'last_interaction_at',
])]
class TelegramLink extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'notify_executions' => 'boolean',
            'notify_learning_alerts' => 'boolean',
            'notify_system_alerts' => 'boolean',
            'notify_daily_summary' => 'boolean',
            'verified_at' => 'datetime',
            'unlinked_at' => 'datetime',
            'last_interaction_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function notificationLogs(): HasMany
    {
        return $this->hasMany(TelegramNotificationLog::class);
    }

    public function isVerified(): bool
    {
        return (bool) $this->is_active
            && $this->verified_at !== null
            && $this->telegram_chat_id !== null
            && $this->telegram_chat_id !== '';
    }

    public function wantsNotification(string $channel): bool
    {
        if (! $this->isVerified()) {
            return false;
        }

        return match ($channel) {
            'executions' => (bool) $this->notify_executions,
            'learning' => (bool) $this->notify_learning_alerts,
            'system' => (bool) $this->notify_system_alerts,
            'daily' => (bool) $this->notify_daily_summary,
            default => false,
        };
    }

    public function maskedChatId(): string
    {
        $raw = (string) ($this->telegram_chat_id ?? '');
        if ($raw === '') {
            return 'Not linked';
        }

        if (strlen($raw) <= 4) {
            return '***'.$raw;
        }

        return str_repeat('*', max(3, strlen($raw) - 4)).substr($raw, -4);
    }
}
