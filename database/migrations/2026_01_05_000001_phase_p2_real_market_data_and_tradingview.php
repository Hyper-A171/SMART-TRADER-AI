<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instruments', function (Blueprint $table): void {
            if (! Schema::hasColumn('instruments', 'provider_code')) {
                $table->string('provider_code', 32)->nullable()->after('exchange');
            }
            if (! Schema::hasColumn('instruments', 'provider_instrument_id')) {
                $table->string('provider_instrument_id', 80)->nullable()->after('provider_code');
            }
            if (! Schema::hasColumn('instruments', 'instrument_type')) {
                $table->string('instrument_type', 24)->default('EQ')->after('series');
            }
            if (! Schema::hasColumn('instruments', 'data_source')) {
                $table->string('data_source', 40)->default('demo')->after('is_demo_data');
            }
            if (! Schema::hasColumn('instruments', 'last_synced_at')) {
                $table->timestamp('last_synced_at')->nullable()->after('price_updated_at');
            }
        });

        if (! Schema::hasIndex('instruments', 'instruments_provider_map_idx')) {
            Schema::table('instruments', function (Blueprint $table): void {
                $table->index(['provider_code', 'provider_instrument_id'], 'instruments_provider_map_idx');
            });
        }

        Schema::table('market_candles', function (Blueprint $table): void {
            if (! Schema::hasColumn('market_candles', 'candle_end_time')) {
                $table->dateTime('candle_end_time')->nullable()->after('candle_time');
            }
            if (! Schema::hasColumn('market_candles', 'provider')) {
                $table->string('provider', 32)->nullable()->after('source');
            }
            if (! Schema::hasColumn('market_candles', 'is_completed')) {
                $table->boolean('is_completed')->default(true)->after('is_demo');
            }
            if (! Schema::hasColumn('market_candles', 'is_adjusted')) {
                $table->boolean('is_adjusted')->default(false)->after('is_completed');
            }
            if (! Schema::hasColumn('market_candles', 'adjustment_factor')) {
                $table->decimal('adjustment_factor', 12, 6)->nullable()->after('is_adjusted');
            }
            if (! Schema::hasColumn('market_candles', 'quality_status')) {
                $table->string('quality_status', 24)->default('VALID')->after('adjustment_factor');
            }
            if (! Schema::hasColumn('market_candles', 'ingested_at')) {
                $table->timestamp('ingested_at')->nullable()->after('quality_status');
            }
        });

        // Create replacement composite unique/index starting with `instrument_id` BEFORE dropping
        // `candles_inst_tf_time_unique`, so MySQL/MariaDB FK `instrument_id` always retains an index.
        if (! Schema::hasIndex('market_candles', 'candles_inst_tf_time_source_unique')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->unique(
                    ['instrument_id', 'timeframe', 'candle_time', 'is_demo', 'source'],
                    'candles_inst_tf_time_source_unique'
                );
            });
        }

        if (! Schema::hasIndex('market_candles', 'candles_lookup_comp_idx')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->index(['instrument_id', 'timeframe', 'is_demo', 'is_completed', 'candle_time'], 'candles_lookup_comp_idx');
            });
        }

        if (Schema::hasIndex('market_candles', 'candles_inst_tf_time_unique')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->dropUnique('candles_inst_tf_time_unique');
            });
        }

        if (! Schema::hasColumn('paper_orders', 'data_mode')) {
            Schema::table('paper_orders', function (Blueprint $table): void {
                $table->string('data_mode', 24)->default('DEMO')->after('execution_mode');
            });
        }
        if (! Schema::hasColumn('paper_orders', 'data_source')) {
            Schema::table('paper_orders', function (Blueprint $table): void {
                $table->string('data_source', 40)->nullable()->after('data_mode');
            });
        }

        if (! Schema::hasColumn('paper_positions', 'data_mode')) {
            Schema::table('paper_positions', function (Blueprint $table): void {
                $table->string('data_mode', 24)->default('DEMO')->after('status');
            });
        }
        if (! Schema::hasColumn('paper_positions', 'data_source')) {
            Schema::table('paper_positions', function (Blueprint $table): void {
                $table->string('data_source', 40)->nullable()->after('data_mode');
            });
        }

        if (! Schema::hasColumn('paper_trades', 'data_mode')) {
            Schema::table('paper_trades', function (Blueprint $table): void {
                $table->string('data_mode', 24)->default('DEMO')->after('exit_reason');
            });
        }
        if (! Schema::hasColumn('paper_trades', 'data_source')) {
            Schema::table('paper_trades', function (Blueprint $table): void {
                $table->string('data_source', 40)->nullable()->after('data_mode');
            });
        }

        if (! Schema::hasTable('market_data_provider_connections')) {
            Schema::create('market_data_provider_connections', function (Blueprint $table): void {
                $table->id();
                $table->string('provider_code', 32)->unique();
                $table->string('display_name', 80);
                $table->string('auth_mode', 24)->default('oauth2');
                $table->boolean('is_enabled')->default(false);
                $table->string('connection_status', 32)->default('NOT_CONNECTED');
                $table->string('entitlement_status', 48)->default('UNKNOWN');
                $table->text('encrypted_credentials_json')->nullable();
                $table->timestamp('token_expires_at')->nullable();
                $table->timestamp('last_authenticated_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamp('last_quote_at')->nullable();
                $table->timestamp('last_completed_candle_at')->nullable();
                $table->unsignedInteger('api_error_count')->default(0);
                $table->unsignedInteger('rate_limit_remaining')->nullable();
                $table->timestamp('rate_limit_reset_at')->nullable();
                $table->string('websocket_status', 32)->default('UNAVAILABLE_ON_SHARED_HOSTING');
                $table->unsignedInteger('last_latency_ms')->nullable();
                $table->text('last_error')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('market_data_sync_runs')) {
            Schema::create('market_data_sync_runs', function (Blueprint $table): void {
                $table->id();
                $table->string('provider_code', 32);
                $table->string('sync_type', 32);
                $table->string('status', 24);
                $table->string('timeframe', 16)->nullable();
                $table->unsignedInteger('records_fetched')->default(0);
                $table->unsignedInteger('records_upserted')->default(0);
                $table->unsignedInteger('records_rejected')->default(0);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->json('summary_json')->nullable();
                $table->text('error_message')->nullable();
                $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at');
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();

                $table->index(['provider_code', 'sync_type', 'created_at'], 'sync_runs_prov_type_idx');
            });
        }

        if (! Schema::hasTable('market_quotes')) {
            Schema::create('market_quotes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
                $table->string('provider_code', 32);
                $table->string('data_source', 40);
                $table->decimal('last_price', 16, 4);
                $table->decimal('open_price', 16, 4)->nullable();
                $table->decimal('high_price', 16, 4)->nullable();
                $table->decimal('low_price', 16, 4)->nullable();
                $table->decimal('close_price', 16, 4)->nullable();
                $table->unsignedBigInteger('volume')->default(0);
                $table->decimal('bid_price', 16, 4)->nullable();
                $table->decimal('ask_price', 16, 4)->nullable();
                $table->unsignedInteger('bid_qty')->nullable();
                $table->unsignedInteger('ask_qty')->nullable();
                $table->string('market_status', 24)->default('OPEN');
                $table->string('freshness_status', 24)->default('DELAYED');
                $table->timestamp('exchange_timestamp')->nullable();
                $table->timestamp('provider_timestamp')->nullable();
                $table->timestamp('received_at');
                $table->boolean('is_demo')->default(false);
                $table->timestamps();

                $table->unique(['instrument_id', 'provider_code'], 'market_quotes_inst_prov_unique');
                $table->index(['freshness_status', 'received_at'], 'market_quotes_fresh_idx');
            });
        }

        if (! Schema::hasTable('market_data_quality_logs')) {
            Schema::create('market_data_quality_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('provider_code', 32);
                $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
                $table->string('symbol', 32)->nullable();
                $table->string('timeframe', 16)->nullable();
                $table->string('rejection_code', 48);
                $table->text('reason');
                $table->json('sanitized_payload')->nullable();
                $table->timestamp('detected_at');
                $table->timestamps();

                $table->index(['rejection_code', 'detected_at'], 'md_quality_code_time_idx');
            });
        }

        if (! Schema::hasTable('tradingview_webhook_events')) {
            Schema::create('tradingview_webhook_events', function (Blueprint $table): void {
                $table->id();
                $table->string('event_id', 120)->unique();
                $table->string('provider_mode', 24)->default('NATIVE_SECRET');
                $table->string('auth_status', 24);
                $table->string('processing_status', 24);
                $table->string('symbol', 32)->nullable();
                $table->string('exchange', 16)->nullable();
                $table->string('timeframe', 16)->nullable();
                $table->string('action', 16)->nullable();
                $table->string('strategy_code', 64)->nullable();
                $table->string('schema_version', 16)->nullable();
                $table->decimal('signal_price', 16, 4)->nullable();
                $table->timestamp('candle_timestamp')->nullable();
                $table->timestamp('alert_timestamp')->nullable();
                $table->string('source_ip', 45)->nullable();
                $table->string('payload_hash', 64)->nullable();
                $table->json('sanitized_payload')->nullable();
                $table->text('rejection_reason')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('received_at');
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();

                $table->index(['processing_status', 'received_at'], 'tv_events_status_time_idx');
            });
        }

        if (! Schema::hasTable('external_strategy_signals')) {
            Schema::create('external_strategy_signals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('webhook_event_id')->nullable()->constrained('tradingview_webhook_events')->nullOnDelete();
                $table->foreignId('portfolio_id')->nullable()->constrained('paper_portfolios')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->foreignId('instrument_id')->nullable()->constrained('instruments')->nullOnDelete();
                $table->foreignId('strategy_id')->nullable()->constrained('trading_strategies')->nullOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
                $table->string('source', 32)->default('TRADINGVIEW');
                $table->string('timeframe', 16);
                $table->string('external_action', 16);
                $table->string('internal_action', 16)->nullable();
                $table->string('cross_validation_status', 24);
                $table->boolean('shadow_mode')->default(true);
                $table->string('execution_status', 24);
                $table->decimal('signal_price', 16, 4)->nullable();
                $table->decimal('proposed_stop_loss', 16, 4)->nullable();
                $table->decimal('proposed_target', 16, 4)->nullable();
                $table->string('data_source', 40)->nullable();
                $table->timestamp('candle_time')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->text('reason')->nullable();
                $table->json('details_json')->nullable();
                $table->timestamps();

                $table->index(['portfolio_id', 'execution_status'], 'ext_signals_port_status_idx');
                $table->index(['source', 'created_at'], 'ext_signals_source_created_idx');
            });
        }

        if (! Schema::hasTable('queued_strategy_signals')) {
            Schema::create('queued_strategy_signals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('portfolio_id')->constrained('paper_portfolios')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('strategy_id')->constrained('trading_strategies')->cascadeOnDelete();
                $table->foreignId('instrument_id')->constrained('instruments')->cascadeOnDelete();
                $table->foreignId('order_id')->nullable()->constrained('paper_orders')->nullOnDelete();
                $table->string('timeframe', 16);
                $table->string('action', 16);
                $table->timestamp('signal_candle_time');
                $table->decimal('signal_close_price', 16, 4);
                $table->decimal('stop_loss_price', 16, 4)->nullable();
                $table->decimal('target_price', 16, 4)->nullable();
                $table->string('data_source', 40)->nullable();
                $table->string('execution_mode', 24)->default('DEMO');
                $table->string('status', 24)->default('QUEUED');
                $table->timestamp('expires_at');
                $table->text('reason')->nullable();
                $table->timestamps();

                $table->index(['portfolio_id', 'status', 'expires_at'], 'queued_signals_port_status_idx');
                $table->unique(['portfolio_id', 'strategy_id', 'instrument_id', 'timeframe', 'signal_candle_time'], 'queued_signals_dedup_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('queued_strategy_signals');
        Schema::dropIfExists('external_strategy_signals');
        Schema::dropIfExists('tradingview_webhook_events');
        Schema::dropIfExists('market_data_quality_logs');
        Schema::dropIfExists('market_quotes');
        Schema::dropIfExists('market_data_sync_runs');
        Schema::dropIfExists('market_data_provider_connections');

        Schema::table('paper_trades', function (Blueprint $table): void {
            $table->dropColumn(['data_mode', 'data_source']);
        });

        Schema::table('paper_positions', function (Blueprint $table): void {
            $table->dropColumn(['data_mode', 'data_source']);
        });

        Schema::table('paper_orders', function (Blueprint $table): void {
            $table->dropColumn(['data_mode', 'data_source']);
        });

        if (! Schema::hasIndex('market_candles', 'candles_inst_tf_time_unique')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->unique(['instrument_id', 'timeframe', 'candle_time'], 'candles_inst_tf_time_unique');
            });
        }

        if (Schema::hasIndex('market_candles', 'candles_lookup_comp_idx')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->dropIndex('candles_lookup_comp_idx');
            });
        }

        if (Schema::hasIndex('market_candles', 'candles_inst_tf_time_source_unique')) {
            Schema::table('market_candles', function (Blueprint $table): void {
                $table->dropUnique('candles_inst_tf_time_source_unique');
            });
        }

        Schema::table('market_candles', function (Blueprint $table): void {
            $table->dropColumn([
                'candle_end_time',
                'provider',
                'is_completed',
                'is_adjusted',
                'adjustment_factor',
                'quality_status',
                'ingested_at',
            ]);
        });

        Schema::table('instruments', function (Blueprint $table): void {
            $table->dropIndex('instruments_provider_map_idx');
            $table->dropColumn([
                'provider_code',
                'provider_instrument_id',
                'instrument_type',
                'data_source',
                'last_synced_at',
            ]);
        });
    }
};
