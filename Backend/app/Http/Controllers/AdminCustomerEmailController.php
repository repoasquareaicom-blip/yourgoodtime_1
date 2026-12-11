<?php

namespace App\Http\Controllers;

use App\Models\PredictionRequest;
use App\Models\User;
use App\Services\CustomerEmailFormatting;
use App\Services\OtpMailGatewayClient;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class AdminCustomerEmailController extends Controller
{
    private const CUSTOMER_FIELDS = [
        '@username@' => 'name',
        '@name@' => 'name',
        '@phone_number@' => 'phone_number',
        '@country_code@' => 'country_code',
    ];

    private const BIRTH_PLACEHOLDERS = ['@location@', '@dob@'];

    private const SUBJECT_RULES = ['required', 'string', 'max:200', 'not_regex:/[\x00-\x1F\x7F]/'];

    private const BODY_RULES = ['required', 'string', 'max:10000'];

    public function __construct(private readonly CustomerEmailFormatting $formatting)
    {
    }

    public function options(?User $user = null): JsonResponse
    {
        return response()->json([
            'data' => [
                'recipient' => $user?->email,
                'recipient_name' => $user?->name,
                'senders' => DB::table('customer_email_senders')->orderBy('email')->get(),
                'templates' => DB::table('customer_email_templates')->orderBy('name')
                    ->get(['id', 'name', 'subject', 'body', 'sender_id', 'body_styles'])
                    ->map($this->decodeStyles(...)),
                'placeholders' => $this->supportedPlaceholders(),
            ],
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $draft = $this->templateDraft($request);

        try {
            $id = DB::table('customer_email_templates')->insertGetId([
                ...$draft,
                'body_styles' => $this->encodeStyles($draft['body_styles']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = DB::table('customer_email_templates')->where('name', $draft['name'])->first(['id', 'name']);
            $message = 'A template with this name already exists.';

            return response()->json([
                'message' => $message,
                'errors' => ['name' => [$message]],
                'existing_template' => $existing,
            ], 422);
        }

        return response()->json(['data' => ['id' => $id, ...$draft]], 201);
    }

    public function updateTemplate(Request $request, int $templateId): JsonResponse
    {
        $template = DB::table('customer_email_templates')->where('id', $templateId);
        $draft = $this->templateDraft($request);

        try {
            $template->update([
                ...$draft,
                'body_styles' => $this->encodeStyles($draft['body_styles']),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A template with this name already exists.']);
        }

        $saved = $template->first(['id', 'name', 'subject', 'body', 'sender_id', 'body_styles']);
        abort_if($saved === null, 404);

        return response()->json(['data' => $this->decodeStyles($saved)]);
    }

    private function templateDraft(Request $request): array
    {
        $draft = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'subject' => self::SUBJECT_RULES,
            'body' => self::BODY_RULES,
            'sender_id' => ['nullable', 'integer', 'exists:customer_email_senders,id'],
            ...CustomerEmailFormatting::RULES,
        ]);
        $draft['sender_id'] ??= null;
        $draft['body_styles'] ??= [];

        $this->validatePlaceholders($draft['subject'], 'subject');
        $this->validatePlaceholders($draft['body'], 'body');
        $this->formatting->validateRanges($draft['body'], $draft['body_styles']);

        return $draft;
    }

    public function send(Request $request, User $user, OtpMailGatewayClient $mailer): JsonResponse
    {
        return $this->deliver($request, $mailer, $user);
    }

    public function sendExternal(Request $request, OtpMailGatewayClient $mailer): JsonResponse
    {
        return $this->deliver($request, $mailer);
    }

    public function history(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:254'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $search = $filters['search'] ?? '';

        $history = $this->sentMessages()
            ->select('id', 'sender_email', 'recipient_email', 'recipient_name', 'admin_name', 'subject', 'sent_at')
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
                $query->where(function (Builder $matches) use ($pattern): void {
                    $matches->whereRaw("recipient_email LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("subject LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->through(static function (object $message): object {
                $message->sent_at = Carbon::parse($message->sent_at)->toIso8601String();

                return $message;
            });

        return response()->json($history);
    }

    public function show(int $messageId): JsonResponse
    {
        $message = $this->sentMessages()->find($messageId);
        abort_if($message === null, 404);
        $message->sent_at = Carbon::parse($message->sent_at)->toIso8601String();

        return response()->json(['data' => $this->decodeStyles($message)]);
    }

    private function decodeStyles(object $row): object
    {
        $row->body_styles = json_decode($row->body_styles ?? '[]', true);

        return $row;
    }

    private function encodeStyles(array $styles): ?string
    {
        return $styles === [] ? null : json_encode($styles, JSON_THROW_ON_ERROR);
    }

    private function sentMessages(): Builder
    {
        return DB::table('customer_email_messages')->whereNotNull('sent_at');
    }

    private function deliver(Request $request, OtpMailGatewayClient $mailer, ?User $user = null): JsonResponse
    {
        $draft = $request->validate([
            'sender_id' => ['required', 'integer'],
            'template_id' => ['nullable', 'integer', 'min:1'],
            'recipient' => ['required', 'email', 'max:254'],
            'subject' => self::SUBJECT_RULES,
            'body' => self::BODY_RULES,
            ...CustomerEmailFormatting::RULES,
        ]);

        if ($user !== null && $draft['recipient'] !== $user->email) {
            throw ValidationException::withMessages([
                'recipient' => 'The customer’s email has changed. Reopen the composer to load the current address.',
            ]);
        }

        $sender = DB::table('customer_email_senders')->find($draft['sender_id']);
        if ($sender === null) {
            throw ValidationException::withMessages(['sender_id' => 'Select an available sender.']);
        }

        $templateName = null;
        if (isset($draft['template_id'])) {
            $templateName = DB::table('customer_email_templates')->where('id', $draft['template_id'])->value('name');
            if ($templateName === null) {
                throw ValidationException::withMessages(['template_id' => 'Choose an available email template.']);
            }
        }

        $user ??= User::query()->where('email', strtolower($draft['recipient']))->first();
        $recipient = $user?->email ?? $draft['recipient'];
        $replacements = $this->recipientPlaceholders($recipient, $user, $draft['subject']."\n".$draft['body']);

        $this->validatePlaceholders($draft['subject'], 'subject', array_keys($replacements), $user !== null);
        $this->validatePlaceholders($draft['body'], 'body', array_keys($replacements), $user !== null);

        $formatted = $this->formatting->personalize($draft['body'], $draft['body_styles'] ?? [], $replacements);
        $styles = $formatted['styles'];
        $message = validator([
            'subject' => trim(strtr($draft['subject'], $replacements)),
            'body' => $styles === [] ? trim($formatted['body']) : $formatted['body'],
        ], [
            'subject' => self::SUBJECT_RULES,
            'body' => self::BODY_RULES,
        ])->validate();

        $admin = $request->user();
        $messageId = DB::table('customer_email_messages')->insertGetId([
            ...$message,
            'body_styles' => $this->encodeStyles($styles),
            'sender_email' => $sender->email,
            'sender_name' => $sender->name,
            'recipient_email' => $recipient,
            'recipient_name' => $user?->name,
            'recipient_user_id' => $user?->id,
            'template_name' => $templateName,
            'admin_name' => $admin->name,
            'created_at' => now(),
        ]);

        try {
            $mailer->sendCustomerEmail(
                $recipient,
                $message['subject'],
                $message['body'],
                $sender->email,
                $sender->name,
                $styles === [] ? null : $this->formatting->html($message['body'], $styles),
            );
        } catch (Throwable $exception) {
            Log::warning('Admin customer email send failed.', [
                'admin_id' => $admin->getAuthIdentifier(),
                'message_id' => $messageId,
                'sender_id' => $sender->id,
                'exception' => $exception::class,
            ]);

            return response()->json(['message' => 'Unable to send email at this time.'], 502);
        }

        try {
            DB::table('customer_email_messages')->where('id', $messageId)->update(['sent_at' => now()]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'The mail provider accepted the email. Sent history could not record this message.',
            ]);
        }

        return response()->json(['message' => 'Email sent successfully.', 'id' => $messageId]);
    }

    private function supportedPlaceholders(): array
    {
        return ['@email@', ...array_keys(self::CUSTOMER_FIELDS), '@contact_number@', ...self::BIRTH_PLACEHOLDERS];
    }

    private function recipientPlaceholders(string $recipient, ?User $user, string $content): array
    {
        $values = ['@email@' => $recipient];
        if ($user === null) {
            return $values;
        }

        foreach (self::CUSTOMER_FIELDS as $token => $field) {
            $values[$token] = (string) $user->{$field};
        }
        $values['@contact_number@'] = (string) ($user->phone_e164 ?: $user->phone_number);

        if (str_contains($content, '@location@') || str_contains($content, '@dob@')) {
            $profile = PredictionRequest::query()->completedBirthProfile($recipient)
                ->first(['place_of_birth', 'date_of_birth']);
            $values['@location@'] = (string) $profile?->place_of_birth;
            $values['@dob@'] = (string) $profile?->date_of_birth?->toDateString();
        }

        return array_filter($values, static fn (string $value): bool => trim($value) !== '');
    }

    private function validatePlaceholders(string $value, string $field, ?array $available = null, bool $hasCustomer = false): void
    {
        preg_match_all('/@[A-Za-z][A-Za-z0-9_]*@/', $value, $matches);
        $supported = $this->supportedPlaceholders();
        $unknown = array_unique(array_diff($matches[0], $supported));

        if ($unknown !== []) {
            throw ValidationException::withMessages([
                $field => 'Unknown customer placeholder: '.implode(', ', $unknown).'.',
            ]);
        }

        $unavailable = array_unique(array_diff($matches[0], $available ?? $supported));
        if ($unavailable !== []) {
            $message = $hasCustomer
                ? 'The customer has no saved value for these placeholders. Update their details or remove the placeholders: '
                : 'Use a registered customer’s email address or remove these placeholders: ';

            throw ValidationException::withMessages([
                $field => $message.implode(', ', $unavailable).'.',
            ]);
        }
    }
}
