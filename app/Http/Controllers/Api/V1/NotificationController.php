<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\NotificationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class NotificationController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** List the signed-in user's notifications. */
    public function inbox(Request $request): JsonResponse
    {
        $items = DB::table('notifications')
            ->where('notifiable_type', 'App\\Models\\User')
            ->where('notifiable_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->paginate(20);

        return response()->json($items);
    }

    /** Mark one of the signed-in user's notifications as read. */
    public function markRead(Request $request, string $notification): JsonResponse
    {
        $updated = DB::table('notifications')
            ->where('id', $notification)
            ->where('notifiable_type', 'App\\Models\\User')
            ->where('notifiable_id', $request->user()->id)
            ->update(['read_at' => now(), 'updated_at' => now()]);

        if ($updated === 0 && ! DB::table('notifications')->where('id', $notification)
            ->where('notifiable_type', 'App\\Models\\User')->where('notifiable_id', $request->user()->id)->exists()) {
            return response()->json(['message' => 'Notification not found.'], 404);
        }

        return response()->json(['message' => 'Notification marked as read.']);
    }

    /** Save a mobile or web Firebase push token for the signed-in user. */
    public function registerDevice(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:4096'],
            'app_code' => ['required', Rule::in(['patient', 'clinician', 'admin'])],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $roleId = ['admin' => 2, 'patient' => 3, 'clinician' => 4][$validated['app_code']];
        $hasRole = DB::table('role_assignments')->where('user_id', $request->user()->id)->where('role_id', $roleId)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();

        if (! $hasRole) {
            return response()->json(['message' => 'This account does not have the role selected in app_code.'], 403);
        }

        $tokenHash = hash('sha256', $validated['token']);
        $device = DB::table('push_devices')->where('token_hash', $tokenHash)->first();
        $values = [
            'user_id' => $request->user()->id,
            'app_code' => $validated['app_code'],
            'platform' => $validated['platform'],
            'device_name' => $validated['device_name'] ?? null,
            'token_encrypted' => Crypt::encryptString($validated['token']),
            'last_seen_at' => now(),
            'revoked_at' => null,
            'updated_at' => now(),
        ];

        if ($device && (int) $device->user_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'This push token is already registered to another account.'], 409);
        }

        if ($device) {
            DB::table('push_devices')->where('id', $device->id)->update($values);
            $deviceId = (int) $device->id;
        } else {
            $deviceId = (int) DB::table('push_devices')->insertGetId($values + [
                'token_hash' => $tokenHash,
                'created_at' => now(),
            ]);
        }

        return response()->json(['data' => [
            'id' => $deviceId,
            'app_code' => $validated['app_code'],
            'platform' => $validated['platform'],
            'device_name' => $validated['device_name'] ?? null,
            'registered' => true,
        ]], 201);
    }

    /** Revoke one push token owned by the signed-in user. */
    public function revokeDevice(Request $request, int $device): JsonResponse
    {
        $updated = DB::table('push_devices')->where('id', $device)
            ->where('user_id', $request->user()->id)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);

        if ($updated === 0) {
            return response()->json(['message' => 'Push device not found.'], 404);
        }

        return response()->json(['message' => 'Push notifications were turned off for this device.']);
    }

    /** List notification templates for an administrator. */
    public function templates(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        return response()->json(['data' => DB::table('notification_templates')
            ->join('locales', 'locales.id', '=', 'notification_templates.locale_id')
            ->select('notification_templates.*', 'locales.code as locale_code')
            ->orderBy('code')->orderByDesc('version')->paginate(20)]);
    }

    /** Create the next draft version of an email or push template. */
    public function storeTemplate(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/'],
            'locale_id' => ['required', 'integer', 'exists:locales,id'],
            'channel' => ['required', Rule::in(['email', 'push'])],
            'subject' => ['required_if:channel,email', 'nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);

        if (! DB::table('locales')->where('id', $validated['locale_id'])->where('is_active', true)->exists()) {
            return response()->json(['message' => 'Choose an active locale.'], 422);
        }

        $version = (int) DB::table('notification_templates')
            ->where('code', $validated['code'])->where('locale_id', $validated['locale_id'])
            ->where('channel', $validated['channel'])->max('version') + 1;

        $templateId = DB::table('notification_templates')->insertGetId([
            'code' => $validated['code'],
            'locale_id' => $validated['locale_id'],
            'channel' => $validated['channel'],
            'version' => $version,
            'subject' => $validated['subject'] ?? null,
            'body' => $validated['body'],
            'state' => 'draft',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => DB::table('notification_templates')->where('id', $templateId)->first()], 201);
    }

    /** Update the text of a draft template. */
    public function updateTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }
        if ($record->state !== 'draft') {
            return response()->json(['message' => 'Published templates cannot be edited. Create a new version.'], 409);
        }

        $validated = $request->validate([
            'subject' => [$record->channel === 'email' ? 'required' : 'nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:10000'],
        ]);
        DB::table('notification_templates')->where('id', $template)->update($validated + ['updated_at' => now()]);

        return response()->json(['data' => DB::table('notification_templates')->where('id', $template)->first()]);
    }

    /** Publish a draft template version. */
    public function publishTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }
        if ($record->state !== 'draft') {
            return response()->json(['message' => 'Only draft templates can be published.'], 409);
        }

        DB::table('notification_templates')->where('id', $template)->update(['state' => 'published', 'updated_at' => now()]);

        return response()->json(['data' => DB::table('notification_templates')->where('id', $template)->first()]);
    }

    /** Send one template to one user so an administrator can test delivery. */
    public function testTemplate(Request $request, int $template): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        $validated = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $record = DB::table('notification_templates')->where('id', $template)->first();
        if (! $record) {
            return response()->json(['message' => 'Template not found.'], 404);
        }

        return response()->json(['data' => $this->notifications->sendTemplateToUser($record, (int) $validated['user_id'])], 202);
    }

    /** Show delivery results for an administrator. */
    public function deliveries(Request $request): JsonResponse
    {
        if (! $this->isAdmin((int) $request->user()->id)) {
            return response()->json(['message' => 'Admin access is required.'], 403);
        }

        return response()->json(DB::table('notification_deliveries')
            ->leftJoin('users', 'users.id', '=', 'notification_deliveries.user_id')
            ->leftJoin('notification_templates', 'notification_templates.id', '=', 'notification_deliveries.template_id')
            ->select('notification_deliveries.*', 'users.name as recipient_name', 'users.email as recipient_email', 'notification_templates.code as template_code')
            ->orderByDesc('notification_deliveries.id')->paginate(30));
    }

    private function isAdmin(int $userId): bool
    {
        if (request()->attributes->get('module_permission_authorized') && (int) request()->user()?->id === $userId) {
            return true;
        }

        return DB::table('role_assignments')->where('user_id', $userId)->where('role_id', 2)
            ->where(fn (Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->exists();
    }
}
