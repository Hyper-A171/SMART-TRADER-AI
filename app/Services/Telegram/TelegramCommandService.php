<?php

namespace App\Services\Telegram;

use App\Enums\PositionStatus;
use App\Models\LearningAlert;
use App\Models\PaperPortfolio;
use App\Models\PaperPosition;
use App\Models\TelegramLink;
use App\Models\TelegramNotificationLog;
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
                'reply' => $this->buildStatusMessage($user, $argument),
            ],
            '/portfolio' => [
                'status' => 'PROCESSED',
                'command' => '/portfolio',
                'user_id' => $user->id,
                'reply' => $this->buildPortfolioMessage($user, $argument),
            ],
            '/positions' => [
                'status' => 'PROCESSED',
                'command' => '/positions',
                'user_id' => $user->id,
                'reply' => $this->buildPositionsMessage($user, $argument),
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
                'reply' => $this->pauseOwnPortfolio($user, $argument),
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
            '/status [live|demo|#id] — Paper safety & automation status',
            '/portfolio [live|demo|#id] — Portfolio balance & P&L',
            '/positions [live|demo|#id] — Open paper positions with SL/Target',
            '/alerts — Unread learning & system alerts',
            '/pause [live|demo|all|#id] — Pause new automated entries',
            '/unlink — Unlink this Telegram chat',
            '/help — Show this help message',
        ]);
    }

    private function resolveTargetPortfolio(User $user, string $argument = ''): ?PaperPortfolio
    {
        $arg = strtolower(trim($argument));
        if ($arg === '') {
            return $this->portfolioService->getOrCreateDefaultPortfolio($user);
        }

        $baseQuery = $user->paperPortfolios()
            ->where('is_active', true)
            ->where('is_paper_only', true);

        if (preg_match('/^#?(\d+)$/', $arg, $m) === 1) {
            return (clone $baseQuery)->where('id', (int) $m[1])->first();
        }

        $modeMap = [
            'live' => 'LIVE_MARKET_PAPER',
            'live_market_paper' => 'LIVE_MARKET_PAPER',
            'demo' => 'DEMO',
            'replay' => 'HISTORICAL_REPLAY',
            'historical_replay' => 'HISTORICAL_REPLAY',
        ];

        if (isset($modeMap[$arg])) {
            return (clone $baseQuery)->where('data_mode', $modeMap[$arg])->orderBy('id')->first();
        }

        return null;
    }

    private function buildStatusMessage(User $user, string $argument = ''): string
    {
        $portfolio = $this->resolveTargetPortfolio($user, $argument);
        if ($portfolio === null) {
            return sprintf('No active owned paper portfolio matched "%s". Try /status live, /status demo, or /status.', $argument);
        }

        $globalStop = $this->controlService->isGlobalEmergencyStopped();
        $envRunner = $this->controlService->isEnvironmentRunnerEnabled();
        $portfolioCount = $user->paperPortfolios()->where('is_active', true)->where('is_paper_only', true)->count();

        $lines = [
            sprintf('Status for %s (#%d %s)', $user->name, $portfolio->id, $portfolio->name),
            sprintf('Data Mode: %s | Paper Only: %s', (string) $portfolio->data_mode, config('trading.paper_only', true) ? 'YES' : 'NO'),
            sprintf('Real Trading: %s', config('trading.real_trading_enabled', false) ? 'ENABLED' : 'DISABLED'),
            sprintf('Environment Runner: %s', $envRunner ? 'ENABLED' : 'STANDBY (OFF)'),
            sprintf('Portfolio Automation: %s', ($portfolio->automation_enabled && ! $portfolio->automation_paused) ? 'ACTIVE' : ($portfolio->automation_paused ? 'PAUSED' : 'OFF')),
            sprintf('Emergency Stop: %s', ($globalStop || $portfolio->emergency_stop_active) ? 'ACTIVE' : 'CLEAR'),
        ];

        if ($portfolioCount > 1 && trim($argument) === '') {
            $lines[] = sprintf('Tip: You have %d active portfolios. Use /status live or /status demo to switch view.', $portfolioCount);
        }

        return implode("\n", $lines);
    }

    private function buildPortfolioMessage(User $user, string $argument = ''): string
    {
        $portfolio = $this->resolveTargetPortfolio($user, $argument);
        if ($portfolio === null) {
            return sprintf('No active owned paper portfolio matched "%s".', $argument);
        }

        $summary = $this->portfolioService->getSummary($portfolio);

        return implode("\n", [
            sprintf('PAPER | Portfolio #%d: %s (%s)', $portfolio->id, $portfolio->name, (string) $portfolio->data_mode),
            sprintf('Equity: ₹%.2f | Cash: ₹%.2f', $summary['total_portfolio_value'], $summary['available_cash']),
            sprintf('Invested: ₹%.2f | Reserved: ₹%.2f', $summary['invested_capital'], $summary['reserved_cash']),
            sprintf('Realised P&L: ₹%.2f | Unrealised P&L: ₹%.2f', $summary['realised_pnl'], $summary['unrealised_pnl']),
            sprintf('Daily P&L: ₹%.2f (Loss cap used: %.1f%%)', $summary['daily_pnl'], $summary['daily_loss_used_pct']),
            sprintf('Open Positions: %d | Closed Trades: %d', $summary['open_positions_count'], $summary['total_trades']),
        ]);
    }

    private function buildPositionsMessage(User $user, string $argument = ''): string
    {
        $portfolio = $this->resolveTargetPortfolio($user, $argument);
        if ($portfolio === null) {
            return sprintf('No active owned paper portfolio matched "%s".', $argument);
        }

        $positions = PaperPosition::query()
            ->with('instrument')
            ->where('portfolio_id', $portfolio->id)
            ->where('status', PositionStatus::Open->value)
            ->orderBy('id')
            ->limit(10)
            ->get();

        if ($positions->isEmpty()) {
            return sprintf('No open paper positions in #%d %s (%s).', $portfolio->id, $portfolio->name, (string) $portfolio->data_mode);
        }

        $lines = [sprintf('PAPER | Open Positions (#%d %s | %s):', $portfolio->id, $portfolio->name, (string) $portfolio->data_mode)];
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
            ->whereNotIn('alert_type', TelegramNotificationLog::DASHBOARD_ONLY)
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

    private function pauseOwnPortfolio(User $user, string $argument = ''): string
    {
        $arg = strtolower(trim($argument));
        if ($arg === 'all') {
            $portfolios = $user->paperPortfolios()
                ->where('is_active', true)
                ->where('is_paper_only', true)
                ->get();

            foreach ($portfolios as $portfolio) {
                $this->controlService->pauseNewEntries($portfolio, 'Paused defensively by authenticated owner via Telegram /pause all.');
            }

            return sprintf('New automated paper entries paused across all %d active portfolio(s). SL/Target checks require fresh prices.', $portfolios->count());
        }

        $portfolio = $this->resolveTargetPortfolio($user, $argument);
        if ($portfolio === null) {
            return sprintf('No active owned paper portfolio matched "%s". Try /pause all, /pause live, or /pause.', $argument);
        }

        $this->controlService->pauseNewEntries($portfolio, 'Paused defensively by authenticated owner via Telegram /pause.');

        return sprintf('New automated paper entries paused for portfolio "#%d %s" (%s). SL/Target checks require fresh prices.', $portfolio->id, $portfolio->name, (string) $portfolio->data_mode);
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
