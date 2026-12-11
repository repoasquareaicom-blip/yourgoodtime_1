<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class AnalyticsPurchases
{
    private const SOURCES = [
        'gateway' => ['payment_transactions', 'status', 'CAPTURED', 'verified_at'],
        'future-qr' => ['future_video_manual_payments', 'status', 'VERIFIED', 'verified_at'],
        'appointment-qr' => ['astrologer_appointments', 'payment_status', 'PAID', 'paid_at'],
        'remedy-qr' => ['temple_remedy_requests', 'payment_status', 'PAID', 'paid_at'],
    ];

    public static function allowedOrigin(?string $origin): bool
    {
        return app()->isProduction() && in_array($origin, config('analytics.origins'), true);
    }

    public static function validClientId(mixed $clientId): bool
    {
        return is_string($clientId) && preg_match('/\A[0-9]{1,16}\.[0-9]{1,16}\z/', $clientId) === 1;
    }

    public function attribute(string $source, int $sourceId, string $clientId): void
    {
        if (! $this->configured() || $this->withdrawn($clientId)) {
            return;
        }

        DB::table('analytics_purchases')->insertOrIgnore([
            'source' => $source,
            'source_id' => $sourceId,
            'client_id' => $clientId,
            'created_at' => now(),
        ]);
    }

    public function withdraw(string $clientId): void
    {
        DB::transaction(function () use ($clientId): void {
            DB::table('analytics_withdrawals')->insertOrIgnore(['client_hash' => hash('sha256', $clientId)]);
            DB::table('analytics_purchases')->where('client_id', $clientId)->update(['client_id' => null]);
        });
    }

    public function deliverVerified(): int
    {
        if (! app()->isProduction() || ! $this->configured() || ! config('analytics.api_secret')) {
            return 0;
        }

        $sent = 0;
        foreach (array_keys(self::SOURCES) as $source) {
            $ids = $this->verified($source)->select('analytics.source_id')->orderBy('analytics.source_id')->limit(25)->pluck('source_id');
            foreach ($ids as $id) {
                try {
                    $sent += (int) $this->deliver($source, $id);
                } catch (Throwable) {
                    Log::warning('Unable to process a queued GA4 purchase.');
                }
            }
        }

        return $sent;
    }

    private function verified(string $source): Builder
    {
        [$table, $statusColumn, $status, $verifiedColumn] = self::SOURCES[$source];
        $query = DB::table('analytics_purchases as analytics')
            ->join($table.' as payment', 'payment.id', '=', 'analytics.source_id')
            ->where('analytics.source', $source)
            ->whereNotNull('analytics.client_id')
            ->whereNull('analytics.sent_at')
            ->where(fn (Builder $retry) => $retry->whereNull('analytics.retry_at')->orWhere('analytics.retry_at', '<=', now()))
            ->where('payment.'.$statusColumn, $status)
            ->where('payment.currency', 'INR')
            ->where('payment.'.$verifiedColumn, '>=', now()->subHours(71))
            ->select(['payment.amount_minor', 'payment.'.$verifiedColumn.' as verified_at']);

        if ($source === 'gateway') {
            $query->addSelect([
                'payment.astrologer_appointment_id', 'payment.temple_remedy_request_id',
                'payment.metadata->razorpay_payment->amount as received_amount_minor',
                'payment.metadata->razorpay_payment->currency as received_currency',
            ]);
        }

        if (in_array($source, ['appointment-qr', 'remedy-qr'], true)) {
            $foreignKey = $source === 'appointment-qr' ? 'astrologer_appointment_id' : 'temple_remedy_request_id';
            $query->where('payment.payment_method_code', 'qr_online')
                ->whereNotExists(fn (Builder $gateway) => $gateway->selectRaw('1')
                    ->from('payment_transactions as gateway')
                    ->whereColumn('gateway.'.$foreignKey, 'payment.id')
                    ->where('gateway.status', 'CAPTURED'));
        }

        return $query;
    }

    private function deliver(string $source, int $sourceId): bool
    {
        return DB::transaction(function () use ($source, $sourceId): bool {
            $record = DB::table('analytics_purchases')->where(['source' => $source, 'source_id' => $sourceId]);
            $clientId = (clone $record)->lockForUpdate()->first()?->client_id;
            if ($clientId === null) {
                return false;
            }
            if ($this->withdrawn($clientId)) {
                $record->update(['client_id' => null]);

                return false;
            }

            $payment = $this->verified($source)->where('analytics.source_id', $sourceId)->first();
            if ($payment === null) {
                return false;
            }
            $amount = (int) ($payment->received_amount_minor ?? $payment->amount_minor);
            if ($amount <= 0 || ($payment->received_currency ?? 'INR') !== 'INR') {
                $record->update(['client_id' => null]);

                return false;
            }

            $product = match (true) {
                $source === 'appointment-qr' || ! empty($payment->astrologer_appointment_id) => 'consultation',
                $source === 'remedy-qr' || ! empty($payment->temple_remedy_request_id) => 'temple-remedy',
                default => 'future-prediction',
            };
            $sent = $this->send($clientId, $source.'-'.$sourceId, $product, $amount, $payment->verified_at);
            $record->update($sent
                ? ['sent_at' => now(), 'client_id' => null, 'retry_at' => null]
                : ['retry_at' => now()->addMinutes(5)]);

            return $sent;
        });
    }

    private function send(string $clientId, string $transactionId, string $product, int $amount, string $verifiedAt): bool
    {
        try {
            return Http::connectTimeout(2)->timeout(4)->withoutRedirecting()
                ->withQueryParameters([
                    'measurement_id' => config('analytics.measurement_id'),
                    'api_secret' => config('analytics.api_secret'),
                ])
                ->post('https://www.google-analytics.com/mp/collect', [
                    'client_id' => $clientId,
                    'timestamp_micros' => Carbon::parse($verifiedAt)->getTimestamp() * 1_000_000,
                    'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
                    'events' => [[
                        'name' => 'purchase',
                        'params' => [
                            'transaction_id' => 'ygt-'.$transactionId,
                            'value' => $amount / 100,
                            'currency' => 'INR',
                            'items' => [['item_id' => $product, 'price' => $amount / 100, 'quantity' => 1]],
                        ],
                    ]],
                ])->successful();
        } catch (Throwable) {
            // Laravel HTTP errors can contain the API secret in the request URL.
            return false;
        }
    }

    private function configured(): bool
    {
        return preg_match('/\AG-[A-Z0-9]+\z/', (string) config('analytics.measurement_id')) === 1;
    }

    private function withdrawn(string $clientId): bool
    {
        return DB::table('analytics_withdrawals')->where('client_hash', hash('sha256', $clientId))->exists();
    }
}
