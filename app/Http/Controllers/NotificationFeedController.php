<?php

namespace App\Http\Controllers;

use App\Models\Issue;
use App\Models\IssueAlert;
use App\Models\User;
use App\Services\Sivera\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NotificationFeedController extends Controller
{
    private const EMPTY_READ_STATE = ['version' => 0, 'through' => 0, 'issues' => []];

    public function __invoke(Request $request, DisplayTime $displayTime): JsonResponse
    {
        $filters = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);
        $after = $filters['after'] ?? null;
        $initialCursor = $after === null ? (int) IssueAlert::query()->max('id') : null;
        $query = IssueAlert::query()->with('issue.application:id,name');
        $alerts = $after === null
            ? $query->where('id', '<=', $initialCursor)->latest('created_at')->latest('id')->limit(20)->get()->reverse()->values()
            : $query->where('id', '>', $after)->orderBy('id')->limit(50)->get();
        $visible = $alerts->filter(fn (IssueAlert $alert): bool => $alert->type !== 'follow_up'
            || ! in_array($alert->issue->status, Issue::CLOSED_STATUSES, true))->values();

        return response()->json([
            'cursor' => $initialCursor ?? (int) ($alerts->last()?->id ?? $after ?? 0),
            'has_more' => $after !== null && $alerts->count() === 50,
            'read_state' => $request->user()->notification_read_state ?? self::EMPTY_READ_STATE,
            'events' => $visible->map(fn (IssueAlert $alert): array => [
                'id' => $alert->id,
                'issue_id' => $alert->issue->uuid,
                'type' => $alert->type,
                'status' => $alert->type === 'status_changed' ? $alert->status : $alert->issue->status,
                'from_status' => $alert->from_status,
                'application' => $alert->issue->application->name,
                'exception_class' => $alert->issue->exception_class,
                'message' => mb_substr($alert->issue->message, 0, 200),
                'severity' => $alert->issue->severity,
                'received_at' => $displayTime->fromDatabase($alert->created_at)->toIso8601String(),
                'url' => route('issues.show', $alert->issue),
            ]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function markRead(Request $request): JsonResponse
    {
        $input = $request->validate([
            'alert_id' => ['required_without:through', 'prohibits:through', 'integer', 'min:1'],
            'through' => ['required_without:alert_id', 'prohibits:alert_id', 'integer', 'min:0'],
        ]);
        $alert = isset($input['alert_id'])
            ? IssueAlert::query()->with('issue:id,uuid')->findOrFail($input['alert_id'])
            : null;
        $through = $alert === null ? min((int) $input['through'], (int) IssueAlert::query()->max('id')) : 0;

        $readState = DB::transaction(function () use ($request, $alert, $through): array {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $current = $user->notification_read_state ?? self::EMPTY_READ_STATE;
            $next = $current;

            if ($alert === null) {
                $next['through'] = max($current['through'], $through);
                $next['issues'] = array_filter($current['issues'], fn (int $cursor): bool => $cursor > $next['through']);
            } else {
                $issueId = $alert->issue->uuid;
                if ($alert->id > max($current['through'], $current['issues'][$issueId] ?? 0)) {
                    $next['issues'][$issueId] = $alert->id;
                }
            }

            if ($next !== $current) {
                $next['version']++;
                $user->notification_read_state = $next;
                $user->save();
            }

            return $next;
        }, 3);

        return response()->json(['read_state' => $readState])->header('Cache-Control', 'private, no-store');
    }
}
