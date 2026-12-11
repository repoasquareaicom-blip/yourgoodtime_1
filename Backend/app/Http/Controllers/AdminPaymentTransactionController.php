<?php

namespace App\Http\Controllers;

use App\Models\PaymentEvent;
use App\Models\PaymentTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;

class AdminPaymentTransactionController extends Controller
{
    private const RELATIONS = [
        'user:id,name,email,phone_e164',
        'appointment:id,appointment_number,status,payment_status,payment_transaction_id,paid_at,confirmed_at,confirmed_start_at,meeting_link,meeting_email_sent_at,completed_at,cancelled_at',
        'templeRemedy:id,status,payment_status,paid_at,remedy_file_path,remedy_url,remedy_uploaded_at,completed_at',
        'futureEntitlement:id,payment_transaction_id,prediction_request_id,user_id,status,starts_at,access_start_year,access_end_year',
        'futureEntitlement.futureResult:id,prediction_entitlement_id,prediction_request_id,status,generated_at,result_payload',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'service' => ['nullable', Rule::in(['future_prediction', 'appointment', 'temple_remedy'])],
            'status' => ['nullable', Rule::in(['PENDING', 'CHECKOUT_OPENED', 'CHECKOUT_DISMISSED', 'CAPTURED', 'FAILED'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $search = trim($filters['search'] ?? '');
        $query = $this->transactions()
            ->when($filters['user_id'] ?? null, fn (Builder $query, int $id) => $query->where('user_id', $id))
            ->when($filters['from'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '>=',
                CarbonImmutable::parse($date, 'Asia/Kolkata')->startOfDay()->setTimezone(config('app.timezone'))))
            ->when($filters['to'] ?? null, fn (Builder $query, string $date) => $query->where('created_at', '<',
                CarbonImmutable::parse($date, 'Asia/Kolkata')->addDay()->startOfDay()->setTimezone(config('app.timezone'))));

        if (isset($filters['status'])) {
            $this->filterStatus($query, $filters['status']);
        }

        match ($filters['service'] ?? null) {
            'appointment' => $query->where(fn (Builder $query) => $query->whereNotNull('astrologer_appointment_id')
                ->orWhere('metadata->payment_for', 'astrologer_appointment')),
            'temple_remedy' => $query->where(fn (Builder $query) => $query->whereNotNull('temple_remedy_request_id')
                ->orWhere('metadata->payment_for', 'temple_remedy')),
            'future_prediction' => $query->whereNull('astrologer_appointment_id')->whereNull('temple_remedy_request_id')
                ->where(fn (Builder $query) => $query->whereNull('metadata->payment_for')
                    ->orWhereNotIn('metadata->payment_for', ['astrologer_appointment', 'temple_remedy'])),
            default => null,
        };

        if ($search !== '') {
            $query->where(function (Builder $query) use ($search): void {
                $query->where('provider_order_id', $search)
                    ->orWhere('provider_payment_id', $search)
                    ->orWhere('payment_email', $search)
                    ->orWhere('payment_contact', $search)
                    ->orWhereHas('user', function (Builder $query) use ($search): void {
                        $query->whereLike('name', '%'.$search.'%')
                            ->orWhere('email', $search)
                            ->orWhere('phone_e164', $search)
                            ->orWhere('phone_number', $search);
                    });

                $id = filter_var(ltrim($search, '#'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id !== false) {
                    $query->orWhere('id', $id);
                }
            });
        }

        $page = $query->latest('created_at')->latest('id')->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (PaymentTransaction $transaction): array => $this->transaction($transaction)),
            'pagination' => [
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(string $transaction): JsonResponse
    {
        $payment = $this->transactions()->findOrFail($transaction);

        $events = PaymentEvent::query()->where('provider', 'razorpay')
            ->where(function (Builder $query) use ($payment): void {
                $query->where('payment_transaction_id', $payment->id);

                if ($payment->provider_order_id) {
                    $query->orWhere(fn (Builder $query) => $query->whereNull('payment_transaction_id')
                        ->where(function (Builder $query) use ($payment): void {
                            $query->where('payload->payload->payment->entity->order_id', $payment->provider_order_id)
                                ->orWhere(fn (Builder $query) => $query
                                    ->whereNull('payload->payload->payment->entity->order_id')
                                    ->where('payload->payload->order->entity->id', $payment->provider_order_id))
                                ->orWhere(fn (Builder $query) => $query->where('event_type', 'checkout.verification_failed')
                                    ->where('payload->razorpay_order_id', $payment->provider_order_id));
                        }));
                }
            })
            ->orderBy('created_at')->orderBy('id')->get([
                'id', 'event_type', 'provider_event_id', 'signature_verified', 'processing_status',
                'error_message', 'created_at', 'processed_at', 'payload',
            ])->map(fn (PaymentEvent $event): array => [
                ...Arr::except($event->toArray(), ['payload']),
                'payment' => $this->paymentEntity(data_get($event->payload, 'payload.payment.entity')),
            ]);

        return response()->json([
            'data' => [
                ...$this->transaction($payment),
                'events' => $events,
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function refreshPaymentStatus(string $transaction): JsonResponse
    {
        $orderId = PaymentTransaction::query()->where('provider', 'razorpay')->findOrFail($transaction)->provider_order_id;
        if (! $orderId) {
            return response()->json(['message' => 'This transaction has no Razorpay order ID.'], 422);
        }

        $keyId = config('services.razorpay.key_id');
        $keySecret = config('services.razorpay.key_secret');
        if (! $keyId || ! $keySecret) {
            return response()->json(['message' => 'Razorpay credentials are unavailable on the server.'], 503);
        }

        try {
            $response = Http::withBasicAuth($keyId, $keySecret)
                ->acceptJson()
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(15)
                ->get('https://api.razorpay.com/v1/orders/'.rawurlencode($orderId).'/payments');
        } catch (ConnectionException) {
            return response()->json(['message' => 'Could not reach Razorpay. Try refreshing again.'], 502);
        }

        if (! $response->successful()) {
            $message = match ($response->status()) {
                401, 403 => 'Razorpay rejected the server credentials.',
                400, 404 => 'Razorpay could not find this order. Check the order ID and account mode.',
                429 => 'Razorpay is limiting requests. Wait a moment and try again.',
                default => 'Razorpay could not return the payment attempts. Try refreshing again.',
            };

            return response()->json(['message' => $message], 502);
        }

        $items = $response->json('items');
        if (! is_array($items) || ! array_is_list($items)) {
            return response()->json(['message' => 'Razorpay returned an unexpected payment response.'], 502);
        }

        $attempts = [];
        foreach ($items as $item) {
            $attempt = $this->paymentEntity($item);
            if ($attempt === null || ($attempt['order_id'] ?? null) !== $orderId) {
                return response()->json(['message' => 'Razorpay returned an unexpected payment response.'], 502);
            }
            $attempts[$attempt['id']] = $attempt;
        }

        return response()->json([
            'data' => [
                'attempts' => array_values($attempts),
                'refreshed_at' => now()->toISOString(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    private function paymentEntity(mixed $entity): ?array
    {
        if (! is_array($entity) || ! is_string($entity['id'] ?? null) || trim($entity['id']) === '') {
            return null;
        }

        $payment = array_filter(Arr::only($entity, [
            'id', 'order_id', 'method', 'status',
            'error_code', 'error_description', 'error_source', 'error_step', 'error_reason',
        ]), fn ($value): bool => is_string($value) && trim($value) !== '');
        $amount = $entity['amount'] ?? null;
        $payment['amount'] = is_int($amount) && $amount >= 0 ? $amount : null;
        $currency = $entity['currency'] ?? null;
        $payment['currency'] = is_string($currency) && preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null;
        $timestamp = $entity['created_at'] ?? null;
        $payment['created_at'] = is_int($timestamp) && $timestamp > 0 && $timestamp <= 253402300799
            ? CarbonImmutable::createFromTimestampUTC($timestamp)->toISOString()
            : null;

        return $payment;
    }

    public function recent(Request $request): JsonResponse
    {
        $filters = $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $payments = PaymentTransaction::query()->with('user:id,name')
            ->latest('created_at')->latest('id')->limit($filters['limit'] ?? 10)->get();

        return response()->json([
            'data' => $payments->map(fn (PaymentTransaction $payment): array => [
                'id' => $payment->id,
                'customer' => $payment->user?->name,
                'service' => $this->service($payment),
                'provider' => $payment->provider,
                'amount_minor' => $payment->amount_minor,
                'currency' => $payment->currency,
                'status' => $payment->status,
                'created_at' => $payment->created_at,
            ]),
        ])->header('Cache-Control', 'no-store');
    }

    private function transactions(): Builder
    {
        return PaymentTransaction::query()
            ->where('provider', 'razorpay')
            ->with(self::RELATIONS)
            ->withExists([
                'razorpayEvents as checkout_opened' => fn (Builder $query) => $query->where('event_type', PaymentEvent::CHECKOUT_OPENED),
                'razorpayEvents as checkout_dismissed' => fn (Builder $query) => $query->where('event_type', PaymentEvent::CHECKOUT_DISMISSED),
            ]);
    }

    private function filterStatus(Builder $query, string $status): void
    {
        $opened = fn (Builder $query) => $query->where('event_type', PaymentEvent::CHECKOUT_OPENED);
        $dismissed = fn (Builder $query) => $query->where('event_type', PaymentEvent::CHECKOUT_DISMISSED);

        match ($status) {
            'CHECKOUT_DISMISSED' => $query->where('status', 'PENDING')->whereHas('razorpayEvents', $dismissed),
            'CHECKOUT_OPENED' => $query->where('status', 'PENDING')
                ->whereHas('razorpayEvents', $opened)->whereDoesntHave('razorpayEvents', $dismissed),
            'PENDING' => $query->where('status', 'PENDING')
                ->whereDoesntHave('razorpayEvents', $opened)->whereDoesntHave('razorpayEvents', $dismissed),
            default => $query->where('status', $status),
        };
    }

    private function service(PaymentTransaction $payment): string
    {
        $paymentFor = data_get($payment->metadata, 'payment_for');

        return match (true) {
            $payment->temple_remedy_request_id !== null || $paymentFor === 'temple_remedy' => 'temple_remedy',
            $payment->astrologer_appointment_id !== null || $paymentFor === 'astrologer_appointment' => 'appointment',
            default => 'future_prediction',
        };
    }

    private function transaction(PaymentTransaction $payment): array
    {
        $service = $this->service($payment);
        $fulfillment = match ($service) {
            'temple_remedy' => $this->remedy($payment),
            'appointment' => $this->appointment($payment),
            default => $this->prediction($payment),
        };

        return [
            'id' => $payment->id,
            'user' => $payment->user,
            'service' => $service,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'report_status' => match (true) {
                $payment->status !== 'PENDING' => $payment->status,
                $payment->checkout_dismissed => 'CHECKOUT_DISMISSED',
                $payment->checkout_opened => 'CHECKOUT_OPENED',
                default => 'PENDING',
            },
            'razorpay_order_id' => $payment->provider_order_id,
            'razorpay_payment_id' => $payment->provider_payment_id,
            'failure_code' => $payment->failure_code,
            'failure_description' => $payment->failure_description,
            'created_at' => $payment->created_at,
            'paid_at' => $payment->paid_at,
            'verified_at' => $payment->verified_at,
            'fulfillment' => $fulfillment,
        ];
    }

    private function prediction(PaymentTransaction $payment): array
    {
        $entitlement = $payment->futureEntitlement;
        $result = $entitlement?->futureResult;
        $currentYear = CarbonImmutable::now(config('services.prediction_billing.business_timezone', 'Asia/Kolkata'))->year;
        $accountVisible = $entitlement?->status === 'ACTIVE'
            && $entitlement->access_end_year > $currentYear
            && $payment->user !== null
            && (int) $entitlement->user_id === (int) $payment->user_id;
        $resultMatchesRequest = $result !== null && (int) $result->prediction_request_id === (int) $entitlement->prediction_request_id;
        $hasReadingVideos = $result?->status === 'completed' && $result->hasReadingVideos();

        return [
            'prediction_request_id' => $payment->prediction_request_id,
            'entitlement_id' => $entitlement?->id,
            'access_status' => $entitlement?->status,
            'access_granted_at' => $entitlement?->starts_at,
            'start_year' => $entitlement?->access_start_year,
            'end_year' => $entitlement?->access_end_year,
            'result_id' => $result?->id,
            'result_status' => $result?->status,
            'result_at' => $result?->generated_at,
            'has_reading_videos' => $hasReadingVideos,
            'account_visible' => $accountVisible,
            'watch_ready' => $accountVisible && $resultMatchesRequest && $hasReadingVideos,
        ];
    }

    private function appointment(PaymentTransaction $payment): array
    {
        $appointment = $payment->appointment;

        return [
            'id' => $appointment?->id,
            'number' => $appointment?->appointment_number ?? data_get($payment->metadata, 'appointment_number'),
            'status' => $appointment?->status,
            'payment_status' => $appointment?->payment_status,
            'linked_transaction_id' => $appointment?->payment_transaction_id,
            'paid_at' => $appointment?->paid_at,
            'confirmed_at' => $appointment?->confirmed_at,
            'slot_start_at' => $appointment?->confirmed_start_at,
            'has_meeting_link' => filled($appointment?->meeting_link),
            'meeting_email_sent_at' => $appointment?->meeting_email_sent_at,
            'completed_at' => $appointment?->completed_at,
            'cancelled_at' => $appointment?->cancelled_at,
        ];
    }

    private function remedy(PaymentTransaction $payment): array
    {
        $remedy = $payment->templeRemedy;

        return [
            'id' => $remedy?->id,
            'request_id' => $remedy?->id ?? data_get($payment->metadata, 'temple_remedy_request_id'),
            'status' => $remedy?->status,
            'payment_status' => $remedy?->payment_status,
            'paid_at' => $remedy?->paid_at,
            'has_remedy' => filled($remedy?->remedy_file_path) || filled($remedy?->remedy_url),
            'remedy_uploaded_at' => $remedy?->remedy_uploaded_at,
            'completed_at' => $remedy?->completed_at,
        ];
    }
}
