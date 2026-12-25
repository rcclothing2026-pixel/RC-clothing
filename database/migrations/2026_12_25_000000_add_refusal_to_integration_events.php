<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * StoqS's «no» is kept with the outbox row (App\Services\StockKeeping\StoqsRefusals). What it refused
 * before this was told already, by the message that forgot it on every deploy: not told again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integration_events', function (Blueprint $table) {
            $table->string('refusal', 60)->nullable();
            $table->timestamp('refusal_told_at')->nullable();
        });

        DB::table('integration_events')
            ->whereIn('type', ['sale.created', 'sale.returned'])->whereIn('status', ['failed', 'blocked', 'dead'])
            ->orderBy('id')->each(function (object $row) {
                $error = (string) $row->last_error;
                if (preg_match('/"code"\s*:\s*"([a-z_]{1,60})"/', $error, $m) && preg_match('/status code 4(?!01|08|25|29)\d\d/', $error)) {
                    $code = $m[1];
                } elseif (preg_match('/status code (4(?!01|08|25|29)\d\d)/', $error, $m)) {
                    $code = 'http_'.$m[1];
                } elseif ($row->type === 'sale.returned' && $row->status === 'dead') {
                    $code = preg_match('/^([a-z_]{1,60}):/', $error, $m) ? $m[1] : 'refused';
                } elseif (preg_match('/^HTTP 4(?!01|08|25|29)\d\d ([a-z_]{1,60}):/', $error, $m)) {
                    $code = $m[1];   // written by this version, before a rollback
                } elseif ($row->type === 'sale.created' && $row->attempts >= 100 && $row->created_at < now()->subDays(14)->toDateTimeString()
                    && preg_match('/cURL error|Circuit is open|status code (408|425|429|5\d\d)/', $error)) {
                    // Hundreds of tries over weeks: only its last one met an outage. A person decides, so it is told.
                    $code = 'refused';
                    $row->attempts = 0;
                } else {
                    return;
                }
                DB::table('integration_events')->where('id', $row->id)->update([
                    'refusal' => $code,
                    'refusal_told_at' => $row->attempts >= 3 || $row->status === 'dead' ? now() : null,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('integration_events', fn (Blueprint $table) => $table->dropColumn(['refusal', 'refusal_told_at']));
    }
};
