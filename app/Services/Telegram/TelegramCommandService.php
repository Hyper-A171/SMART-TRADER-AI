<?php

namespace App\Services\Telegram;

use App\Enums\PositionStatus;
use App\Models\LearningAlert;
use App\Models\PaperPosition;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Trading\AutomationControlService;
use App\Services\Trading\VirtualPortfolioService;
use Carbon\Carbon;

class TelegramCommandService
{
    public const SUPPORTED_COMMANDS = [
        '/start',
        '/help',
        '/status',
        '/portfolio',
        '/positions',
        '/alerts',
        '/pause',
        '/unlink',
    ];

    public function __construct(
        private readonly TelegramAccountLinkService $linkService,
        private readonly VirtualPortfolioService $portfolioService,
        private readonly AutomationControlService $controlService,
    ) {}

    /**
     * Parse raw message text into normalized command + argument string.
     *
     * @return array{command: string, argument: string}
     */
    public function parseCommand(string $text): array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return ['command' => '', 'argument' => ''];
        }

        $parts = preg_split('/\s+/', $trimmed, 2) ?: [];
        $rawCmd = strtolower((string) ($parts[0] ?? ''));
        $arg = trim((string) ($parts[1] ?? ''));

        // Strip @BotUsername suffix sent by Telegram clients.
        if (str_contains($rawCmd, '@')) {
            $rawCmd = explode('@', $rawCmd, 2)[0];
        }

        return ['command' => $rawCmd, 'argument' => $arg];
    }

    /**
     * Execute an incoming Telegram command strictly enforcing chat+user binding and paper-only boundaries.
     *
     * @return array{status: string, command: string, user_id: ?int, reply: string}
     */
    public function handle(
        string|int $chatId,
        string|int $telegramUserId,
        string $text,
        ?string $telegramUsername = null,
    ): array {
        $parsed = $this->parseCommand($text);
        $command = $parsed['command'];
        $argument = $parsed['argument'];
        $chatKey = trim((string) $chatId);
        $tgUserKey = trim((string) $telegramUserId);

        if ($command === '/start') {
            $res = $this->linkService->verifyAndBindFromStartCommand($argument, $chatKey, $tgUserKey, $telegramUsername);

            return [
                'status' => $res['ok'] ? 'PROCESSED' : 'REJECTED',
                'command' => '/start',
                'user_id' => $res['user']?->id,
                'reply' => $res['message'],
            ];
        }

        $link = $this->resolveVerifiedLink($chatKey, $tgUserKey);
        if ($link === null || $link->user === null) {
            return [
                'status' => 'UNAUTHORIZED',
                'command' => $command !== '' ? $command : 'UNKNOWN',
                'user_id' => null,
                'reply' => 'Unauthorized Telegram session. Link your account inside Smart Trader AI (Settings -> Telegram) using a valid verification token.',
            ];
        }

        $link->update(['last_interaction_at' => Carbon::now()]);
        $user = $link->user;

        return match ($command) {
            '/help' => [
                'status' => 'PROCESSED',
                'command' => '/help',
                'user_id' => $user->id,
                'reply' => $this->helpMessage(),
            ],
            '/status' => [
                'status' => 'PROCESSED',
                'command' => '/status',
                'user_id' => $user->id,
                'reply' => $this->buildStatusMessage($user),
            ],
            '/portfolio' => [
                'status' => 'PROCESSED',
                'command' => '/portfolio',
                'user_id' => $user->id,
                'reply' => $this->buildPortfolioMessage($user),
            ],
            '/positions' => [
                'status' => 'PROCESSED',
                'command' => '/positions',
                'user_id' => $user->id,
                'reply' => $this->buildPositionsMessage($user),
            ],
            '/alerts' => [
                'status' => 'PROCESSED',
                'command' => '/alerts',
                'user_id' => $user->id,
                'reply' => $this->buildAlertsMessage($user),
            ],
            '/pause' => [
                'status' => 'PROCESSED',
                'command' => '/pause',
                'user_id' => $user->id,
                'reply' => $this->pauseOwnPortfolio($user),
            ],
            '/unlink' => $this->handleUnlink($user),
            '/buy', '/sell', '/enable_real', '/run_auto', '/resume' => [
                'status' => 'REJECTED',
                'command' => $command,
                'user_id' => $user->id,
                'reply' => sprintf(
                    'Action blocked: %s is disabled via Telegram. Real trading is permanently OFF and automated execution cannot be enabled from Telegram.',
                    $command
                ),
            ],
            default => [
                'status' => 'REJECTED',
                'command' => $command !== '' ? $command : 'UNSUPPORTED',
                'user_id' => $user->id,
                'reply' => "Unsupported command. Send /help to see allowed commands:\n/status, /portfolio, /positions, /alerts, /pause, /unlink, /help",
            ],
        };
    }

    private function resolveVerifiedLink(string $chatId, string $telegramUserId): ?TelegramLink
    {
        if ($chatId === '' || $telegramUserId === '') {
            return null;
        }

        // Strict identity binding on both chat_id and telegram_user_id — never trust @username.
        $link = TelegramLink::query()
            ->with('user')
            ->where('telegram_chat_id', $chatId)
            ->where('telegram_user_id', $telegramUserId)
            ->where('is_active', true)
            ->whereNotNull('verified_at')
            ->first();

        return ($link !== null && $link->isVerified()) ? $link : null;
    }

    private function helpMessage(): string
    {
        return implode("\n", [
            'Smart Trader AI — Telegram Bot (PAPER ONLY)',
            'Real-money trading: PERMANENTLY DISABLED',
            '',
            'Supported commands:',
            '/status — Paper safety & automation status',
            '/portfolio — Active portfolio balance & P&L',
            '/positions — Open paper positions with SL/Target',
            '/alerts — Unread learning & system alerts',
            '/pause — Pause new automated entries on your portfolio',
            '/unlink — Unlink this Telegram chat',
            '/help — Show this help message',
        ]);
    }

    private function buildStatusMessage(User $user): string
    {
        $portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($user);
        $globalStop = $this->controlService->isGlobalEmergencyStopped();
        $envRunner = $this->controlService->isEnvironmentRunnerEnabled();

        return implode("\n", [
            sprintf('Status for %s (%s)', $user->name, $portfolio->name),
            sprintf('Data Mode: %s | Paper Only: %s', (string) $portfolio->data_mode, config('trading.paper_only', true) ? 'YES' : 'NO'),
            sprintf('Real Trading: %s', config('trading.real_trading_enabled', false) ? 'ENABLED' : 'DISABLED'),
            sprintf('Environment Runner: %s', $envRunner ? 'ENABLED' : 'STANDBY (OFF)'),
            sprintf('Portfolio Automation: %s', ($portfolio->automation_enabled && ! $portfolio->automation_paused) ? 'ACTIVE' : ($portfolio->automation_paused ? 'PAUSED' : 'OFF')),
            sprintf('Emergency Stop: %s', ($globalStop || $portfolio->emergency_stop_active) ? 'ACTIVE' : 'CLEAR'),
        ]);
    }

    private function buildPortfolioMessage(User $user): string
    {
        $portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($user);
        $summary = $this->portfolioService->getSummary($portfolio);

        return implode("\n", [
            sprintf('Portfolio: %s (%s)', $portfolio->name, (string) $portfolio->data_mode),
            sprintf('Equity: ₹%.2f | Cash: ₹%.2f', $summary['total_portfolio_value'], $summary['available_cash']),
            sprintf('Invested: ₹%.2f | Reserved: ₹%.2f', $summary['invested_capital'], $summary['reserved_cash']),
            sprintf('Realised P&L: ₹%.2f | Unrealised P&L: ₹%.2f', $summary['realised_pnl'], $summary['unrealised_pnl']),
            sprintf('Daily P&L: ₹%.2f (Loss cap used: %.1f%%)', $summary['daily_pnl'], $summary['daily_loss_used_pct']),
            sprintf('Open Positions: %d | Closed Trades: %d', $summary['open_positions_count'], $summary['total_trades']),
        ]);
    }

    private function buildPositionsMessage(User $user): string
    {
        $portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($user);
        $positions = PaperPosition::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->orderBy('id')
            ->limit(10)
            ->get();

        if ($positions->isEmpty()) {
            return sprintf('No open paper positions in %s.', $portfolio->name);
        }

        $lines = [sprintf('Open Positions (%s):', $portfolio->name)];
        foreach ($positions as $pos) {
            $symbol = $pos->instrument?->symbol ?? 'UNKNOWN';
            $sl = $pos->stop_loss_price !== null ? sprintf('₹%.2f', (float) $pos->stop_loss_price) : 'N/A';
            $target = $pos->target_price !== null ? sprintf('₹%.2f', (float) $pos->target_price) : 'N/A';
            $lines[] = sprintf(
                '- %s | Qty %d | Avg ₹%.2f | SL %s | Tgt %s | U.P&L ₹%.2f',
                $symbol,
                (int) $pos->quantity,
                (float) $pos->average_entry_price,
                $sl,
                $target,
                (float) $pos->unrealised_pnl
            );
        }

        return implode("\n", $lines);
    }

    private function buildAlertsMessage(User $user): string
    {
        $alerts = LearningAlert::query()
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->latest('id')
            ->limit(5)
            ->get();

        if ($alerts->isEmpty()) {
            return 'No unread learning or system alerts.';
        }

        $lines = ['Recent Unread Alerts:'];
        foreach ($alerts as $alert) {
            $lines[] = sprintf('- [%s] %s: %s', $alert->severity, $alert->title, mb_substr($alert->message, 0, 140));
        }

        return implode("\n", $lines);
    }

    private function pauseOwnPortfolio(User $user): string
    {
        $portfolio = $this->portfolioService->getOrCreateDefaultPortfolio($user);
        $this->controlService->pauseNewEntries($portfolio, 'Paused defensively by authenticated owner via Telegram /pause.');

        return sprintf('New automated paper entries paused for portfolio "%s". Existing SL/Target protections remain active.', $portfolio->name);
    }

    /**
     * @return array{status: string, command: string, user_id: int, reply: string}
     */
    private function handleUnlink(User $user): array
    {
        $this->linkService->unlink($user);

        return [
            'status' => 'PROCESSED',
            'command' => '/unlink',
            'user_id' => $user->id,
            'reply' => 'Your Telegram chat has been unlinked from Smart Trader AI.',
        ];
    }
}
