<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminPromotionsController extends Controller
{
    private const TIMEZONE = 'Asia/Kolkata';

    public function birthdays(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'range' => ['sometimes', Rule::in(['upcoming', 'today', 'tomorrow', 'next-7-days', 'full-month', 'custom'])],
            'from' => ['required_if:range,custom', 'nullable', 'date_format:Y-m-d'],
            'to' => ['required_if:range,custom', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:254'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $today = CarbonImmutable::today(self::TIMEZONE);
        [$from, $to] = match ($filters['range'] ?? 'full-month') {
            'today' => [$today, $today],
            'tomorrow' => [$today->addDay(), $today->addDay()],
            'next-7-days' => [$today, $today->addDays(6)],
            'full-month' => [$today->startOfMonth(), $today->endOfMonth()->startOfDay()],
            'custom' => [
                CarbonImmutable::parse($filters['from'], self::TIMEZONE),
                CarbonImmutable::parse($filters['to'], self::TIMEZONE),
            ],
            default => [$today, $today->endOfMonth()->startOfDay()],
        };

        if ($to->greaterThanOrEqualTo($from->addYearNoOverflow())) {
            throw ValidationException::withMessages(['to' => 'Choose a birthday range of up to one year.']);
        }

        $dates = [];
        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $monthDay = $date->format('m-d');
            $dates[$monthDay] = $date->toDateString();
            if ($monthDay === '02-28' && ! $date->isLeapYear()) {
                $dates['02-29'] ??= $date->toDateString();
            }
        }

        $latestProfile = DB::table('prediction_requests')->whereNotNull('email')
            ->selectRaw('LOWER(TRIM(email)) AS email_key, MAX(id) AS profile_id')
            ->groupByRaw('LOWER(TRIM(email))');
        $birthday = 'SUBSTR(profile.date_of_birth, 6, 5)';
        $search = trim($filters['search'] ?? '');

        $recipients = DB::table('users')
            ->joinSub($latestProfile, 'latest_profile', fn ($join) => $join
                ->on(DB::raw('LOWER(TRIM(users.email))'), '=', 'latest_profile.email_key'))
            ->join('prediction_requests AS profile', 'profile.id', '=', 'latest_profile.profile_id')
            ->where('users.is_active', true)
            ->whereDate('profile.date_of_birth', '<=', $today->toDateString())
            ->whereIn(DB::raw($birthday), array_keys($dates))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
                $query->where(function (Builder $matches) use ($pattern): void {
                    $matches->whereRaw("LOWER(users.name) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER(users.email) LIKE ? ESCAPE '!'", [$pattern]);
                });
            })
            ->select('users.id', 'users.name', 'users.email')
            ->selectRaw("{$birthday} AS month_day")
            ->orderByRaw("CASE WHEN {$birthday} >= ? THEN 0 ELSE 1 END", [$from->format('m-d')])
            ->orderBy('month_day')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->paginate(15)
            ->through(fn (object $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'birthday' => $dates[$user->month_day],
            ]);

        return response()->json([
            'today' => $today->toDateString(),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'recipients' => $recipients,
        ])->header('Cache-Control', 'no-store');
    }
}
