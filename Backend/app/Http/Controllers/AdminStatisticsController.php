<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminStatisticsController extends Controller
{
    private const TIMEZONE = 'Asia/Kolkata';

    public function recentUsers(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'cohort' => ['sometimes', Rule::in(['recent', 'unsent', 'today', 'today-unsent', 'today-sent'])],
            'summary' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $users = User::query()->latest('users.created_at')->latest('users.id');
        if (! isset($filters['cohort'])) {
            $rows = $users->select('id', 'name', 'email', 'created_at')->withBirthDate()->limit(10)->get();

            return response()->json(['data' => $rows])
                ->header('Cache-Control', 'no-store');
        }

        $today = CarbonImmutable::today(self::TIMEZONE);
        $todayUsers = fn (Builder $query): Builder => $this->withinPeriod(
            $query, 'users.created_at', $today, $today->addDay(),
        );
        $sentMessages = DB::table('customer_email_messages AS mail')
            ->whereNotNull('mail.sent_at')
            ->where(fn (Builder $match) => $match
                ->whereColumn('mail.recipient_user_id', 'users.id')
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('mail.recipient_user_id')
                    ->whereRaw('LOWER(TRIM(mail.recipient_email)) = LOWER(TRIM(users.email))')));

        $cohort = $filters['cohort'];
        $query = $users->getQuery();
        if (str_starts_with($cohort, 'today')) {
            $todayUsers($query);
        }
        if (in_array($cohort, ['unsent', 'today-unsent'], true)) {
            $query->whereNotExists($sentMessages);
        } elseif ($cohort === 'today-sent') {
            $query->whereExists($sentMessages);
        }

        $columns = ['users.id', 'users.name', 'users.email', 'users.created_at'];
        $limit = $cohort === 'recent' ? ($filters['limit'] ?? 10) : 10;
        $recipients = $users->select($columns)->withBirthDate()->paginate($limit);
        $messages = DB::table('users')
            ->join('customer_email_messages AS mail', fn ($join) => $join
                ->on('mail.recipient_user_id', '=', 'users.id')
                ->orOn(fn ($legacy) => $legacy->whereNull('mail.recipient_user_id')
                    ->whereRaw('LOWER(TRIM(mail.recipient_email)) = LOWER(TRIM(users.email))')))
            ->whereIn('users.id', $recipients->getCollection()->modelKeys())
            ->whereNotNull('mail.sent_at')
            ->select('users.id AS user_id', 'mail.template_name')
            ->distinct()
            ->orderBy('mail.template_name')
            ->get()
            ->groupBy('user_id');

        $payload = ['recipients' => $recipients->through(fn (User $user) => [
            ...$user->toArray(),
            'email_sent' => $messages->has($user->id),
            'sent_email_templates' => $messages->get($user->id, collect())->pluck('template_name')->filter()->values(),
        ])];
        if ($request->boolean('summary')) {
            $registeredToday = $todayUsers(DB::table('users'));
            $totalToday = (clone $registeredToday)->count();
            $sentToday = $registeredToday->whereExists($sentMessages)->count();
            $payload['counts'] = [
                'unsent' => DB::table('users')->whereNotExists($sentMessages)->count(),
                'today' => $totalToday,
                'today-unsent' => $totalToday - $sentToday,
                'today-sent' => $sentToday,
            ];
        }

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'period' => ['sometimes', Rule::in(['all', 'today', 'week', 'month', 'year', 'custom'])],
            'from' => ['required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $now = CarbonImmutable::now(self::TIMEZONE);
        $today = $now->startOfDay();
        $period = $filters['period'] ?? 'all';
        $from = match ($period) {
            'today' => $today,
            'week' => $today->startOfWeek(CarbonImmutable::MONDAY),
            'month' => $today->startOfMonth(),
            'year' => $today->startOfYear(),
            'custom' => CarbonImmutable::parse($filters['from'], self::TIMEZONE),
            default => null,
        };
        $to = $period === 'custom' ? CarbonImmutable::parse($filters['to'], self::TIMEZONE) : $today;
        $end = $to->addDay();

        $legacyFuture = DB::table('prediction_results')
            ->where('prediction_type', 'future')
            ->whereNull('prediction_entitlement_id')
            ->groupBy('prediction_request_id')
            ->selectRaw('MIN(COALESCE(created_at, generated_at)) AS event_at');
        $future = DB::table('prediction_entitlements')
            ->where('prediction_type', 'future')
            ->selectRaw('COALESCE(purchased_at, created_at) AS event_at')
            ->unionAll($legacyFuture);

        $registrations = DB::table('users')->selectRaw('created_at AS event_at');
        $sources = [
            'registrations' => $registrations,
            'future_predictions' => $future,
            'temple_remedies' => DB::table('temple_remedy_requests')->selectRaw('COALESCE(submitted_at, created_at) AS event_at'),
            'appointments' => DB::table('astrologer_appointments')->selectRaw('created_at AS event_at'),
        ];
        $activities = array_map(
            fn (Builder $source): Builder => $this->withinPeriod(DB::query()->fromSub($source, 'activity'), 'event_at', $from, $end)
                ->whereNotNull('event_at'),
            $sources,
        );

        $first = $from;
        if ($first === null) {
            $earliest = collect($activities)->map(fn (Builder $query) => $query->min('event_at'))->filter()->min();
            $first = $earliest ? $this->localTime($earliest)->startOfDay() : $today;
        }

        $days = $first->diffInDays($to);
        $unit = match (true) {
            $first->isSameDay($to) => 'hour',
            $period !== 'all' && $days <= 62 => 'day',
            $days <= 1826 => 'month',
            default => 'year',
        };
        [$length, $format, $startMethod, $stepMethod] = match ($unit) {
            'hour' => [13, 'Y-m-d H:00:00', 'startOfHour', 'addHour'],
            'day' => [10, 'Y-m-d', 'startOfDay', 'addDay'],
            'month' => [7, 'Y-m-01', 'startOfMonth', 'addMonth'],
            'year' => [4, 'Y-01-01', 'startOfYear', 'addYear'],
        };
        $totals = array_fill_keys(array_keys($activities), 0);
        $points = [];
        for ($point = $first->{$startMethod}(); $point->lessThan($end); $point = $point->{$stepMethod}()) {
            $date = $point->format($format);
            $points[$date] = ['date' => $date, ...$totals];
        }

        $sameTimezone = config('app.timezone') === self::TIMEZONE;
        // When storage and report timezones differ, group after converting the stored timestamp.
        $bucket = $sameTimezone ? "SUBSTR(event_at, 1, {$length})" : 'event_at';
        $suffix = match ($unit) {
            'hour' => ':00:00',
            'month' => '-01',
            'year' => '-01-01',
            default => '',
        };
        foreach ($activities as $key => $query) {
            foreach ($query->selectRaw("{$bucket} AS bucket, COUNT(*) AS total")->groupByRaw($bucket)->cursor() as $row) {
                $date = $sameTimezone ? $row->bucket.$suffix : $this->localTime($row->bucket)->format($format);
                $points[$date][$key] += (int) $row->total;
                $totals[$key] += (int) $row->total;
            }
        }

        return response()->json(['data' => [
            'from' => $first->toDateString(),
            'to' => $to->toDateString(),
            'unit' => $unit,
            'totals' => $totals,
            'points' => array_values($points),
            'demographics' => ['age' => $this->ageDistribution($from, $end, $today)],
        ]])->header('Cache-Control', 'no-store');
    }

    private function withinPeriod(Builder $query, string $column, ?CarbonImmutable $from, CarbonImmutable $end): Builder
    {
        $storageTimezone = config('app.timezone');

        return $query->when($from, fn (Builder $query) => $query->where($column, '>=', $from->setTimezone($storageTimezone)))
            ->where($column, '<', $end->setTimezone($storageTimezone));
    }

    private function localTime(string $timestamp): CarbonImmutable
    {
        return CarbonImmutable::parse($timestamp, config('app.timezone'))->setTimezone(self::TIMEZONE);
    }

    private function ageDistribution(?CarbonImmutable $from, CarbonImmutable $end, CarbonImmutable $today): array
    {
        $latestProfile = DB::table('prediction_requests')
            ->whereNotNull('email')
            ->selectRaw('LOWER(TRIM(email)) AS email_key, MAX(id) AS profile_id')
            ->groupByRaw('LOWER(TRIM(email))');
        $users = DB::table('users')
            ->leftJoinSub($latestProfile, 'latest_profile', fn ($join) => $join
                ->on(DB::raw('LOWER(TRIM(users.email))'), '=', 'latest_profile.email_key'))
            ->leftJoin('prediction_requests AS profile', 'profile.id', '=', 'latest_profile.profile_id');
        $users = $this->withinPeriod($users, 'users.created_at', $from, $end);

        $ages = array_fill_keys(['Under 18', '18–24', '25–34', '35–44', '45–54', '55–64', '65+', 'Unknown'], 0);
        foreach ($users->select('profile.date_of_birth')->cursor() as $user) {
            $birthDate = $user->date_of_birth ? CarbonImmutable::parse($user->date_of_birth, self::TIMEZONE) : null;
            $age = $birthDate && $birthDate->lessThanOrEqualTo($today) ? (int) $birthDate->diffInYears($today) : null;
            $ageGroup = match (true) {
                $age === null => 'Unknown',
                $age < 18 => 'Under 18',
                $age < 25 => '18–24',
                $age < 35 => '25–34',
                $age < 45 => '35–44',
                $age < 55 => '45–54',
                $age < 65 => '55–64',
                default => '65+',
            };
            $ages[$ageGroup]++;
        }

        return $ages;
    }
}
