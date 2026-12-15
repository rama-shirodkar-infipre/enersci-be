<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SupportTicketController extends Controller
{
    /** Create a support ticket for the signed-in user. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:support_categories,id'],
            'priority_id' => ['required', 'integer', 'exists:support_priorities,id'],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:5', 'max:4000'],
        ]);

        $categoryIsActive = DB::table('support_categories')->where('id', $validated['category_id'])->where('is_active', true)->exists();
        $priorityIsActive = DB::table('support_priorities')->where('id', $validated['priority_id'])->where('is_active', true)->exists();
        if (! $categoryIsActive || ! $priorityIsActive) {
            return response()->json(['message' => 'Choose an active support category and priority.'], 422);
        }

        $ticketId = DB::transaction(function () use ($request, $validated): int {
            $now = now();
            $ticketId = DB::table('support_tickets')->insertGetId([
                'requester_id' => $request->user()->id,
                'category_id' => $validated['category_id'],
                'priority_id' => $validated['priority_id'],
                'subject' => trim($validated['subject']),
                'description' => trim($validated['description']),
                'assigned_to' => null,
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->recordEvent($ticketId, (int) $request->user()->id, 'created', null);

            return $ticketId;
        });

        $eventKey = 'support-ticket:'.$ticketId.':created';
        app(NotificationService::class)->notify(
            'support_ticket.created', $this->supportStaffIds(), $eventKey,
            ['ticket_id' => $ticketId],
        );

        return response()->json([
            'message' => 'Your support ticket has been submitted.',
            'data' => $this->loadTicketData($ticketId, true),
        ], 201);
    }

    /** Create a support ticket on behalf of a requester from the operations desk. */
    public function adminStore(Request $request): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->isSupportStaff($actorId)) {
            return response()->json(['message' => 'Support staff or admin access is required.'], 403);
        }

        $validated = $request->validate([
            'requester_id' => ['required', 'integer', 'exists:users,id'],
            'category_id' => ['required', 'integer', 'exists:support_categories,id'],
            'priority_id' => ['required', 'integer', 'exists:support_priorities,id'],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:5', 'max:4000'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);
        if (! DB::table('users')->where('id', $validated['requester_id'])->where('status', 'active')->exists()) {
            return response()->json(['message' => 'Choose an active requester account.'], 422);
        }
        if (! DB::table('support_categories')->where('id', $validated['category_id'])->where('is_active', true)->exists()
            || ! DB::table('support_priorities')->where('id', $validated['priority_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active support category and priority.'], 422);
        }
        if (! empty($validated['assigned_to']) && ! $this->isSupportStaff((int) $validated['assigned_to'])) {
            return response()->json(['message' => 'Assign the ticket to an active admin or support staff member.'], 422);
        }

        $ticketId = DB::transaction(function () use ($validated, $actorId): int {
            $now = now();
            $ticketId = DB::table('support_tickets')->insertGetId([
                'requester_id' => $validated['requester_id'],
                'category_id' => $validated['category_id'],
                'priority_id' => $validated['priority_id'],
                'subject' => trim($validated['subject']),
                'description' => trim($validated['description']),
                'assigned_to' => $validated['assigned_to'] ?? null,
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->recordEvent($ticketId, $actorId, 'created_by_admin', 'Ticket created on behalf of requester.');
            DB::table('audit_events')->insert([
                'actor_id' => $actorId,
                'action' => 'support_ticket.created_by_admin',
                'resource_type' => 'support_ticket',
                'resource_id' => (string) $ticketId,
                'created_at' => $now,
            ]);

            return $ticketId;
        });

        app(NotificationService::class)->notify(
            'support_ticket.created',
            array_merge([$validated['requester_id']], $this->supportStaffIds()),
            'support-ticket:'.$ticketId.':created-by-admin',
            ['ticket_id' => $ticketId],
        );

        return response()->json([
            'message' => 'Support ticket created.',
            'data' => $this->loadTicketData($ticketId, true),
        ], 201);
    }

    /** List support tickets opened by the signed-in user. */
    public function index(Request $request): JsonResponse
    {
        $tickets = $this->ticketQuery()
            ->where('support_tickets.requester_id', $request->user()->id)
            ->orderByDesc('support_tickets.updated_at')
            ->paginate(20)
            ->through(fn (object $ticket): array => $this->ticketData($ticket));

        return response()->json($tickets);
    }

    /** Show one ticket only to its requester. */
    public function show(Request $request, int $ticket): JsonResponse
    {
        $data = $this->loadTicketData($ticket, true, (int) $request->user()->id);
        if ($data === null) {
            return response()->json(['message' => 'Support ticket not found.'], 404);
        }

        return response()->json(['data' => $data]);
    }

    /** Close a support ticket owned by the signed-in user. */
    public function close(Request $request, int $ticket): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $result = DB::transaction(function () use ($ticket, $userId): JsonResponse|array {
            $record = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            if (! $record || (int) $record->requester_id !== $userId) {
                return response()->json(['message' => 'Support ticket not found.'], 404);
            }
            if ($record->state === 'closed') {
                return response()->json(['message' => 'This support ticket is already closed.'], 409);
            }

            DB::table('support_tickets')->where('id', $ticket)->update(['state' => 'closed', 'updated_at' => now()]);
            $this->recordEvent($ticket, $userId, 'closed_by_requester', null);

            return ['requester_id' => $userId];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        app(NotificationService::class)->notify(
            'support_ticket.updated', $this->supportStaffIds(), 'support-ticket:'.$ticket.':closed',
            ['ticket_id' => $ticket, 'status' => 'closed'],
        );

        return response()->json(['data' => $this->loadTicketData($ticket, true)]);
    }

    /** List tickets for administrators and support staff. */
    public function adminIndex(Request $request): JsonResponse
    {
        if (! $this->isSupportStaff((int) $request->user()->id)) {
            return response()->json(['message' => 'Support staff or admin access is required.'], 403);
        }

        $filters = $request->validate([
            'state' => ['sometimes', Rule::in(['open', 'in_progress', 'waiting_for_user', 'resolved', 'closed'])],
            'category_id' => ['sometimes', 'integer', 'exists:support_categories,id'],
            'assigned_to' => ['sometimes', 'integer', 'exists:users,id'],
        ]);

        $tickets = $this->ticketQuery()
            ->when(isset($filters['state']), fn (Builder $query) => $query->where('support_tickets.state', $filters['state']))
            ->when(isset($filters['category_id']), fn (Builder $query) => $query->where('support_tickets.category_id', $filters['category_id']))
            ->when(isset($filters['assigned_to']), fn (Builder $query) => $query->where('support_tickets.assigned_to', $filters['assigned_to']))
            ->orderByRaw("CASE WHEN support_tickets.state IN ('open', 'in_progress', 'waiting_for_user') THEN 0 ELSE 1 END")
            ->orderByDesc('support_tickets.updated_at')
            ->paginate(20)
            ->through(fn (object $ticket): array => $this->ticketData($ticket));

        return response()->json(array_merge($tickets->toArray(), $this->adminSlaSummary()));
    }

    /** Show a ticket and its public replies to support staff or an administrator. */
    public function adminShow(Request $request, int $ticket): JsonResponse
    {
        if (! $this->isSupportStaff((int) $request->user()->id)) {
            return response()->json(['message' => 'Support staff or admin access is required.'], 403);
        }

        $data = $this->loadTicketData($ticket, true);
        if ($data === null) {
            return response()->json(['message' => 'Support ticket not found.'], 404);
        }

        return response()->json(['data' => $data]);
    }

    /** Reply to a user, assign the ticket, or change its state. */
    public function respond(Request $request, int $ticket): JsonResponse
    {
        $actorId = (int) $request->user()->id;
        if (! $this->isSupportStaff($actorId)) {
            return response()->json(['message' => 'Support staff or admin access is required.'], 403);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:2', 'max:4000'],
            'state' => ['sometimes', Rule::in(['open', 'in_progress', 'waiting_for_user', 'resolved', 'closed'])],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
        ]);

        if (isset($validated['assigned_to']) && ! $this->isSupportStaff((int) $validated['assigned_to'])) {
            return response()->json(['message' => 'Assign the ticket to an active admin or support staff member.'], 422);
        }

        $result = DB::transaction(function () use ($ticket, $actorId, $validated): JsonResponse|array {
            $record = DB::table('support_tickets')->where('id', $ticket)->lockForUpdate()->first();
            if (! $record) {
                return response()->json(['message' => 'Support ticket not found.'], 404);
            }
            if ($record->state === 'closed') {
                return response()->json(['message' => 'Closed tickets cannot be updated.'], 409);
            }

            $updates = ['updated_at' => now()];
            if (array_key_exists('state', $validated)) {
                $updates['state'] = $validated['state'];
            }
            if (array_key_exists('assigned_to', $validated)) {
                $updates['assigned_to'] = $validated['assigned_to'];
            }
            DB::table('support_tickets')->where('id', $ticket)->update($updates);
            $this->recordEvent($ticket, $actorId, 'response', trim($validated['message']));

            if (isset($validated['state']) && $validated['state'] !== $record->state) {
                $this->recordEvent($ticket, $actorId, 'state_changed', 'Ticket status changed to '.$validated['state'].'.');
            }
            if (array_key_exists('assigned_to', $validated) && $validated['assigned_to'] !== $record->assigned_to) {
                $this->recordEvent($ticket, $actorId, 'assignment_changed', 'Support ticket assignment was updated.');
            }

            return ['requester_id' => (int) $record->requester_id, 'state' => $updates['state'] ?? $record->state];
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        app(NotificationService::class)->notify(
            'support_ticket.updated', [$result['requester_id']],
            'support-ticket:'.$ticket.':updated:'.now()->format('YmdHis.u'),
            ['ticket_id' => $ticket, 'status' => $result['state']],
        );

        return response()->json(['data' => $this->loadTicketData($ticket, true)]);
    }

    private function ticketQuery(): Builder
    {
        return DB::table('support_tickets')
            ->join('support_categories', 'support_categories.id', '=', 'support_tickets.category_id')
            ->join('support_priorities', 'support_priorities.id', '=', 'support_tickets.priority_id')
            ->join('users as requesters', 'requesters.id', '=', 'support_tickets.requester_id')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'support_tickets.assigned_to')
            ->select(
                'support_tickets.*',
                'support_categories.code as category_code',
                'support_categories.name as category_name',
                'support_priorities.code as priority_code',
                'support_priorities.name as priority_name',
                'support_priorities.sla_minutes as sla_minutes',
                'requesters.name as requester_name',
                'assignees.name as assignee_name',
            );
    }

    private function loadTicketData(int $ticketId, bool $withEvents, ?int $requesterId = null): ?array
    {
        $query = $this->ticketQuery()->where('support_tickets.id', $ticketId);
        if ($requesterId !== null) {
            $query->where('support_tickets.requester_id', $requesterId);
        }
        $ticket = $query->first();
        if (! $ticket) {
            return null;
        }

        $data = $this->ticketData($ticket);
        if ($withEvents) {
            $data['events'] = DB::table('support_ticket_events')
                ->leftJoin('users as event_actors', 'event_actors.id', '=', 'support_ticket_events.actor_id')
                ->where('support_ticket_events.ticket_id', $ticketId)
                ->orderBy('support_ticket_events.id')
                ->get(['support_ticket_events.actor_id', 'event_actors.name as actor_name', 'support_ticket_events.event_type', 'support_ticket_events.note', 'support_ticket_events.created_at'])
                ->map(fn (object $event): array => [
                    'actor_id' => $event->actor_id === null ? null : (int) $event->actor_id,
                    'actor_name' => $event->actor_name,
                    'type' => $event->event_type,
                    'message' => $event->note,
                    'created_at' => $event->created_at,
                ]);
        }

        return $data;
    }

    private function ticketData(object $ticket): array
    {
        return [
            'id' => (int) $ticket->id,
            'requester' => ['id' => (int) $ticket->requester_id, 'name' => $ticket->requester_name],
            'category' => ['id' => (int) $ticket->category_id, 'code' => $ticket->category_code, 'name' => $ticket->category_name],
            'priority' => ['id' => (int) $ticket->priority_id, 'code' => $ticket->priority_code, 'name' => $ticket->priority_name],
            'subject' => $ticket->subject,
            'description' => $ticket->description,
            'state' => $ticket->state,
            'assigned_to' => $ticket->assigned_to === null ? null : [
                'id' => (int) $ticket->assigned_to,
                'name' => $ticket->assignee_name,
            ],
            'created_at' => $ticket->created_at,
            'updated_at' => $ticket->updated_at,
        ];
    }

    /** Global SLA metrics for active tickets with a configured priority target. */
    private function adminSlaSummary(): array
    {
        $dueAt = 'DATE_ADD(support_tickets.created_at, INTERVAL support_priorities.sla_minutes MINUTE)';
        $row = DB::table('support_tickets')
            ->join('support_priorities', 'support_priorities.id', '=', 'support_tickets.priority_id')
            ->whereIn('support_tickets.state', ['open', 'in_progress', 'waiting_for_user'])
            ->whereNotNull('support_priorities.sla_minutes')
            ->selectRaw("COUNT(*) as tracked_count, SUM(CASE WHEN DATE($dueAt) = ? THEN 1 ELSE 0 END) as due_today_count, SUM(CASE WHEN $dueAt >= ? THEN 1 ELSE 0 END) as within_count", [now()->toDateString(), now()->toDateTimeString()])
            ->first();
        $tracked = (int) ($row->tracked_count ?? 0);

        return [
            'due_today_count' => (int) ($row->due_today_count ?? 0),
            'within_sla_percent' => $tracked > 0 ? round(((int) $row->within_count / $tracked) * 100, 1) : null,
        ];
    }

    private function recordEvent(int $ticketId, ?int $actorId, string $eventType, ?string $note): void
    {
        DB::table('support_ticket_events')->insert([
            'ticket_id' => $ticketId,
            'actor_id' => $actorId,
            'event_type' => $eventType,
            'note' => $note,
            'created_at' => now(),
        ]);
    }

    /** @return list<int> */
    private function supportStaffIds(): array
    {
        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->whereIn('roles.code', ['admin', 'patient_support'])
            ->where('roles.is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->distinct()->pluck('role_assignments.user_id')->map(fn (int|string $id): int => (int) $id)->all();
    }

    private function isSupportStaff(int $userId): bool
    {
        // The module middleware has already checked the user's assigned support
        // permission for this request. Honor it here instead of requiring a
        // particular numeric role ID/code as a second, conflicting gate.
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')
            ->join('roles', 'roles.id', '=', 'role_assignments.role_id')
            ->where('role_assignments.user_id', $userId)
            ->whereIn('roles.code', ['admin', 'super_admin', 'patient_support'])
            ->where('roles.is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.starts_at')->orWhere('role_assignments.starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('role_assignments.ends_at')->orWhere('role_assignments.ends_at', '>', now()))
            ->exists();
    }
}
