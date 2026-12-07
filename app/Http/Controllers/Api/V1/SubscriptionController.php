<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SubscriptionController extends Controller
{
    /** List active subscription plans and their active entitlements. */
    public function plans(): JsonResponse
    {
        $planRecords = DB::table('subscription_plans')
            ->join('currencies', 'currencies.id', '=', 'subscription_plans.currency_id')
            ->where('subscription_plans.is_active', true)
            ->orderBy('subscription_plans.name')
            ->get([
                'subscription_plans.id', 'subscription_plans.code', 'subscription_plans.name',
                'subscription_plans.amount_minor', 'subscription_plans.duration_days',
                'currencies.id as currency_id', 'currencies.code as currency_code', 'currencies.minor_unit',
            ]);
        $entitlementsByPlan = DB::table('subscription_entitlements')
            ->whereIn('plan_id', $planRecords->pluck('id'))
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['plan_id', 'code', 'value'])
            ->groupBy('plan_id');

        $plans = $planRecords->map(function (object $plan) use ($entitlementsByPlan): array {
            $data = $this->planData($plan);
            $data['entitlements'] = ($entitlementsByPlan->get($plan->id) ?? collect())
                ->map(fn (object $entitlement): array => ['code' => $entitlement->code, 'value' => $entitlement->value])
                ->values();

            return $data;
        });

        return response()->json(['data' => $plans]);
    }

    /** List the signed-in user's current and past subscriptions. */
    public function index(Request $request): JsonResponse
    {
        $subscriptions = $this->subscriptionQuery()
            ->where('subscriptions.user_id', $request->user()->id)
            ->orderByDesc('subscriptions.created_at')
            ->paginate(20)
            ->through(fn (object $subscription): array => $this->subscriptionData($subscription));

        return response()->json($subscriptions);
    }

    /** Activate a free plan; paid plans wait for a subscription payment integration. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['plan_id' => ['required', 'integer', 'exists:subscription_plans,id']]);
        $userId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($validated, $userId): array|JsonResponse {
            DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            $plan = DB::table('subscription_plans')
                ->where('id', $validated['plan_id'])
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();
            if (! $plan) {
                return response()->json(['message' => 'Active subscription plan not found.'], 404);
            }
            if ((int) $plan->amount_minor > 0) {
                return response()->json(['message' => 'Payment for paid subscriptions is not connected yet. No subscription was created.'], 409);
            }

            $activeSubscription = DB::table('subscriptions')
                ->where('user_id', $userId)
                ->where('state', 'active')
                ->where('starts_at', '<=', now())
                ->where('ends_at', '>', now())
                ->lockForUpdate()
                ->first();
            if ($activeSubscription) {
                return response()->json(['message' => 'You already have an active subscription.'], 409);
            }

            $startsAt = now();
            $endsAt = $startsAt->copy()->addDays((int) $plan->duration_days);
            $subscriptionId = DB::table('subscriptions')->insertGetId([
                'user_id' => $userId,
                'plan_id' => $plan->id,
                'state' => 'active',
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'payment_attempt_id' => null,
                'created_at' => $startsAt,
                'updated_at' => $startsAt,
            ]);
            $this->recordEvent($subscriptionId, 'free_plan_activated', ['plan_id' => (int) $plan->id]);

            return ['subscription_id' => $subscriptionId];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Free subscription activated.',
            'data' => $this->subscriptionData($this->subscriptionQuery()->where('subscriptions.id', $result['subscription_id'])->first()),
        ], 201);
    }

    /** Show the entitlements available through the signed-in user's active subscription. */
    public function entitlements(Request $request): JsonResponse
    {
        $subscription = $this->currentSubscription((int) $request->user()->id);
        if (! $subscription) {
            return response()->json(['subscription' => null, 'data' => []]);
        }

        $entitlements = DB::table('subscription_entitlements')
            ->where('plan_id', $subscription->plan_id)
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['code', 'value']);

        return response()->json([
            'subscription' => $this->subscriptionData($subscription),
            'data' => $entitlements,
        ]);
    }

    /** End a subscription owned by the signed-in user. */
    public function cancel(Request $request, int $subscription): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $result = DB::transaction(function () use ($subscription, $userId): JsonResponse|bool {
            $record = DB::table('subscriptions')
                ->where('id', $subscription)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();
            if (! $record) {
                return response()->json(['message' => 'Subscription not found.'], 404);
            }
            if ($record->state !== 'active' || $record->ends_at <= now()->toDateTimeString()) {
                return response()->json(['message' => 'This subscription is not active.'], 409);
            }

            DB::table('subscriptions')->where('id', $subscription)->update([
                'state' => 'cancelled',
                'ends_at' => now(),
                'updated_at' => now(),
            ]);
            $this->recordEvent($subscription, 'subscription_cancelled', ['cancelled_by' => $userId]);

            return true;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json([
            'message' => 'Subscription cancelled.',
            'data' => $this->subscriptionData($this->subscriptionQuery()->where('subscriptions.id', $subscription)->first()),
        ]);
    }

    private function currentSubscription(int $userId): ?object
    {
        return $this->subscriptionQuery()
            ->where('subscriptions.user_id', $userId)
            ->where('subscriptions.state', 'active')
            ->where('subscriptions.starts_at', '<=', now())
            ->where('subscriptions.ends_at', '>', now())
            ->where('subscription_plans.is_active', true)
            ->orderByDesc('subscriptions.ends_at')
            ->first();
    }

    private function subscriptionQuery(): Builder
    {
        return DB::table('subscriptions')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'subscriptions.plan_id')
            ->join('currencies', 'currencies.id', '=', 'subscription_plans.currency_id')
            ->select(
                'subscriptions.*',
                'subscription_plans.code as plan_code',
                'subscription_plans.name as plan_name',
                'subscription_plans.amount_minor',
                'subscription_plans.duration_days',
                'currencies.id as currency_id',
                'currencies.code as currency_code',
                'currencies.minor_unit',
            );
    }

    private function planData(object $plan): array
    {
        return [
            'id' => (int) $plan->id,
            'code' => $plan->code,
            'name' => $plan->name,
            'amount_minor' => (int) $plan->amount_minor,
            'duration_days' => (int) $plan->duration_days,
            'currency' => ['id' => (int) $plan->currency_id, 'code' => $plan->currency_code, 'minor_unit' => (int) $plan->minor_unit],
        ];
    }

    private function subscriptionData(?object $subscription): array
    {
        if ($subscription === null) {
            return [];
        }

        return [
            'id' => (int) $subscription->id,
            'plan' => [
                'id' => (int) $subscription->plan_id,
                'code' => $subscription->plan_code,
                'name' => $subscription->plan_name,
                'amount_minor' => (int) $subscription->amount_minor,
                'duration_days' => (int) $subscription->duration_days,
                'currency' => ['id' => (int) $subscription->currency_id, 'code' => $subscription->currency_code, 'minor_unit' => (int) $subscription->minor_unit],
            ],
            'state' => $subscription->state === 'active' && $subscription->ends_at <= now()->toDateTimeString()
                ? 'expired'
                : $subscription->state,
            'starts_at' => $subscription->starts_at,
            'ends_at' => $subscription->ends_at,
            'created_at' => $subscription->created_at,
        ];
    }

    /** @param array<string, int|string> $details */
    private function recordEvent(int $subscriptionId, string $eventType, array $details): void
    {
        DB::table('subscription_events')->insert([
            'subscription_id' => $subscriptionId,
            'event_type' => $eventType,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
