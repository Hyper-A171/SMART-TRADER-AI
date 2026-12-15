<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'telegram_link_id',
    'event_type',
    'dedup_key',
    'status',
    'attempts',
    'http_status',
    'error_message',
    'message_preview',
    'sent_at',
])]
class TelegramNotificationLog extends Model
{
    public const DASHBOARD_ONLY = ['PROVIDER_DATA_RECOVERED'];

    public static function isDashboardOnly(string $eventType): bool
    {
        return in_array($eventType, self::DASHBOARD_ONLY, true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'http_status' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(TelegramLink::class, 'telegram_link_id');
    }
}
