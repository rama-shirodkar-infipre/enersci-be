<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\LiveKitTokenService;
use App\Services\PlatformConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConsultationWorkflowController extends Controller
{
    /** Create a 30-minute quote for an accepted consultation. */
    public function createQuote(Request $request, int $consultation, PlatformConfigurationService $configuration): JsonResponse
    {
        $patientId = $request->user()->id;

        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        $result = DB::transaction(function () use ($consultation, $patientId, $validated, $configuration): array|JsonResponse {
            $record = DB::table('consultations')
                ->where('id', $consultation)
                ->where(fn ($query) => $query->where('patient_id', $patientId)->orWhere('created_by', $patientId))
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if (! in_array($record->state, ['accepted', 'awaiting_payment'], true)) {
                return response()->json(['message' => 'A quote is available after a cardiologist accepts the consultation.'], 409);
            }

            if ($record->quote_id !== null) {
                $currentQuote = DB::table('quotes')->where('id', $record->quote_id)->first();

                if ($currentQuote && now()->lessThan($currentQuote->expires_at)) {
                    return [
                        'quote' => $this->quoteData((int) $currentQuote->id),
                        'consultation_version' => (int) $record->version,
                    ];
                }
            }

            $patientProfile = DB::table('patient_profiles')->where('user_id', $record->patient_id)->first();
            $now = now();

            $rateQuery = DB::table('service_tier_rates')
                ->join('service_tiers', 'service_tiers.id', '=', 'service_tier_rates.service_tier_id')
                ->join('service_modes', 'service_modes.id', '=', 'service_tier_rates.service_mode_id')
                ->join('currencies', 'currencies.id', '=', 'service_tier_rates.currency_id')
                ->leftJoin('regions as rate_regions', 'rate_regions.id', '=', 'service_tier_rates.region_id')
                ->leftJoin('countries as rate_countries', 'rate_countries.id', '=', 'rate_regions.country_id')
                ->where('service_tier_rates.service_tier_id', $record->service_tier_id)
                ->where('service_tier_rates.service_mode_id', $record->service_mode_id)
                ->where('service_tiers.is_enabled', true)
                ->where('service_modes.is_active', true)
                ->where('currencies.is_active', true)
                ->where('service_tier_rates.effective_from', '<=', $now)
                ->where(function ($query) use ($now): void {
                    $query->whereNull('service_tier_rates.effective_to')
                        ->orWhere('service_tier_rates.effective_to', '>', $now);
                })
                ->where(function ($query): void {
                    $query->whereNull('service_tier_rates.region_id')
                        ->orWhere(function ($regionQuery): void {
                            $regionQuery->where('rate_regions.is_active', true)
                                ->where('rate_countries.is_active', true);
                        });
                })
                ->select(
                    'service_tier_rates.*',
                    'service_tiers.name as service_tier_name',
                    'currencies.code as currency_code',
                    'currencies.minor_unit',
                );

            if ($patientProfile?->region_id !== null) {
                $rateQuery->where(function ($query) use ($patientProfile): void {
                    $query->where('service_tier_rates.region_id', $patientProfile->region_id)
                        ->orWhereNull('service_tier_rates.region_id');
                });
            } else {
                $rateQuery->whereNull('service_tier_rates.region_id');
            }

            $rate = $rateQuery
                ->orderByRaw('service_tier_rates.region_id IS NULL')
                ->orderByDesc('service_tier_rates.effective_from')
                ->first();

            if (! $rate) {
                return response()->json(['message' => 'No active price is configured for this consultation.'], 422);
            }

            $amountMinor = (int) $rate->amount_minor;
            $currencyId = (int) $rate->currency_id;
            $tariffVersion = 'rate-'.$rate->id;
            $feeOverride = $configuration->feeOverride((string) ($record->booking_type ?? 'scheduled'));
            if ($feeOverride !== null) {
                $amountMinor = $feeOverride['amount_minor'];
                $currencyId = $feeOverride['currency_id'];
                $rate->currency_code = $feeOverride['currency_code'];
                $tariffVersion = 'platform-configuration-'.$feeOverride['version'];
            }

            $expiresAt = $now->copy()->addMinutes(30);
            $checksum = hash('sha256', implode('|', [
                $record->id,
                $tariffVersion,
                $amountMinor,
                $currencyId,
                $now->format('Y-m-d H:i:s.u'),
            ]));

            $quoteId = DB::table('quotes')->insertGetId([
                'consultation_id' => $record->id,
                'currency_id' => $currencyId,
                'amount_minor' => $amountMinor,
                'tariff_version' => $tariffVersion,
                'checksum' => $checksum,
                'expires_at' => $expiresAt,
                'created_at' => $now,
            ]);

            DB::table('quote_items')->insert([
                'quote_id' => $quoteId,
                'code' => 'consultation_fee',
                'description' => $rate->service_tier_name.' consultation fee',
                'amount_minor' => $amountMinor,
                'created_at' => $now,
            ]);

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'quote_id' => $quoteId,
                'state' => 'awaiting_payment',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $eventType = $record->state === 'accepted'
                ? 'consultation.awaiting_payment'
                : 'consultation.quote_refreshed';

            $this->recordTransition(
                (int) $record->id,
                $eventType,
                $record->state,
                'awaiting_payment',
                $patientId,
                null,
                $nextVersion,
            );

            return [
                'quote' => $this->quoteData($quoteId),
                'consultation_version' => $nextVersion,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result]);
    }

    /** Record a successful payment using the local-only simulated provider. */
    public function simulatePaymentSuccess(Request $request, int $consultation): JsonResponse
    {
        if (! $this->simulationIsEnabled()) {
            return $this->simulationUnavailable();
        }

        $patientId = $request->user()->id;

        if (! $this->isPatient($patientId)) {
            return response()->json(['message' => 'This account does not have the Patient role.'], 403);
        }

        $input = $request->all();
        $input['idempotency_key'] = $request->header('Idempotency-Key');
        $validated = validator($input, [
            'idempotency_key' => ['required', 'string', 'min:8', 'max:120'],
            'version' => ['required', 'integer', 'min:1'],
        ])->validate();
        $storedIdempotencyKey = hash('sha256', $patientId.'|'.$validated['idempotency_key']);

        $result = DB::transaction(function () use ($consultation, $patientId, $validated, $storedIdempotencyKey): array|JsonResponse {
            $record = DB::table('consultations')
                ->where('id', $consultation)
                ->where(fn ($query) => $query->where('patient_id', $patientId)->orWhere('created_by', $patientId))
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            $existingAttempt = DB::table('payment_attempts')
                ->where('idempotency_key', $storedIdempotencyKey)
                ->first();

            if ($existingAttempt) {
                if ((int) $existingAttempt->quote_id === (int) $record->quote_id
                    && $existingAttempt->state === 'confirmed') {
                    return ['payment' => $this->paymentData((int) $existingAttempt->id)];
                }

                return response()->json(['message' => 'This idempotency key was already used for another payment.'], 409);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'awaiting_payment' || $record->quote_id === null) {
                return response()->json(['message' => 'Create a quote before simulating payment.'], 409);
            }

            $quote = DB::table('quotes')->where('id', $record->quote_id)->lockForUpdate()->first();

            if (! $quote || now()->greaterThanOrEqualTo($quote->expires_at)) {
                return response()->json(['message' => 'This quote has expired. Create a new quote.'], 409);
            }

            $provider = DB::table('payment_providers')
                ->where('code', 'simulated')
                ->where('is_active', true)
                ->first();

            if (! $provider) {
                return response()->json([
                    'message' => 'Create an active payment provider with the code simulated before using this local test endpoint.',
                ], 409);
            }

            $now = now();
            $externalReference = 'SIM-'.Str::uuid();
            $paymentId = DB::table('payment_attempts')->insertGetId([
                'quote_id' => $quote->id,
                'provider_id' => $provider->id,
                'idempotency_key' => $storedIdempotencyKey,
                'external_reference' => $externalReference,
                'amount_minor' => $quote->amount_minor,
                'currency_id' => $quote->currency_id,
                'state' => 'initiated',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('payment_attempts')->where('id', $paymentId)->update([
                'state' => 'confirmed',
                'provider_status' => 'simulated_success',
                'updated_at' => $now,
            ]);

            DB::table('ledger_entries')->insert([
                'consultation_id' => $record->id,
                'payment_attempt_id' => $paymentId,
                'entry_type' => 'payment_captured',
                'amount_minor' => $quote->amount_minor,
                'currency_id' => $quote->currency_id,
                'occurred_at' => $now,
                'reference' => $externalReference,
                'created_at' => $now,
            ]);

            if ($record->clinician_id !== null) {
                $patientRegionId = DB::table('patient_profiles')->where('user_id', $record->patient_id)->value('region_id');
                $commissionBasisPoints = $this->commissionBasisPoints((int) $record->service_tier_id, $patientRegionId === null ? null : (int) $patientRegionId, $now->toDateTimeString());
                $commissionMinor = intdiv(((int) $quote->amount_minor * $commissionBasisPoints) + 5000, 10000);
                $clinicianEarningMinor = (int) $quote->amount_minor - $commissionMinor;

                if ($commissionMinor > 0) {
                    DB::table('ledger_entries')->insert([
                        'consultation_id' => $record->id,
                        'payment_attempt_id' => $paymentId,
                        'entry_type' => 'platform_commission',
                        'amount_minor' => $commissionMinor,
                        'currency_id' => $quote->currency_id,
                        'occurred_at' => $now,
                        'reference' => $externalReference,
                        'created_at' => $now,
                    ]);
                }

                DB::table('ledger_entries')->insert([
                    'consultation_id' => $record->id,
                    'payment_attempt_id' => $paymentId,
                    'entry_type' => 'clinician_earning',
                    'amount_minor' => $clinicianEarningMinor,
                    'currency_id' => $quote->currency_id,
                    'occurred_at' => $now,
                    'reference' => $externalReference,
                    'created_at' => $now,
                ]);
            }

            DB::table('receipts')->insert([
                'payment_attempt_id' => $paymentId,
                'receipt_number' => 'SIM-REC-'.$paymentId,
                'issued_at' => $now,
                'created_at' => $now,
            ]);

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'confirmed',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $this->recordTransition(
                (int) $record->id,
                'consultation.payment_confirmed',
                $record->state,
                'confirmed',
                $patientId,
                null,
                $nextVersion,
            );

            return ['payment' => $this->paymentData($paymentId)];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result['payment']], 201);
    }

    /** Start a simulated video visit and mark the consultation as in progress. */
    public function startVideoSession(Request $request, int $consultation): JsonResponse
    {
        if (! $this->simulationIsEnabled()) {
            return $this->simulationUnavailable();
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);
        $userId = $request->user()->id;

        $result = DB::transaction(function () use ($consultation, $validated, $userId): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || ! $this->isConsultationParticipant($record, $userId)) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ((int) $record->version !== (int) $validated['version']) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'confirmed') {
                return response()->json(['message' => 'A confirmed consultation is required to start the video session.'], 409);
            }

            $now = now();
            $sessionId = DB::table('consultation_sessions')->insertGetId([
                'consultation_id' => $record->id,
                'provider' => 'simulated',
                'state' => 'active',
                'starts_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordSessionEvent($sessionId, $userId, 'started', 'connected');

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'in_progress',
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $this->recordTransition(
                (int) $record->id,
                'consultation.started',
                $record->state,
                'in_progress',
                $userId,
                null,
                $nextVersion,
            );

            return [
                'consultation' => DB::table('consultations')->where('id', $record->id)->first(),
                'session' => DB::table('consultation_sessions')->where('id', $sessionId)->first(),
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result], 201);
    }

    /** End a simulated visit and create a draft clinical report. */
    public function endVideoSession(Request $request, int $consultation): JsonResponse
    {
        if (! $this->simulationIsEnabled()) {
            return $this->simulationUnavailable();
        }

        $clinicianId = $request->user()->id;

        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist account is required to end the session.'], 403);
        }

        $validated = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
        ]);

        return $this->completeActiveVideoSession($consultation, $clinicianId, (int) $validated['version']);
    }

    /** Create or join a LiveKit video consultation room and mint a short-lived participant token. */
    public function joinVideoSession(Request $request, int $consultation, LiveKitTokenService $liveKit): JsonResponse
    {
        if (! $liveKit->isConfigured()) {
            return response()->json([
                'message' => 'LiveKit video is not configured on this server yet.',
                'livekit_configured' => false,
            ], 503);
        }

        $validated = $request->validate([
            'version' => ['sometimes', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $userId = (int) $user->id;
        $participantName = trim((string) ($user->name ?? 'Participant')) ?: 'Participant';
        $identity = 'user-'.$userId;

        $result = DB::transaction(function () use ($consultation, $validated, $userId, $participantName, $identity, $liveKit): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || ! $this->isConsultationParticipant($record, $userId)) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if (! in_array($record->state, ['confirmed', 'in_progress'], true)) {
                return response()->json(['message' => 'A confirmed or in-progress consultation is required to join the video session.'], 409);
            }

            $now = now();
            $roomName = $liveKit->roomNameForConsultation((int) $record->id);
            $session = DB::table('consultation_sessions')
                ->where('consultation_id', $record->id)
                ->where('state', 'active')
                ->whereNull('ends_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($record->state === 'confirmed') {
                if (isset($validated['version']) && (int) $record->version !== (int) $validated['version']) {
                    return $this->versionConflict((int) $record->version);
                }

                if (! $session) {
                    $sessionId = DB::table('consultation_sessions')->insertGetId([
                        'consultation_id' => $record->id,
                        'provider' => 'livekit',
                        'provider_room_ref' => $roomName,
                        'state' => 'active',
                        'starts_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $session = DB::table('consultation_sessions')->where('id', $sessionId)->first();
                } else {
                    $roomName = $session->provider_room_ref ?: $roomName;
                    DB::table('consultation_sessions')->where('id', $session->id)->update([
                        'provider' => 'livekit',
                        'provider_room_ref' => $roomName,
                        'updated_at' => $now,
                    ]);
                    $session = DB::table('consultation_sessions')->where('id', $session->id)->first();
                }

                $nextVersion = (int) $record->version + 1;
                DB::table('consultations')->where('id', $record->id)->update([
                    'state' => 'in_progress',
                    'version' => $nextVersion,
                    'updated_at' => $now,
                ]);
                $this->recordTransition(
                    (int) $record->id,
                    'consultation.started',
                    $record->state,
                    'in_progress',
                    $userId,
                    null,
                    $nextVersion,
                );
                $record = DB::table('consultations')->where('id', $record->id)->first();
            } else {
                if (! $session) {
                    $sessionId = DB::table('consultation_sessions')->insertGetId([
                        'consultation_id' => $record->id,
                        'provider' => 'livekit',
                        'provider_room_ref' => $roomName,
                        'state' => 'active',
                        'starts_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $session = DB::table('consultation_sessions')->where('id', $sessionId)->first();
                } else {
                    $roomName = $session->provider_room_ref ?: $roomName;
                    if ($session->provider !== 'livekit' || $session->provider_room_ref !== $roomName) {
                        DB::table('consultation_sessions')->where('id', $session->id)->update([
                            'provider' => 'livekit',
                            'provider_room_ref' => $roomName,
                            'updated_at' => $now,
                        ]);
                        $session = DB::table('consultation_sessions')->where('id', $session->id)->first();
                    }
                }
            }

            $this->recordSessionEvent((int) $session->id, $userId, 'joined', 'connected');

            $token = $liveKit->createParticipantToken($roomName, $identity, $participantName);

            return [
                'provider' => 'livekit',
                'url' => $liveKit->websocketUrl(),
                'token' => $token,
                'room_name' => $roomName,
                'participant_identity' => $identity,
                'participant_name' => $participantName,
                'consultation' => $record,
                'session' => $session,
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result]);
    }

    /** End an active LiveKit video consultation and create a draft clinical report. */
    public function endLiveVideoSession(Request $request, int $consultation): JsonResponse
    {
        $clinicianId = (int) $request->user()->id;

        if (! $this->isClinician($clinicianId) || ! $this->hasVerifiedClinicianProfile($clinicianId)) {
            return response()->json(['message' => 'A verified cardiologist account is required to end the session.'], 403);
        }

        $validated = $request->validate([
            'version' => ['sometimes', 'integer', 'min:1'],
        ]);

        return $this->completeActiveVideoSession(
            $consultation,
            $clinicianId,
            isset($validated['version']) ? (int) $validated['version'] : null,
        );
    }

    private function completeActiveVideoSession(int $consultation, int $clinicianId, ?int $expectedVersion): JsonResponse
    {
        $result = DB::transaction(function () use ($consultation, $expectedVersion, $clinicianId): array|JsonResponse {
            $record = DB::table('consultations')->where('id', $consultation)->lockForUpdate()->first();

            if (! $record || (int) $record->clinician_id !== $clinicianId) {
                return response()->json(['message' => 'Consultation not found.'], 404);
            }

            if ($expectedVersion !== null && (int) $record->version !== $expectedVersion) {
                return $this->versionConflict((int) $record->version);
            }

            if ($record->state !== 'in_progress') {
                return response()->json(['message' => 'Only an in-progress consultation can be completed.'], 409);
            }

            $session = DB::table('consultation_sessions')
                ->where('consultation_id', $record->id)
                ->where('state', 'active')
                ->whereNull('ends_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $session) {
                return response()->json(['message' => 'No active video session was found.'], 409);
            }

            $now = now();
            DB::table('consultation_sessions')->where('id', $session->id)->update([
                'state' => 'completed',
                'ends_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordSessionEvent((int) $session->id, $clinicianId, 'ended', 'disconnected');

            if (! DB::table('clinical_reports')->where('consultation_id', $record->id)->exists()) {
                DB::table('clinical_reports')->insert([
                    'consultation_id' => $record->id,
                    'state' => 'draft',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $nextVersion = (int) $record->version + 1;
            DB::table('consultations')->where('id', $record->id)->update([
                'state' => 'completed',
                'ends_at' => $now,
                'version' => $nextVersion,
                'updated_at' => $now,
            ]);

            $this->recordTransition(
                (int) $record->id,
                'consultation.completed',
                $record->state,
                'completed',
                $clinicianId,
                null,
                $nextVersion,
            );

            return [
                'consultation' => DB::table('consultations')->where('id', $record->id)->first(),
                'session' => DB::table('consultation_sessions')->where('id', $session->id)->first(),
            ];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        return response()->json(['data' => $result]);
    }

    private function quoteData(int $quoteId): array
    {
        $quote = DB::table('quotes')
            ->join('currencies', 'currencies.id', '=', 'quotes.currency_id')
            ->where('quotes.id', $quoteId)
            ->select('quotes.*', 'currencies.code as currency_code')
            ->first();

        return [
            'id' => $quote->id,
            'amount_minor' => (int) $quote->amount_minor,
            'currency_code' => $quote->currency_code,
            'tariff_version' => $quote->tariff_version,
            'expires_at' => $quote->expires_at,
            'items' => DB::table('quote_items')
                ->where('quote_id', $quoteId)
                ->get(['code', 'description', 'amount_minor']),
        ];
    }

    private function paymentData(int $paymentId): array
    {
        $payment = DB::table('payment_attempts')
            ->join('receipts', 'receipts.payment_attempt_id', '=', 'payment_attempts.id')
            ->join('quotes', 'quotes.id', '=', 'payment_attempts.quote_id')
            ->join('consultations', 'consultations.id', '=', 'quotes.consultation_id')
            ->where('payment_attempts.id', $paymentId)
            ->select(
                'payment_attempts.id',
                'payment_attempts.state',
                'payment_attempts.provider_status',
                'payment_attempts.external_reference',
                'payment_attempts.amount_minor',
                'payment_attempts.currency_id',
                'consultations.version as consultation_version',
                'receipts.receipt_number',
                'receipts.issued_at',
            )
            ->first();

        return (array) $payment;
    }

    private function recordSessionEvent(int $sessionId, int $userId, string $eventType, string $connectionState): void
    {
        DB::table('consultation_session_events')->insert([
            'session_id' => $sessionId,
            'user_id' => $userId,
            'event_type' => $eventType,
            'provider_at' => now(),
            'connectivity_state' => $connectionState,
            'created_at' => now(),
        ]);
    }

    private function recordTransition(
        int $consultationId,
        string $eventType,
        ?string $fromState,
        string $toState,
        int $actorId,
        ?string $reason,
        int $version,
    ): void {
        $now = now();

        DB::table('consultation_events')->insert([
            'consultation_id' => $consultationId,
            'event_type' => $eventType,
            'from_state' => $fromState,
            'to_state' => $toState,
            'actor_id' => $actorId,
            'reason' => $reason,
            'version' => $version,
            'created_at' => $now,
        ]);

        DB::table('outbox_messages')->insert([
            'event_type' => $eventType,
            'resource_type' => 'consultation',
            'resource_id' => (string) $consultationId,
            'payload' => json_encode([
                'consultation_id' => $consultationId,
                'state' => $toState,
                'version' => $version,
            ], JSON_THROW_ON_ERROR),
            'available_at' => $now,
            'created_at' => $now,
        ]);
    }

    private function isConsultationParticipant(object $consultation, int $userId): bool
    {
        $isPatient = ((int) $consultation->patient_id === $userId || (int) ($consultation->created_by ?? 0) === $userId)
            && $this->isPatient($userId);
        $isAssignedClinician = (int) $consultation->clinician_id === $userId
            && $this->isClinician($userId)
            && $this->hasVerifiedClinicianProfile($userId);

        return $isPatient || $isAssignedClinician;
    }

    private function isPatient(int $userId): bool
    {
        return $this->hasActiveRole($userId, 3);
    }

    private function hasActiveRole(int $userId, int $roleId): bool
    {
        return DB::table('role_assignments')
            ->where('user_id', $userId)
            ->where('role_id', $roleId)
            ->where(function ($query): void {
                $query->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($query): void {
                $query->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();
    }

    private function isClinician(int $userId): bool
    {
        return $this->hasActiveRole($userId, 4);
    }

    private function hasVerifiedClinicianProfile(int $userId): bool
    {
        return DB::table('clinician_profiles')
            ->where('user_id', $userId)
            ->where('verification_status', 'verified')
            ->exists();
    }

    private function commissionBasisPoints(int $serviceTierId, ?int $regionId, string $at): int
    {
        $rule = DB::table('commission_rules')
            ->where(fn ($query) => $query->whereNull('service_tier_id')->orWhere('service_tier_id', $serviceTierId))
            ->where(fn ($query) => $query->whereNull('region_id')->orWhere('region_id', $regionId))
            ->where('effective_from', '<=', $at)
            ->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->orderByRaw('(CASE WHEN service_tier_id IS NULL THEN 0 ELSE 1 END + CASE WHEN region_id IS NULL THEN 0 ELSE 1 END) DESC')
            ->orderByDesc('service_tier_id')
            ->orderByDesc('region_id')
            ->first(['percent_basis_points']);

        return $rule === null ? 0 : (int) $rule->percent_basis_points;
    }

    private function versionConflict(int $currentVersion): JsonResponse
    {
        return response()->json([
            'message' => 'This consultation has changed. Reload it and try again.',
            'current_version' => $currentVersion,
        ], 409);
    }

    private function simulationIsEnabled(): bool
    {
        return app()->environment('local', 'testing');
    }

    private function simulationUnavailable(): JsonResponse
    {
        return response()->json(['message' => 'Simulation endpoints are only available during local development and testing.'], 404);
    }
}
