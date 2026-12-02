<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ServiceRequest;
use App\Models\Project;
use App\Models\Worker;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    public function index()
    {
        // ── Cached global stats (safe to cache: not user-specific, 60s TTL) ──
        $stats = Cache::remember('admin_dashboard_stats', 600, function () {
            $totalRequests    = ServiceRequest::count();
            $requestsToday    = ServiceRequest::whereDate('submitted_at', today())->count();

            $totalWorkers     = Worker::whereHas('staff.user', fn($q) => $q->where('role', 'worker'))->count();
            $availableWorkers = Worker::whereHas('staff.user', fn($q) => $q->where('role', 'worker'))
                ->whereDoesntHave('projects', function ($q) {
                    $q->whereHas('latestHistory', fn($h) => $h->whereNotIn('current_status', ['Completed', 'Cancelled']));
                })
                ->count();
            $availablePct     = $totalWorkers > 0 ? round(($availableWorkers / $totalWorkers) * 100) : 0;

            // Task status breakdown from project_history (single grouped query instead of 6 separate subqueries)
            $projectStatusCounts = \App\Models\ProjectHistory::whereIn('phistory_id', function ($sub) {
                $sub->selectRaw('MAX(phistory_id)')->from('project_history')->groupBy('project_id');
            })
            ->whereHas('project')
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');

            $statuses = ['Pending', 'Awaiting Materials', 'In Progress', 'Pending Verification', 'Completed', 'Cancelled'];
            $taskStatus = [];
            foreach ($statuses as $status) {
                $taskStatus[$status] = (int) ($projectStatusCounts[$status] ?? 0);
            }
            $taskStatus['Pending'] += (int) ($projectStatusCounts['Materials Arrived'] ?? 0);

            $activeTasks    = $taskStatus['In Progress'] ?? 0;
            $completedTasks = $taskStatus['Completed'] ?? 0;
            $completionRate = $totalRequests > 0
                ? round(($completedTasks / $totalRequests) * 100)
                : 0;

            $completedThisMonth = ServiceRequest::whereHas('latestHistory', fn($q) =>
                $q->where('current_status', 'Completed')->whereMonth('updated_at', now()->month)
            )->count();

            // Client request progress counts (single grouped query instead of 5 separate subqueries)
            $reqStatusCounts = \App\Models\RequestHistory::whereIn('history_id', function ($sub) {
                $sub->selectRaw('MAX(history_id)')->from('request_history')->groupBy('request_id');
            })
            ->whereHas('request')
            ->selectRaw('current_status, COUNT(*) as total')
            ->groupBy('current_status')
            ->pluck('total', 'current_status');

            $requestProgress = [
                'Submitted'          => (int) ($reqStatusCounts['Submitted'] ?? 0),
                'Approved'           => (int) ($reqStatusCounts['Approved'] ?? 0) + (int) ($reqStatusCounts['Schedule Confirmed'] ?? 0) + (int) ($reqStatusCounts['Materials Arrived'] ?? 0),
                'Awaiting Materials' => (int) ($reqStatusCounts['Awaiting Materials'] ?? 0),
                'In Progress'        => (int) ($reqStatusCounts['In Progress'] ?? 0),
                'Completed'          => (int) ($reqStatusCounts['Completed'] ?? 0),
            ];

            return compact(
                'totalRequests', 'requestsToday', 'totalWorkers', 'availableWorkers',
                'availablePct', 'activeTasks', 'completedTasks', 'completionRate',
                'completedThisMonth', 'taskStatus', 'requestProgress'
            );
        });

        // ── Real-Time activity feed (live, not cached to ensure immediate updates and avoid serialization issues) ──
        $activities = collect();
        $reqHistories = \App\Models\RequestHistory::with(['request.category', 'request.project.workers.staff.user'])
            ->latest('updated_at')
            ->take(15)
            ->get();

        foreach ($reqHistories as $rh) {
            if (!$rh->request) continue;
            $r = $rh->request;
            $catName = strtolower($r->category->category_name ?? '');
            $prefix = match(true) {
                str_contains($catName, 'landscaping') => 'LS',
                str_contains($catName, 'janitorial') => 'JS',
                str_contains($catName, 'carpentry') || str_contains($catName, 'masonry') => 'CMS',
                str_contains($catName, 'plumbing') => 'PLS',
                str_contains($catName, 'electrical') || str_contains($catName, 'mechanical') => 'EMS',
                str_contains($catName, 'painting') || str_contains($catName, 'paint') => 'PAS',
                str_contains($catName, 'manpower') || str_contains($catName, 'event') => 'MAN',
                default => 'REQ'
            };
            $code = $prefix . '-' . str_pad($r->request_id, 3, '0', STR_PAD_LEFT);
            $workerName = $r->project?->workers?->first()?->staff?->user?->first_name;

            if ($rh->current_status === 'Completed') {
                $actor = $workerName ? "Worker {$workerName}" : "Worker";
                $activities->push(['text' => "{$actor} completed task {$code}", 'color' => 'emerald', 'time' => \Carbon\Carbon::parse($rh->updated_at)]);
            } elseif ($rh->current_status === 'Submitted') {
                $activities->push(['text' => "New request submitted {$code}", 'color' => 'orange', 'time' => \Carbon\Carbon::parse($rh->updated_at ?? $r->submitted_at)]);
            } elseif ($rh->current_status === 'In Progress') {
                $actor = $workerName ? "Worker {$workerName}" : "Worker";
                $activities->push(['text' => "{$actor} started task {$code}", 'color' => 'yellow', 'time' => \Carbon\Carbon::parse($rh->updated_at)]);
            } elseif ($rh->current_status === 'Pending Verification') {
                $actor = $workerName ? "Worker {$workerName}" : "Worker";
                $activities->push(['text' => "{$actor} submitted task proof for {$code}", 'color' => 'blue', 'time' => \Carbon\Carbon::parse($rh->updated_at)]);
            }
        }

        $realTimeMonitoring = $activities->unique(fn($a) => $a['text'] . $a['time']->format('Y-m-d H:i'))
            ->sortByDesc('time')
            ->take(6)
            ->values();

        // ── Recent requests (5 items) ──
        $recentRequests = ServiceRequest::with(['category', 'client.user', 'latestHistory'])
            ->orderBy('submitted_at', 'desc')
            ->orderBy('request_id', 'desc')
            ->take(5)
            ->get();

        ServiceRequest::warmRecurringCounts($recentRequests);

        $activeDuplicateCounts = ServiceRequest::whereDoesntHave('latestHistory', function ($q) {
            $q->whereIn('current_status', ['Completed', 'Cancelled', 'Rejected']);
        })
            ->get(['request_id', 'category_id', 'title', 'campus', 'location'])
            ->groupBy(fn ($r) => ServiceRequest::buildSameDetailsSignature(
                (int) $r->category_id,
                $r->title,
                $r->campus,
                $r->location
            ))
            ->map(fn ($group) => $group->count())
            ->all();

        // ── Per-user notifications (NOT cached — must be live per user) ──
        $user          = auth()->user();
        $notifications = $user ? $user->notifications()->latest('sent_at')->take(10)->get() : collect();
        $unreadCount   = $user ? $user->notifications()->where('is_read', false)->count() : 0;

        // Unpack stats for view
        extract($stats);

        return view('admin.dashboard', compact(
            'totalRequests', 'requestsToday', 'activeTasks', 'availableWorkers', 'totalWorkers',
            'availablePct', 'completionRate', 'completedThisMonth', 'taskStatus',
            'requestProgress', 'realTimeMonitoring', 'recentRequests', 'activeDuplicateCounts',
            'notifications', 'unreadCount'
        ));
    }

    public function notificationsIndex(Request $request)
    {
        $type = $request->query('type', 'all');
        $user = auth()->user();

        $query = $user->notifications()->latest('sent_at');

        if ($type === 'requests') {
            $query->where('type', '!=', 'new_message');
        } elseif ($type === 'messages') {
            $query->where('type', 'new_message');
        }

        $notifications = $query->paginate(20)->withQueryString();

        $totalCount   = $user->notifications()->count();
        $requestCount = $user->notifications()->where('type', '!=', 'new_message')->count();
        $messageCount = $user->notifications()->where('type', 'new_message')->count();

        // Mark all as read
        $user->notifications()->where('is_read', false)->update(['is_read' => true]);
        Cache::forget("user_nav_data_{$user->user_id}");

        return view('admin.notifications.index', compact('notifications', 'totalCount', 'requestCount', 'messageCount', 'type'));
    }

    public function readNotification(int $id)

    {
        $notification = auth()->user()->notifications()->findOrFail($id);
        $notification->update(['is_read' => true]);
        Cache::forget('user_nav_data_' . auth()->id());

        $url = $notification->action_url;

        if ($url) {
            $path = parse_url($url, PHP_URL_PATH) ?? $url;

            // If action_url points to admin.requests.show with project_id instead of request_id
            if (str_contains($path, '/admin/requests/')) {
                $parts = explode('/admin/requests/', $path);
                if (isset($parts[1]) && is_numeric($parts[1])) {
                    $targetId = (int)$parts[1];
                    $requestExists = \App\Models\ServiceRequest::where('request_id', $targetId)->exists();
                    if (!$requestExists) {
                        $project = \App\Models\Project::where('project_id', $targetId)->first();
                        if ($project && $project->request_id) {
                            return redirect()->route('admin.requests.show', $project->request_id);
                        }
                    }
                }
            }

            try {
                return redirect($path);
            } catch (\Exception $e) {
                // Fallback
            }
        }

        return redirect()->route('admin.requests.index');
    }

    public function markAllRead()
    {
        auth()->user()->notifications()->where('is_read', false)->update(['is_read' => true]);
        Cache::forget('user_nav_data_' . auth()->id());
        return redirect()->back()->with('success', 'All notifications marked as read.');
    }
}
