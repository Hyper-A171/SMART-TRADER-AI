<?php

namespace App\Console\Commands;

use App\Exceptions\PaperOrderRejectedException;
use App\Models\PaperOrder;
use App\Models\PaperPortfolio;
use App\Services\Trading\ManualPaperTradingEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ConcurrencyWorkerCommand extends Command
{
    protected $signature = 'trading:concurrency-worker
        {--worker-id=W1 : Unique worker identifier}
        {--action=place_order : Worker action (place_order, cancel_order, deadlock_hold_order, deadlock_cancel_retry)}
        {--barrier=0 : Target microsecond timestamp barrier for synchronized execution}
        {--payload= : Base64-encoded JSON payload}';

    protected $description = 'Testing-only isolated multi-process worker for verifying real MariaDB/MySQL row locking, concurrency, and deadlock recovery.';

    public function handle(ManualPaperTradingEngine $engine): int
    {
        if (! app()->environment('testing')) {
            $this->line(json_encode(['ok' => false, 'error' => 'Concurrency worker may run only in testing environment.']));

            return self::FAILURE;
        }

        $driver = DB::connection()->getDriverName();
        $dbName = (string) DB::connection()->getDatabaseName();
        if ($driver !== 'mysql' || ($dbName !== 'u223765582_sta_test' && ! str_ends_with($dbName, '_test'))) {
            $this->line(json_encode([
                'ok' => false,
                'error' => sprintf('Blocked: concurrency worker requires isolated *_test MySQL/MariaDB database (got %s:%s).', $driver, $dbName),
            ]));

            return self::FAILURE;
        }

        $workerId = (string) $this->option('worker-id');
        $action = (string) $this->option('action');
        $barrier = (float) $this->option('barrier');
        $payloadRaw = base64_decode((string) $this->option('payload'), true);
        $payload = is_string($payloadRaw) ? (json_decode($payloadRaw, true) ?? []) : [];

        $connInfo = DB::selectOne('SELECT CONNECTION_ID() AS cid');
        $dbConnectionId = (int) ($connInfo->cid ?? 0);

        if ($barrier > 0.0) {
            $waitUs = (int) round(($barrier - microtime(true)) * 1_000_000);
            if ($waitUs > 0 && $waitUs <= 15_000_000) {
                usleep($waitUs);
            }
        }

        $exitCode = self::SUCCESS;
        $startedUs = microtime(true);
        $result = [
            'worker_id' => $workerId,
            'action' => $action,
            'pid' => getmypid(),
            'db_connection_id' => $dbConnectionId,
            'db_name' => $dbName,
            'barrier_target' => $barrier,
            'started_at_us' => $startedUs,
            'ok' => false,
            'order_id' => null,
            'status' => null,
            'exception_class' => null,
            'error_message' => null,
        ];

        try {
            if ($action === 'place_order') {
                $portfolio = PaperPortfolio::query()->findOrFail((int) ($payload['portfolio_id'] ?? 0));
                $order = $engine->placeOrder($portfolio, (array) ($payload['order'] ?? []));
                $result['ok'] = true;
                $result['order_id'] = $order->id;
                $result['status'] = $order->status->value;
            } elseif ($action === 'cancel_order') {
                $order = PaperOrder::query()->findOrFail((int) ($payload['order_id'] ?? 0));
                $cancelled = $engine->cancelOrder($order, 'Concurrent cancel worker '.$workerId);
                $result['ok'] = true;
                $result['order_id'] = $cancelled->id;
                $result['status'] = $cancelled->status->value;
            } elseif ($action === 'deadlock_hold_order') {
                // Intentionally acquire lock in reverse order (Order -> Portfolio) in raw TX to provoke
                // a genuine MariaDB Error 1213 deadlock against a concurrent engine worker.
                $orderId = (int) ($payload['order_id'] ?? 0);
                $portfolioId = (int) ($payload['portfolio_id'] ?? 0);
                $holdMs = (int) ($payload['hold_ms'] ?? 1100);
                $txAttempt = 0;

                DB::transaction(function () use ($orderId, $portfolioId, $holdMs, &$result, &$txAttempt): void {
                    $txAttempt++;
                    DB::select('SELECT id FROM paper_orders WHERE id = ? FOR UPDATE', [$orderId]);
                    usleep($holdMs * 1000);
                    DB::select('SELECT id FROM paper_portfolios WHERE id = ? FOR UPDATE', [$portfolioId]);
                    $result['ok'] = true;
                    $result['order_id'] = $orderId;
                    $result['tx_attempts'] = $txAttempt;
                    $result['deadlock_recovered'] = $txAttempt > 1;
                    $result['status'] = 'LOCK_HELD_COMPLETED';
                }, 5);
            } elseif ($action === 'deadlock_cancel_retry') {
                // Wait briefly so deadlock_hold_order grabs Order lock first, then enter engine cancelOrder
                // (which locks Portfolio first, causing InnoDB ABBA deadlock on deadlock_hold_order or retry here).
                usleep(((int) ($payload['delay_ms'] ?? 250)) * 1000);
                $order = PaperOrder::query()->findOrFail((int) ($payload['order_id'] ?? 0));
                $cancelled = $engine->cancelOrder($order, 'Deadlock recovery test '.$workerId);
                $result['ok'] = true;
                $result['order_id'] = $cancelled->id;
                $result['status'] = $cancelled->status->value;
            } else {
                $result['error_message'] = 'Unknown concurrency action: '.$action;
                $exitCode = self::FAILURE;
            }
        } catch (PaperOrderRejectedException $e) {
            $result['exception_class'] = $e::class;
            $result['error_message'] = $e->getMessage();
            $result['order_id'] = $e->order->id;
            $result['status'] = $e->order->status->value;
        } catch (Throwable $e) {
            $result['exception_class'] = $e::class;
            $result['error_message'] = $e->getMessage();
            $exitCode = self::FAILURE;
        }

        $result['finished_at_us'] = microtime(true);
        $result['duration_ms'] = round(($result['finished_at_us'] - $startedUs) * 1000.0, 2);

        $this->line(json_encode($result, JSON_UNESCAPED_UNICODE));

        return $exitCode;
    }
}
